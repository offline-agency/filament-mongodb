<?php

/*
 * Auto Sync propagation through the Filament entry points (Livewire pages and actions), checked on the stored
 * documents of both sides: the article and the categories that hold its MiniArticle copy.
 */

use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use MongoDB\BSON\UTCDateTime;
use OfflineAgency\FilamentMongoDB\AutoSync\MongoAutoSyncDriver;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\Article;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\Category;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\Comment;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\ArticleResource;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\ArticleResource\Pages\CreateArticle;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\ArticleResource\Pages\EditArticle;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\ArticleResource\Pages\ListArticles;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\ArticleResource\Pages\RenameArticle;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\ArticleResource\RelationManagers\CommentsRelationManager;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\CategoryResource;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\CategoryResource\Pages\EditCategory;

use function Pest\Livewire\livewire;

beforeEach(function () {
    editor();
    $this->news = Category::query()->create(['name' => 'News', 'slug' => 'news', 'featured_at' => '2026-01-02 03:04:05']);
    $this->tech = Category::query()->create(['name' => 'Tech', 'slug' => 'tech', 'featured_at' => null]);
    $this->life = Category::query()->create(['name' => 'Life', 'slug' => 'life', 'featured_at' => null]);

    $this->syncEvents = [];
    foreach (['storeWithSync', 'updateWithSync', 'destroyWithSync'] as $event) {
        Event::listen("eloquent.{$event}: ".Article::class, function () use ($event) {
            $this->syncEvents[] = $event;
        });
    }
});

/**
 * @param  list<Category>  $categories
 */
function createArticle(string $title, array $categories, ?Category $primary = null): Article
{
    livewire(CreateArticle::class)
        ->fillForm([
            'title' => $title,
            'status' => 'draft',
            'categories' => array_map(fn (Category $category) => (string) $category->getKey(), $categories),
            'primary_category' => $primary?->getKey() === null ? null : (string) $primary->getKey(),
        ])
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertNotified();

    return Article::query()->where('title', $title)->sole();
}

/**
 * The MiniArticle copies stored on a category, by article id.
 *
 * @return array<string, array<string, mixed>>
 */
function copiesOn(Category $category, string $relation = 'articles'): array
{
    $copies = [];
    foreach (rawDocument('categories', $category->getKey())[$relation] ?? [] as $copy) {
        $copies[(string) $copy['ref_id']] = $copy;
    }

    return $copies;
}

it('creates an article with its categories and writes the inverse copies', function () {
    $article = createArticle('Hello', [$this->news, $this->tech], $this->life);
    $id = (string) $article->getKey();

    $document = rawDocument('articles', $id);
    expect(array_column($document['categories'], 'name'))->toBe(['News', 'Tech'])
        ->and(array_map('strval', array_column($document['categories'], 'ref_id')))->toBe([(string) $this->news->getKey(), (string) $this->tech->getKey()])
        ->and($document['categories'][0]['featured_at'])->toBeInstanceOf(UTCDateTime::class)
        ->and($document['categories'][0]['featured_at']->toDateTime()->format('Y-m-d H:i:s'))->toBe('2026-01-02 03:04:05')
        ->and($document['primary_category']['name'])->toBe('Life')
        ->and(copiesOn($this->news)[$id]['title'])->toBe('Hello')
        ->and(copiesOn($this->tech)[$id]['title'])->toBe('Hello')
        ->and(copiesOn($this->life))->toBe([])
        ->and(copiesOn($this->life, 'primary_articles')[$id]['title'])->toBe('Hello')
        ->and($this->syncEvents)->toBe(['storeWithSync']);
});

it('propagates a title edited on a page without the relationship field, keeping the relationship (omitted key)', function () {
    $article = createArticle('Old', [$this->news], $this->tech);
    $this->syncEvents = [];

    livewire(RenameArticle::class, ['record' => (string) $article->getKey()])
        ->fillForm(['title' => 'New'])
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertNotified();

    $id = (string) $article->getKey();
    $document = rawDocument('articles', $id);
    expect($document['title'])->toBe('New')
        ->and(array_column($document['categories'], 'name'))->toBe(['News'])
        ->and($document['primary_category']['name'])->toBe('Tech')
        ->and(copiesOn($this->news)[$id]['title'])->toBe('New')
        ->and(copiesOn($this->tech, 'primary_articles')[$id]['title'])->toBe('New')
        ->and($this->syncEvents)->toBe(['updateWithSync']);
});

