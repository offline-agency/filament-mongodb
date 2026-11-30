<?php

use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Panel;
use Filament\Tables\Columns\TextInputColumn;
use Illuminate\Validation\ValidationException;
use OfflineAgency\FilamentMongoDB\AutoSync\Guards;
use OfflineAgency\FilamentMongoDB\AutoSync\MongoAutoSyncDriver;
use OfflineAgency\FilamentMongoDB\AutoSync\RelationshipPayload;
use OfflineAgency\FilamentMongoDB\Exceptions\AutoSyncConfigurationException;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\Article;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\Category;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\TrashableArticle;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\ArticleResource;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\ArticleResource\Pages\CreateArticle;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\CategoryResource;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\NativeArticleResource;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\NativeCategoryResource;
use OfflineAgency\MongoAutoSync\Exceptions\InvalidConfigurationException;

use function Pest\Livewire\livewire;

beforeEach(function () {
    editor();
    $this->news = Category::query()->create(['name' => 'News', 'slug' => 'news']);
    foreach (['Target', 'Bystander'] as $title) {
        livewire(CreateArticle::class)->fillForm(['title' => $title, 'status' => 'draft', 'categories' => [(string) $this->news->getKey()]])->call('create');
    }
    $this->target = Article::query()->where('title', 'Target')->sole();
    $this->bystander = Article::query()->where('title', 'Bystander')->sole();
});

/*
 * Upstream defect at the tested SHA: Auto Sync's EmbedsOneOrMany::match() marks the eager-loaded parent as an
 * embedded child, so its delete() becomes a $pull on every document of the collection. Filament eager loads the
 * relationship of a column such as categories.name (table records, bulk selections).
 */
it('documents the upstream eager-loading defect the bridge works around', function () {
    $loaded = Article::query()->with('categories')->whereKey($this->target->getKey())->first();

    expect($loaded->getParentRelation())->not->toBeNull()
        ->and($loaded->delete())->toBeTrue()
        ->and(rawDocument('articles', $this->target->getKey()))->not->toBeNull(); // nothing was deleted
});

it('deletes and updates the stored record even when Filament eager loaded an embedded relationship', function () {
    $driver = MongoAutoSyncDriver::forResource(ArticleResource::class);

    $loaded = Article::query()->with('categories')->whereKey($this->target->getKey())->first();
    $updated = $driver->update($loaded, ['title' => 'Renamed']);
    expect($updated->getParentRelation())->toBeNull()
        ->and(rawDocument('articles', $this->target->getKey())['title'])->toBe('Renamed');

    $loaded = Article::query()->with('categories')->whereKey($this->target->getKey())->first();
    expect($driver->delete($loaded))->toBeTrue()
        ->and(rawDocument('articles', $this->target->getKey()))->toBeNull()
        ->and(rawDocument('articles', $this->bystander->getKey())['categories'][0]['name'])->toBe('News')
        ->and(array_column(rawDocument('categories', $this->news->getKey())['articles'], 'title'))->toBe(['Bystander']);
});

it('validates the onParentDelete policies before deleting anything', function () {
    $record = Article::query()->find($this->target->getKey());
    $relations = $record->getMongoRelation();
    $relations['comments']['onParentDelete'] = 'cascade-please';
    (fn () => $this->mongoRelation = $relations)->call($record);

    expect(fn () => MongoAutoSyncDriver::forResource(ArticleResource::class)->delete($record))
        ->toThrow(InvalidConfigurationException::class, 'onParentDelete');

    expect(rawDocument('articles', $this->target->getKey()))->not->toBeNull()
        ->and(array_column(rawDocument('categories', $this->news->getKey())['articles'], 'title'))->toContain('Target');
});

it('finishes the cleanup when a deleted listener fails after the record was deleted', function () {
    Article::deleted(fn () => throw new RuntimeException('deleted listener failed'));
    $record = Article::query()->find($this->target->getKey());

    expect(fn () => MongoAutoSyncDriver::forResource(ArticleResource::class)->delete($record))
        ->toThrow(RuntimeException::class, 'deleted listener failed');

    // the record is gone, as with a direct destroyWithSync(): so are its inverse copies
    expect(rawDocument('articles', $this->target->getKey()))->toBeNull()
        ->and(array_column(rawDocument('categories', $this->news->getKey())['articles'], 'title'))->toBe(['Bystander']);
});

it('soft deletes a record once and removes its inverse copies', function () {
    $events = 0;
    TrashableArticle::deleted(function () use (&$events) {
        $events++;
    });
    $record = TrashableArticle::query()->find($this->target->getKey());

    expect(MongoAutoSyncDriver::forResource(ArticleResource::class)->delete($record))->toBeTrue()
        ->and($events)->toBe(1)
        ->and(rawDocument('articles', $this->target->getKey())['deleted_at'] ?? null)->not->toBeNull()
        ->and(array_column(rawDocument('categories', $this->news->getKey())['articles'], 'title'))->toBe(['Bystander']);
});

it('refuses to create a record through a parent relationship', function () {
    expect(fn () => MongoAutoSyncDriver::forResource(ArticleResource::class)->create(['title' => 'Child'], null, $this->target))
        ->toThrow(AutoSyncConfigurationException::class, 'nested resource');

    expect(Article::query()->count())->toBe(2);
});

it('lets an action without a record or model through the guard', function () {
    expect(Guards::refuseIfSynchronised(Action::make('noop')))->toBeNull();
});

it('resolves the Resource of a model from the current panel outside a Resource page', function () {
    expect(MongoAutoSyncDriver::resourceFor(null, Article::class))->toBe(ArticleResource::class)
        ->and(MongoAutoSyncDriver::resourceFor(null, new Category))->toBe(CategoryResource::class);
});

it('treats a model as synchronised outside a Resource page when any of its Resources in the panel opts in', function () {
    // a native Resource registered first must not hide the synchronised one (relation managers, widgets)
    Filament::setCurrentPanel(Panel::make()->id('native-first')->resources([NativeArticleResource::class, ArticleResource::class]));

    expect(Filament::getCurrentPanel()->getModelResource(Article::class))->toBe(NativeArticleResource::class)
        ->and(MongoAutoSyncDriver::resourceFor(null, Article::class))->toBe(ArticleResource::class)
        ->and(MongoAutoSyncDriver::resourceFor(null, Category::class))->toBeNull();

    Filament::setCurrentPanel(Panel::make()->id('native-only')->resources([NativeArticleResource::class]));

    expect(MongoAutoSyncDriver::resourceFor(null, Article::class))->toBe(NativeArticleResource::class);
});

it('resolves selected targets through the synchronised target Resource even when a native one is registered first', function () {
    $tech = Category::query()->create(['name' => 'Tech', 'slug' => 'tech']);
    Filament::setCurrentPanel(Panel::make()->id('native-target-first')->resources([NativeCategoryResource::class, CategoryResource::class, ArticleResource::class]));
    CategoryResource::$scope = fn ($query) => $query->where('slug', 'news');

    try {
        expect(fn () => RelationshipPayload::build(new Article, ['categories' => [(string) $tech->getKey()]], creating: true))
            ->toThrow(ValidationException::class);
        expect(RelationshipPayload::build(new Article, ['categories' => [(string) $this->news->getKey()]], creating: true)['categories'])
            ->toContain('"News"');
    } finally {
        CategoryResource::$scope = null;
    }
});

it('lets a column without a record through the guard', function () {
    expect(Guards::refuseColumnIfSynchronised(TextInputColumn::make('status')))->toBeNull();
});
