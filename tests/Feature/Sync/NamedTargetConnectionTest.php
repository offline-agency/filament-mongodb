<?php

use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use OfflineAgency\FilamentMongoDB\AutoSync\MongoAutoSyncDriver;
use OfflineAgency\FilamentMongoDB\AutoSync\PendingDeletion;
use OfflineAgency\FilamentMongoDB\Exceptions\AutoSyncConfigurationException;
use OfflineAgency\FilamentMongoDB\FilamentMongoDBPlugin;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\Article;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\Category;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\TenantArticle;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\ArticleResource;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\ArticleResource\Pages\EditArticle;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\ArticleResource\Pages\ListArticles;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\CategoryResource;
use OfflineAgency\FilamentMongoDB\Tests\TestCase;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

use function Pest\Livewire\livewire;

function namedTargetDocument(MDModel $model): array
{
    return (array) $model->getConnection()->getDatabase()->selectCollection($model->getTable())->findOne(
        ['_id' => $model->getKey()],
        ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']],
    );
}

beforeEach(function () {
    config()->set('database.connections.article_tenant', [
        ...config('database.connections.mongodb'),
        'database' => TestCase::databaseName().'_targets',
    ]);
    DB::connection('article_tenant')->getDatabase()->drop();
    $this->driver = MongoAutoSyncDriver::forResource(ArticleResource::class);
});

afterEach(function () {
    CategoryResource::$scope = null;
    DB::connection('article_tenant')->getDatabase()->drop();
});

it('builds the copies and writes their inverses on the actual source connection', function (bool $background) {
    config()->set('laravel-mongo-auto-sync.use_background_sync', $background);
    Filament::setCurrentPanel(Panel::make()->id('articles')->plugin(FilamentMongoDBPlugin::make()->autoSync())->resources([ArticleResource::class]));

    $foreign = Category::query()->create(['id' => 'shared', 'name' => 'Other database', 'slug' => 'other']);
    $local = Category::on('article_tenant')->create(['id' => 'shared', 'name' => 'Local category', 'slug' => 'local']);
    $exclusive = Category::on('article_tenant')->create(['id' => 'exclusive', 'name' => 'Local only', 'slug' => 'exclusive']);
    $article = Article::on('article_tenant')->create(['id' => 'post', 'title' => 'Post', 'status' => 'draft']);

    $this->driver->update($article, ['categories' => ['shared', 'exclusive'], 'primary_category' => 'shared']);

    $stored = namedTargetDocument($article);
    expect(array_column($stored['categories'], 'name'))->toBe(['Local category', 'Local only'])
        ->and($stored['primary_category']['name'])->toBe('Local category')
        ->and(array_column(namedTargetDocument($local)['articles'], 'ref_id'))->toBe(['post'])
        ->and(array_column(namedTargetDocument($exclusive)['articles'], 'ref_id'))->toBe(['post'])
        ->and(namedTargetDocument($foreign)['articles'] ?? [])->toBe([]);
})->with(['synchronous' => false, 'queued' => true]);

it('keeps target resource visibility on the named connection', function () {
    CategoryResource::$scope = fn () => Category::on('article_tenant')->where('slug', 'visible');
    Category::query()->create(['id' => 'hidden', 'name' => 'Other database', 'slug' => 'visible']);
    Category::on('article_tenant')->create(['id' => 'shown', 'name' => 'Granted', 'slug' => 'visible']);
    Category::on('article_tenant')->create(['id' => 'hidden', 'name' => 'Private', 'slug' => 'private']);
    $article = Article::on('article_tenant')->create(['id' => 'post', 'title' => 'Post', 'status' => 'draft']);

    $this->driver->update($article, ['categories' => ['shown']]);
    $article = $article->fresh();
    expect(fn () => $this->driver->update($article, ['categories' => ['hidden'], 'title' => 'Changed']))
        ->toThrow(ValidationException::class);
    $stored = namedTargetDocument($article);
    expect($stored['title'])->toBe('Post')
        ->and(array_column($stored['categories'], 'name'))->toBe(['Granted']);
});

it('rejects a target resource query for a different storage location before writing', function (string $mismatch) {
    Category::query()->create(['id' => 'shared', 'name' => 'Other database', 'slug' => 'other']);
    Category::on('article_tenant')->create(['id' => 'shared', 'name' => 'Local category', 'slug' => 'local']);
    $article = Article::on('article_tenant')->create(['id' => 'post', 'title' => 'Original', 'status' => 'draft']);
    CategoryResource::$scope = fn ($query) => match ($mismatch) {
        'connection' => $query,
        'model' => Article::on('article_tenant'),
        'collection' => Category::on('article_tenant')->from('unrelated_categories'),
    };

    expect(fn () => $this->driver->update($article, ['categories' => ['shared'], 'title' => 'Changed']))
        ->toThrow(AutoSyncConfigurationException::class, 'target connection [article_tenant]')
        ->and($article->fresh()->title)->toBe('Original');
})->with(['connection', 'model', 'collection']);