it('propagates a title edited with the relationship field unchanged (same value)', function () {
    $article = createArticle('Old', [$this->news, $this->tech]);
    $id = (string) $article->getKey();

    livewire(EditArticle::class, ['record' => $id])
        ->assertSchemaStateSet(['categories' => [(string) $this->news->getKey(), (string) $this->tech->getKey()]])
        ->fillForm(['title' => 'Same links'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(array_column(rawDocument('articles', $id)['categories'], 'name'))->toBe(['News', 'Tech'])
        ->and(copiesOn($this->news)[$id]['title'])->toBe('Same links')
        ->and(copiesOn($this->tech)[$id]['title'])->toBe('Same links')
        ->and(count(copiesOn($this->news)))->toBe(1);
});

it('clears the relationships when the field is explicitly emptied', function () {
    $article = createArticle('Linked', [$this->news, $this->tech], $this->life);
    $id = (string) $article->getKey();

    livewire(EditArticle::class, ['record' => $id])
        ->fillForm(['categories' => [], 'primary_category' => null])
        ->call('save')
        ->assertHasNoFormErrors();

    $document = rawDocument('articles', $id);
    expect($document['categories'])->toBe([])
        ->and($document['primary_category']['ref_id'] ?? null)->toBeNull()
        ->and(copiesOn($this->news))->toBe([])
        ->and(copiesOn($this->tech))->toBe([])
        ->and(copiesOn($this->life, 'primary_articles'))->toBe([]);
});

it('moves the inverse copy when the selection changes', function () {
    $article = createArticle('Moving', [$this->news, $this->tech]);
    $id = (string) $article->getKey();

    livewire(EditArticle::class, ['record' => $id])
        ->fillForm(['categories' => [(string) $this->life->getKey(), (string) $this->tech->getKey()]])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(array_column(rawDocument('articles', $id)['categories'], 'name'))->toBe(['Life', 'Tech'])
        ->and(copiesOn($this->news))->toBe([])
        ->and(array_keys(copiesOn($this->tech)))->toBe([$id])
        ->and(array_keys(copiesOn($this->life)))->toBe([$id]);
});

it('deletes an article, its inverse copies and its referenced comments', function () {
    $article = createArticle('Doomed', [$this->news], $this->tech);
    $kept = createArticle('Kept', [$this->news]);
    $id = (string) $article->getKey();
    livewire(CommentsRelationManager::class, ['ownerRecord' => $article, 'pageClass' => EditArticle::class])
        ->callAction(TestAction::make('create')->table(), ['body' => 'First!'])
        ->assertHasNoFormErrors();
    expect(Comment::query()->where('article_id', $id)->count())->toBe(1);
    $this->syncEvents = [];

    livewire(EditArticle::class, ['record' => $id])->callAction('delete')->assertNotified();

    expect(rawDocument('articles', $id))->toBeNull()
        ->and(array_keys(copiesOn($this->news)))->toBe([(string) $kept->getKey()])
        ->and(copiesOn($this->tech, 'primary_articles'))->toBe([])
        ->and(Comment::query()->count())->toBe(0)
        ->and($this->syncEvents)->toBe(['destroyWithSync']);
});

it('deletes the inverse copies from the table and bulk actions', function () {
    $one = createArticle('One', [$this->news]);
    $two = createArticle('Two', [$this->news, $this->tech]);
    $three = createArticle('Three', [$this->tech]);
    $this->syncEvents = [];

    livewire(ListArticles::class)->callAction(TestAction::make('delete')->table($one))->assertNotified();
    livewire(ListArticles::class)
        ->selectTableRecords([$two->getKey(), $three->getKey()])
        ->callAction(TestAction::make('delete')->table()->bulk())
        ->assertNotified();

    expect(Article::query()->count())->toBe(0)
        ->and(copiesOn($this->news))->toBe([])
        ->and(copiesOn($this->tech))->toBe([])
        ->and($this->syncEvents)->toBe(['destroyWithSync', 'destroyWithSync', 'destroyWithSync']);
});

it('propagates a category rename to the copies embedded in its articles', function () {
    $article = createArticle('Reader', [$this->news, $this->tech], $this->news);
    $id = (string) $article->getKey();

    livewire(EditCategory::class, ['record' => (string) $this->news->getKey()])
        ->fillForm(['name' => 'Breaking'])
        ->call('save')
        ->assertHasNoFormErrors();

    $document = rawDocument('articles', $id);
    expect(array_column($document['categories'], 'name'))->toEqualCanonicalizing(['Breaking', 'Tech'])
        ->and($document['primary_category']['name'])->toBe('Breaking')
        ->and(rawDocument('categories', $this->news->getKey())['articles'][0]['title'])->toBe('Reader');
});

it('rejects a selected category that does not exist, before writing (native Select validation)', function () {
    livewire(CreateArticle::class)
        ->fillForm(['title' => 'Ghost', 'status' => 'draft', 'categories' => [(string) $this->news->getKey(), '65a1b2c3d4e5f60718293a4b']])
        ->call('create')
        ->assertHasFormErrors(['categories.1'])
        ->assertNotNotified();

    expect(Article::query()->count())->toBe(0)->and(copiesOn($this->news))->toBe([]);
});

it('resolves the selected targets through the target Resource query, refusing one it does not grant', function () {
    // the form's options list every category; the category Resource only grants News
    CategoryResource::$scope = fn ($query) => $query->where('slug', 'news');

    try {
        livewire(CreateArticle::class)
            ->fillForm(['title' => 'Scoped', 'status' => 'draft', 'categories' => [(string) $this->news->getKey(), (string) $this->tech->getKey()]])
            ->call('create')
            ->assertHasErrors(['data.categories'])
            ->assertNotNotified();

        expect(Article::query()->count())->toBe(0)
            ->and(copiesOn($this->news))->toBe([])
            ->and(copiesOn($this->tech))->toBe([]);

        createArticle('Granted', [$this->news]);
        expect(copiesOn($this->news))->toHaveCount(1);
    } finally {
        CategoryResource::$scope = null;
    }
});

it('sends no success notification when the write fails', function () {
    Article::saving(fn (Article $article) => $article->title === 'Fails' ? throw new RuntimeException('write failed') : null);

    expect(fn () => livewire(CreateArticle::class)
        ->fillForm(['title' => 'Fails', 'status' => 'draft', 'categories' => [(string) $this->news->getKey()]])
        ->call('create'))->toThrow(RuntimeException::class, 'write failed');

    expect(session()->get('filament.notifications', []))->toBe([])
        ->and(Article::query()->count())->toBe(0)
        ->and(copiesOn($this->news))->toBe([]);

    $article = createArticle('Fine', [$this->news]);
    session()->forget('filament.notifications');

    expect(fn () => livewire(EditArticle::class, ['record' => (string) $article->getKey()])
        ->fillForm(['title' => 'Fails'])
        ->call('save'))->toThrow(RuntimeException::class, 'write failed');

    expect(session()->get('filament.notifications', []))->toBe([])
        ->and(rawDocument('articles', $article->getKey())['title'])->toBe('Fine')
        ->and(copiesOn($this->news)[(string) $article->getKey()]['title'])->toBe('Fine');
});

it('reports a failed bulk deletion instead of a success', function () {
    $ok = createArticle('Ok', [$this->news]);
    $bad = createArticle('Bad', [$this->tech]);
    Article::deleting(fn (Article $article) => $article->title === 'Bad' ? throw new RuntimeException('delete failed') : null);

    livewire(ListArticles::class)
        ->selectTableRecords([$ok->getKey(), $bad->getKey()])
        ->callAction(TestAction::make('delete')->table()->bulk())
        ->assertNotified(__('filament-actions::delete.multiple.notifications.deleted_partial.title', ['count' => 1, 'total' => 2]));

    expect(Article::query()->pluck('title')->all())->toBe(['Bad'])
        ->and(array_keys(copiesOn($this->tech)))->toBe([(string) $bad->getKey()])
        ->and(copiesOn($this->tech)[(string) $bad->getKey()]['title'])->toBe('Bad');
});

it('keeps the record and its inverse copies when the model vetoes the deletion, and reports a failure', function () {
    $article = createArticle('Vetoed', [$this->news, $this->tech]);
    $id = (string) $article->getKey();
    livewire(CommentsRelationManager::class, ['ownerRecord' => $article, 'pageClass' => EditArticle::class])
        ->callAction(TestAction::make('create')->table(), ['body' => 'Keep me']);
    expect(Comment::query()->where('article_id', $id)->count())->toBe(1);
    Article::deleting(fn () => false);

    livewire(EditArticle::class, ['record' => $id])
        ->callAction('delete')
        ->assertNotNotified(__('filament-actions::delete.single.notifications.deleted.title'));

    expect(rawDocument('articles', $id))->not->toBeNull()
        ->and(array_keys(copiesOn($this->news)))->toBe([$id])
        ->and(array_keys(copiesOn($this->tech)))->toBe([$id])
        ->and(copiesOn($this->news)[$id]['title'])->toBe('Vetoed')
        ->and(Comment::query()->where('article_id', $id)->count())->toBe(1); // referenced children kept

    livewire(ListArticles::class)
        ->selectTableRecords([$id])
        ->callAction(TestAction::make('delete')->table()->bulk())
        ->assertNotified(__('filament-actions::delete.multiple.notifications.deleted_none.title', ['count' => 1, 'total' => 1]));

    expect(rawDocument('articles', $id))->not->toBeNull()
        ->and(array_keys(copiesOn($this->news)))->toBe([$id])
        ->and(array_keys(copiesOn($this->tech)))->toBe([$id])
        ->and(Comment::query()->where('article_id', $id)->count())->toBe(1);
});

it('refuses a bulk deletion that would not fetch the records', function () {
    $article = createArticle('Kept', [$this->news]);

    expect(fn () => livewire(ListArticles::class)
        ->selectTableRecords([$article->getKey()])
        ->callAction(TestAction::make('deleteByQuery')->table()->bulk()))
        ->toThrow(LogicException::class, 'must fetch the selected records');

    expect(Article::query()->count())->toBe(1)->and(copiesOn($this->news))->not->toBe([]);
});

it('resolves documents sent by the Resource through the target Resource query, like ids', function () {
    $article = createArticle('Linked', [$this->news], $this->news);
    $before = rawDocument('articles', $article->getKey());
    $driver = MongoAutoSyncDriver::forResource(ArticleResource::class);
    // the category Resource grants News and Life only
    CategoryResource::$scope = fn ($query) => $query->where('slug', '!=', 'tech');

    try {
        foreach (['categories' => json_encode([['ref_id' => (string) $this->tech->getKey(), 'name' => 'Tech']]), 'primary_category' => ['ref_id' => (string) $this->tech->getKey(), 'name' => 'Tech']] as $relationship => $payload) {
            expect(fn () => $driver->update(Article::query()->findOrFail($article->getKey()), [$relationship => $payload]))
                ->toThrow(ValidationException::class);
        }

        expect(rawDocument('articles', $article->getKey()))->toEqual($before)
            ->and(copiesOn($this->tech))->toBe([])
            ->and(copiesOn($this->tech, 'primary_articles'))->toBe([])
            ->and(array_keys(copiesOn($this->news)))->toBe([(string) $article->getKey()]);

        // a permitted target sent with an outdated name is copied with its stored values
        $driver->update(Article::query()->findOrFail($article->getKey()), [
            'categories' => json_encode([['ref_id' => (string) $this->life->getKey(), 'name' => 'Outdated', 'slug' => 'forged']]),
        ]);

        $stored = rawDocument('articles', $article->getKey());
        expect($stored['categories'])->toHaveCount(1)
            ->and($stored['categories'][0])->toMatchArray(['ref_id' => (string) $this->life->getKey(), 'name' => 'Life', 'slug' => 'life'])
            ->and(array_keys(copiesOn($this->life)))->toBe([(string) $article->getKey()])
            ->and(copiesOn($this->news))->toBe([])
            ->and((string) $stored['primary_category']['ref_id'])->toBe((string) $this->news->getKey());
    } finally {
        CategoryResource::$scope = null;
    }
});