it('keeps a target on its separately declared catalog connection', function () {
    $catalog = Category::query()->create(['id' => 'shared', 'name' => 'Central catalog', 'slug' => 'central']);
    $tenant = Category::on('article_tenant')->create(['id' => 'shared', 'name' => 'Tenant category', 'slug' => 'tenant']);
    $article = TenantArticle::query()->create(['id' => 'post', 'title' => 'Post', 'status' => 'draft']);

    $this->driver->update($article, ['categories' => ['shared']]);

    expect(array_column(namedTargetDocument($article)['categories'], 'name'))->toBe(['Central catalog'])
        ->and(array_column(namedTargetDocument($catalog)['articles'], 'ref_id'))->toBe(['post'])
        ->and(namedTargetDocument($tenant)['articles'] ?? [])->toBe([]);
});

describe('a Resource whose records are loaded on a named tenant connection', function () {
    beforeEach(function () {
        editor();
        ArticleResource::$scope = fn () => Article::on('article_tenant');
        $this->foreign = Category::query()->create(['id' => 'shared', 'name' => 'Other database', 'slug' => 'other']);
        $this->local = Category::on('article_tenant')->create(['id' => 'shared', 'name' => 'Local category', 'slug' => 'local']);
        $this->exclusive = Category::on('article_tenant')->create(['id' => 'exclusive', 'name' => 'Local only', 'slug' => 'exclusive']);
        $this->article = Article::on('article_tenant')->create(['id' => 'post', 'title' => 'Post', 'status' => 'draft']);
    });

    it('copies and inverts the targets of the tenant, and lists their names', function (bool $background, bool $targetResource) {
        config()->set('laravel-mongo-auto-sync.use_background_sync', $background);
        if ($targetResource) {
            // the target Resource keeps its visibility rules, on the connection the inverse is written to
            CategoryResource::$scope = fn () => Category::on('article_tenant')->where('slug', '!=', 'private');
        } else {
            Filament::setCurrentPanel(Panel::make()->id('articles')->plugin(FilamentMongoDBPlugin::make()->autoSync())->resources([ArticleResource::class]));
        }
        // what EditsWithMongoAutoSync::handleRecordUpdate() hands over: a record Filament loaded through the Resource
        $record = ArticleResource::getEloquentQuery()->whereKey('post')->sole();

        $this->driver->update($record, ['categories' => ['shared', 'exclusive'], 'primary_category' => 'shared']);

        $stored = namedTargetDocument($this->article);
        expect(array_column($stored['categories'], 'name'))->toBe(['Local category', 'Local only'])
            ->and($stored['primary_category']['name'])->toBe('Local category')
            ->and(array_column(namedTargetDocument($this->local)['articles'], 'ref_id'))->toBe(['post'])
            ->and(array_column(namedTargetDocument($this->local)['primary_articles'], 'ref_id'))->toBe(['post'])
            ->and(array_column(namedTargetDocument($this->exclusive)['articles'], 'ref_id'))->toBe(['post'])
            ->and(namedTargetDocument($this->foreign)['articles'] ?? [])->toBe([])
            ->and(namedTargetDocument($this->foreign)['primary_articles'] ?? [])->toBe([]);

        // the edit page shows the stored selection (its first request reads the record on the tenant connection)
        usePanel('admin');
        livewire(EditArticle::class, ['record' => 'post'])->assertSchemaStateSet(['categories' => ['shared', 'exclusive'], 'primary_category' => 'shared']);
    })->with(['synchronous' => false, 'queued' => true])->with(['without a target Resource' => false, 'with a scoped target Resource' => true]);

    it('deletes a projected row of the tenant from its snapshot on the tenant connection', function () {
        CategoryResource::$scope = fn () => Category::on('article_tenant');
        MongoAutoSyncDriver::forResource(ArticleResource::class)->update($this->article, ['categories' => ['shared', 'exclusive'], 'primary_category' => 'shared']);
        $this->foreign->getConnection()->getDatabase()->selectCollection('categories')->updateOne(['_id' => 'shared'], ['$set' => ['articles' => [['ref_id' => 'post', 'title' => 'Default database post']]]]);
        ArticleResource::$scope = fn () => Article::on('article_tenant')->select(['id', 'title']);
        $row = ArticleResource::getEloquentQuery()->whereKey('post')->sole();

        livewire(ListArticles::class)->callAction(TestAction::make('delete')->table($row))->assertNotified('Deleted');

        expect(Article::on('article_tenant')->find('post'))->toBeNull()
            ->and(namedTargetDocument($this->local)['articles'])->toBe([])
            ->and(namedTargetDocument($this->local)['primary_articles'])->toBe([])
            ->and(namedTargetDocument($this->exclusive)['articles'])->toBe([])
            ->and(array_column(namedTargetDocument($this->foreign)['articles'], 'title'))->toBe(['Default database post'])
            ->and(PendingDeletion::pending('article_tenant'))->toBe([]);
    });
});
