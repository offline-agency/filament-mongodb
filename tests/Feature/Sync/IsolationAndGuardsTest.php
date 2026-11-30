<?php

/*
 * Opt-in per panel and per Resource, isolation in a mixed panel, and the refusals that protect a synchronised
 * Resource from the Filament entry points that would bypass Auto Sync. Every refusal is checked to happen
 * before any write.
 */

use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use OfflineAgency\FilamentMongoDB\AutoSync\MongoAutoSyncDriver;
use OfflineAgency\FilamentMongoDB\Exceptions\AutoSyncConfigurationException;
use OfflineAgency\FilamentMongoDB\FilamentMongoDBPlugin;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\Article;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\Author;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\Category;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\Comment;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\Gadget;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\Post;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\ArticleResource;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\ArticleResource\Pages\CreateArticle;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\ArticleResource\Pages\EditArticle;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\AuthorResource\Pages\EditAuthor;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\AuthorResource\RelationManagers\ArticlesRelationManager;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\AuthorResource\RelationManagers\PostsRelationManager;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\GadgetResource\Pages\CreateGadget;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\GuardedArticleResource\Pages\EditGuardedArticle;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\GuardedArticleResource\Pages\ListGuardedArticles;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\GuardedSimpleArticleResource\Pages\ManageGuardedSimpleArticles;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\NativeArticleResource\Pages\CreateNativeArticle;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\NativeArticleResource\Pages\EditNativeArticle;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\NativeArticleResource\Pages\ListNativeArticles;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\PostResource;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\PostResource\Pages\CreatePost;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\PostResource\Pages\ListPosts;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\RelationFormArticleResource\Pages\CreateRelationFormArticle;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\RelationFormArticleResource\Pages\EditRelationFormArticle;

use function Pest\Livewire\livewire;

beforeEach(function () {
    editor();
    $this->syncEvents = [];
    foreach (['storeWithSync', 'updateWithSync', 'destroyWithSync'] as $event) {
        Event::listen("eloquent.{$event}: ".Article::class, function () use ($event) {
            $this->syncEvents[] = $event;
        });
    }
    $this->news = Category::query()->create(['name' => 'News', 'slug' => 'news']);
});

it('keeps an MDModel Resource that does not opt in on the native path, in the same panel', function () {
    livewire(CreateNativeArticle::class)
        ->fillForm(['title' => 'Native', 'status' => 'draft'])
        ->call('create')
        ->assertHasNoFormErrors();
    $article = Article::query()->sole();

    livewire(EditNativeArticle::class, ['record' => (string) $article->getKey()])
        ->fillForm(['title' => 'Native 2'])
        ->call('save')
        ->assertHasNoFormErrors();
    expect(rawDocument('articles', $article->getKey())['title'])->toBe('Native 2');

    $other = Article::query()->create(['title' => 'Other', 'status' => 'draft']);
    livewire(EditNativeArticle::class, ['record' => (string) $article->getKey()])->callAction('delete');
    livewire(ListNativeArticles::class)
        ->selectTableRecords([$other->getKey()])
        ->callAction(TestAction::make('delete')->table()->bulk())
        ->assertNotified();

    expect(Article::query()->count())->toBe(0)
        ->and($this->syncEvents)->toBe([]);
});

it('reports a native bulk deletion refused by the model as a failure', function () {
    $article = Article::query()->create(['title' => 'Stays', 'status' => 'draft']);
    Article::deleting(fn () => false);

    livewire(ListNativeArticles::class)
        ->selectTableRecords([$article->getKey()])
        ->callAction(TestAction::make('delete')->table()->bulk())
        ->assertNotified(__('filament-actions::delete.multiple.notifications.deleted_none.title', ['count' => 1, 'total' => 1]));

    expect(Article::query()->count())->toBe(1);
});

it('keeps two Resources of the same panel isolated: one synchronised, one native', function () {
    livewire(CreatePost::class)->fillForm(['title' => 'Plain', 'status' => 'draft'])->call('create')->assertHasNoFormErrors();
    livewire(CreateArticle::class)
        ->fillForm(['title' => 'Synced', 'status' => 'draft', 'categories' => [(string) $this->news->getKey()]])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(rawDocument('posts', Post::query()->sole()->getKey()))->not->toHaveKey('categories')
        ->and($this->syncEvents)->toBe(['storeWithSync'])
        ->and(count(rawDocument('categories', $this->news->getKey())['articles']))->toBe(1);
});

it('refuses a synchronised Resource in a panel where Auto Sync is not enabled', function () {
    usePanel('plain');

    expect(fn () => livewire(CreateArticle::class)
        ->fillForm(['title' => 'Refused', 'status' => 'draft'])
        ->call('create'))
        ->toThrow(AutoSyncConfigurationException::class, 'not enabled for the panel [plain]');

    livewire(CreatePost::class)->fillForm(['title' => 'Allowed', 'status' => 'draft'])->call('create')->assertHasNoFormErrors();

    expect(Article::query()->count())->toBe(0)->and(Post::query()->count())->toBe(1);
});

it('refuses a synchronised Resource whose model has no WithSync methods', function () {
    expect(fn () => livewire(CreateGadget::class)->fillForm(['name' => 'Widget'])->call('create'))
        ->toThrow(AutoSyncConfigurationException::class, 'does not extend OfflineAgency\MongoAutoSync\Http\Models\MDModel');

    expect(Gadget::query()->count())->toBe(0);
});

it('refuses a form that saves an Auto Sync relationship through ->relationship()', function () {
    expect(fn () => livewire(CreateRelationFormArticle::class)
        ->fillForm(['title' => 'Double', 'comments' => [['body' => 'saved twice?']]])
        ->call('create'))
        ->toThrow(AutoSyncConfigurationException::class, 'uses ->relationship()');

    expect(Article::query()->count())->toBe(0)
        ->and(Comment::query()->count())->toBe(0);
});

it('refuses the native write actions on a synchronised Resource before they write', function (Closure $call) {
    $article = Article::query()->create(['title' => 'Guarded', 'status' => 'draft']);

    expect(fn () => $call($article))->toThrow(AutoSyncConfigurationException::class, 'without Auto Sync');

    expect(Article::query()->count())->toBe(1)
        ->and(rawDocument('articles', $article->getKey())['title'])->toBe('Guarded')
        ->and($this->syncEvents)->toBe([]);
})->with([
    'table DeleteAction' => [fn (Article $article) => livewire(ListGuardedArticles::class)->callAction(TestAction::make('delete')->table($article))],
    'DeleteBulkAction' => [fn (Article $article) => livewire(ListGuardedArticles::class)->selectTableRecords([$article->getKey()])->callAction(TestAction::make('delete')->table()->bulk())],
    'ReplicateAction' => [fn (Article $article) => livewire(ListGuardedArticles::class)->callAction(TestAction::make('replicate')->table($article))],
    'modal EditAction (simple resource)' => [fn (Article $article) => livewire(ManageGuardedSimpleArticles::class)->callAction(TestAction::make('edit')->table($article), ['title' => 'Changed', 'status' => 'draft'])],
    'modal CreateAction (simple resource)' => [fn (Article $article) => livewire(ManageGuardedSimpleArticles::class)->callAction('create', ['title' => 'New', 'status' => 'draft'])],
    'header DeleteAction' => [fn (Article $article) => livewire(EditGuardedArticle::class, ['record' => (string) $article->getKey()])->callAction('delete')],
    'DeleteAction with its own before() hook' => [fn (Article $article) => livewire(ListGuardedArticles::class)->callAction(TestAction::make('deleteHooked')->table($article))],
    'DeleteAction without modal and with its own before() hook' => [fn (Article $article) => livewire(ListGuardedArticles::class)->callAction(TestAction::make('deleteNow')->table($article))],
    'exposed mountTableAction() of an action without modal' => [fn (Article $article) => livewire(ListGuardedArticles::class)->call('mountTableAction', 'deleteNow', (string) $article->getKey())],
    'exposed mountTableBulkAction() + callMountedTableBulkAction()' => [fn (Article $article) => livewire(ListGuardedArticles::class)
        ->call('mountTableBulkAction', 'delete', [(string) $article->getKey()])
        ->call('callMountedTableBulkAction')],
    'exposed replaceMountedTableAction()' => [fn (Article $article) => livewire(ListGuardedArticles::class)
        ->call('replaceMountedTableAction', 'deleteNow', (string) $article->getKey())],
    'callMountedAction of a forged mounted action' => [fn (Article $article) => livewire(ListGuardedArticles::class)
        ->set('mountedActions', [['name' => 'deleteHooked', 'arguments' => [], 'context' => ['table' => true, 'recordKey' => (string) $article->getKey()]]])
        ->call('callMountedAction')],
]);

it('refuses an inline column edit with its own beforeStateUpdated() hook', function () {
    $article = Article::query()->create(['title' => 'Hooked', 'status' => 'draft', 'body' => 'Before']);

    expect(fn () => livewire(ListGuardedArticles::class)->call('updateTableColumnState', 'body', (string) $article->getKey(), 'After'))
        ->toThrow(AutoSyncConfigurationException::class, 'TextInputColumn');

    expect(rawDocument('articles', $article->getKey())['body'])->toBe('Before');
});

it('refuses a synchronised Resource whose create or edit page does not use the trait', function (string $url, string $trait) {
    $this->withoutExceptionHandling();

    expect(fn () => $this->get($url))->toThrow(AutoSyncConfigurationException::class, $trait);
})->with([
    'create page' => ['/broken/broken-articles', 'CreatesWithMongoAutoSync'],
    'edit page' => ['/broken-edit/broken-edit-articles', 'EditsWithMongoAutoSync'],
]);

it('serves a panel whose synchronised Resources are correctly configured', function () {
    $this->get('/admin/articles')->assertOk();
    $this->get('/admin/posts')->assertOk();
});

it('explains how to install Auto Sync when it is missing', function () {
    MongoAutoSyncDriver::$upstreamModel = 'Missing\\AutoSync\\MDModel';

    try {
        expect(MongoAutoSyncDriver::isInstalled())->toBeFalse()
            ->and(fn () => MongoAutoSyncDriver::forResource(ArticleResource::class))
            ->toThrow(AutoSyncConfigurationException::class, 'composer require offline-agency/laravel-mongo-auto-sync:dev-develop')
            ->and(fn () => FilamentMongoDBPlugin::make()->autoSync()->register(Filament::getPanel('admin')))
            ->toThrow(AutoSyncConfigurationException::class, 'panel [admin]');

        // the native path and a plugin without autoSync() do not need it
        FilamentMongoDBPlugin::make()->register(Filament::getPanel('plain'));
        expect(MongoAutoSyncDriver::forResource(PostResource::class))->toBeNull();
    } finally {
        MongoAutoSyncDriver::$upstreamModel = 'OfflineAgency\MongoAutoSync\Http\Models\MDModel';
    }
});

it('reads the panel opt-in from the plugin', function () {
    expect(FilamentMongoDBPlugin::enabledFor(null))->toBeFalse()
        ->and(FilamentMongoDBPlugin::enabledFor(Filament::getPanel('plain')))->toBeFalse()
        ->and(FilamentMongoDBPlugin::enabledFor(Filament::getPanel('admin')))->toBeTrue()
        ->and(FilamentMongoDBPlugin::make()->getId())->toBe('filament-mongodb')
        ->and(FilamentMongoDBPlugin::make()->autoSync()->autoSync(false)->isAutoSyncEnabled())->toBeFalse();
});

it('refuses an inline column edit of a synchronised record before saving it', function () {
    $news = Category::query()->create(['name' => 'News', 'slug' => 'news']);
    livewire(CreateArticle::class)->fillForm(['title' => 'Inline', 'status' => 'draft', 'categories' => [(string) $news->getKey()]])->call('create');
    $article = Article::query()->sole();

    expect(fn () => livewire(ListGuardedArticles::class)->call('updateTableColumnState', 'status', (string) $article->getKey(), 'published'))
        ->toThrow(AutoSyncConfigurationException::class, 'TextInputColumn');

    expect(rawDocument('articles', $article->getKey())['status'])->toBe('draft');
});

it('leaves inline column edits of native records to Filament', function () {
    [$post] = seedRecords(Post::class, [['title' => 'Native', 'status' => 'draft']]);

    livewire(ListPosts::class)->call('updateTableColumnState', 'status', (string) $post->getKey(), 'published');

    expect(rawDocument('posts', $post->getKey())['status'])->toBe('published');
});

it('leaves malformed or unresolvable calls to Filament', function () {
    $article = Article::query()->create(['title' => 'Untouched', 'status' => 'draft']);

    // no name: Filament cannot resolve the action and mounts nothing
    livewire(ListGuardedArticles::class)->call('mountAction', '')->assertSet('mountedActions', []);
    // a name that is not a string never reaches the guard; Filament's own signature rejects it
    expect(fn () => livewire(ListGuardedArticles::class)->call('mountAction', ['delete']))->toThrow(TypeError::class);
    // a scalar record key is coerced to a string, as Filament's signature does; this one matches no record
    livewire(ListGuardedArticles::class)->call('updateTableColumnState', 'status', 404, 'published');
    // a key that is not a scalar never reaches the guard; Filament's own signature rejects it
    expect(fn () => livewire(ListGuardedArticles::class)->call('updateTableColumnState', 'status', ['404'], 'published'))->toThrow(TypeError::class);

    expect(rawDocument('articles', $article->getKey()))->toMatchArray(['title' => 'Untouched', 'status' => 'draft']);
});

/**
 * @return array<string, string> comment id => body, read back from MongoDB
 */
function storedComments(Article $article): array
{
    $comments = [];
    foreach (DB::connection('mongodb')->getDatabase()->selectCollection('comments')->find(['article_id' => (string) $article->getKey()]) as $comment) {
        $comments[(string) $comment['_id']] = $comment['body'];
    }
    ksort($comments);

    return $comments;
}

/**
 * The state of the comments repeater after an edit that changes the first comment, removes the second and adds
 * a third.
 *
 * @return array<string, array<string, string>>
 */
function editedComments(Comment $changed): array
{
    return ["record-{$changed->getKey()}" => ['body' => 'changed'], 'new-item' => ['body' => 'added']];
}

it('refuses an edit whose form saves an Auto Sync relationship before Filament writes it', function (?string $component) {
    $article = Article::query()->create(['title' => 'Kept', 'status' => 'draft']);
    [$first] = seedRecords(Comment::class, [
        ['body' => 'first', 'article_id' => (string) $article->getKey()],
        ['body' => 'second', 'article_id' => (string) $article->getKey()],
    ]);
    $before = storedComments($article);
    expect(Filament::getCurrentPanel()->hasDatabaseTransactions())->toBeFalse();

    $page = livewire(EditRelationFormArticle::class, ['record' => (string) $article->getKey()])
        ->assertCount('data.comments', 2)
        ->set('data.title', 'Changed')
        ->set('data.comments', editedComments($first));

    $save = fn () => $component === null
        ? $page->call('save')
        : $page->instance()->saveFormComponentOnly(collect($page->instance()->form->getFlatComponents(withHidden: true))->first(fn ($field) => $field->getName() === $component));

    expect($save)->toThrow(AutoSyncConfigurationException::class, 'uses ->relationship()');

    $page->assertNotNotified();
    expect(rawDocument('articles', $article->getKey()))->toMatchArray(['title' => 'Kept', 'status' => 'draft'])
        ->and(storedComments($article))->toBe($before)
        ->and(Comment::query()->count())->toBe(2)
        ->and($this->syncEvents)->toBe([]);
})->with([
    'save()' => [null],
    'saveFormComponentOnly() of the relationship' => ['comments'],
    'saveFormComponentOnly() of another field' => ['title'],
]);

it('refuses a modal EditAction whose form saves an Auto Sync relationship before Filament writes it', function () {
    $article = Article::query()->create(['title' => 'Kept', 'status' => 'draft']);
    [$first] = seedRecords(Comment::class, [
        ['body' => 'first', 'article_id' => (string) $article->getKey()],
        ['body' => 'second', 'article_id' => (string) $article->getKey()],
    ]);
    $before = storedComments($article);

    $page = livewire(ManageGuardedSimpleArticles::class)
        ->mountAction(TestAction::make('edit')->table($article))
        ->assertCount('mountedActions.0.data.comments', 2)
        ->set('mountedActions.0.data.title', 'Changed')
        ->set('mountedActions.0.data.comments', editedComments($first));

    expect(fn () => $page->callMountedAction())
        ->toThrow(AutoSyncConfigurationException::class, 'without Auto Sync');

    expect(rawDocument('articles', $article->getKey()))->toMatchArray(['title' => 'Kept', 'status' => 'draft'])
        ->and(storedComments($article))->toBe($before)
        ->and($this->syncEvents)->toBe([]);
});

describe('association actions of a relation manager', function () {
    beforeEach(function () {
        $this->author = Author::query()->create(['name' => 'Ada']);
        $this->other = Author::query()->create(['name' => 'Bob']);
        $this->page = ['ownerRecord' => $this->author, 'pageClass' => EditAuthor::class];
    });

    it('refuses them on synchronised records before any foreign key or copy changes', function (string $action) {
        livewire(CreateArticle::class)->fillForm(['title' => 'Linked', 'status' => 'draft', 'categories' => [(string) $this->news->getKey()]])->call('create');
        $linked = Article::query()->sole();
        Article::query()->whereKey($linked->getKey())->update(['author_id' => (string) $this->author->getKey()]);
        $free = Article::query()->create(['title' => 'Free', 'status' => 'draft']);
        $before = [rawDocument('articles', $linked->getKey()), rawDocument('articles', $free->getKey()), rawDocument('categories', $this->news->getKey())];
        $this->syncEvents = [];

        $call = match ($action) {
            'associate' => fn () => livewire(ArticlesRelationManager::class, $this->page)->callAction(TestAction::make('associate')->table(), ['recordId' => (string) $free->getKey()]),
            'dissociate' => fn () => livewire(ArticlesRelationManager::class, $this->page)->callAction(TestAction::make('dissociate')->table($linked)),
            default => fn () => livewire(ArticlesRelationManager::class, $this->page)->selectTableRecords([$linked->getKey()])->callAction(TestAction::make(substr($action, 5))->table()->bulk()),
        };

        expect($call)->toThrow(AutoSyncConfigurationException::class, 'without Auto Sync');

        expect([rawDocument('articles', $linked->getKey()), rawDocument('articles', $free->getKey()), rawDocument('categories', $this->news->getKey())])->toEqual($before)
            ->and($this->syncEvents)->toBe([]);
    })->with(['associate', 'dissociate', 'bulk:dissociate', 'bulk:dissociateQuery']);

    it('leaves them to Filament for native records', function () {
        [$linked, $kept, $free] = seedRecords(Post::class, [
            ['title' => 'Linked', 'status' => 'draft', 'author_id' => (string) $this->author->getKey()],
            ['title' => 'Kept', 'status' => 'draft', 'author_id' => (string) $this->author->getKey()],
            ['title' => 'Free', 'status' => 'draft'],
        ]);
        $other = Post::query()->create(['title' => 'Other', 'status' => 'draft', 'author_id' => (string) $this->other->getKey()]);

        livewire(PostsRelationManager::class, $this->page)->callAction(TestAction::make('associate')->table(), ['recordId' => (string) $free->getKey()])->assertHasNoErrors();
        expect(rawDocument('posts', $free->getKey())['author_id'])->toBe((string) $this->author->getKey());

        livewire(PostsRelationManager::class, $this->page)->callAction(TestAction::make('dissociate')->table($free));
        livewire(PostsRelationManager::class, $this->page)->selectTableRecords([$linked->getKey()])->callAction(TestAction::make('dissociate')->table()->bulk());
        expect(rawDocument('posts', $free->getKey())['author_id'])->toBeNull()
            ->and(rawDocument('posts', $linked->getKey())['author_id'])->toBeNull();

        livewire(PostsRelationManager::class, $this->page)->selectTableRecords([$kept->getKey()])->callAction(TestAction::make('dissociateQuery')->table()->bulk())->assertNotified();
        expect(rawDocument('posts', $kept->getKey())['author_id'])->toBeNull()
            ->and(rawDocument('posts', $other->getKey())['author_id'])->toBe((string) $this->other->getKey());
    });
});

describe('inline edits of numeric record keys', function () {
    it('refuses a synchronised record whatever the scalar form of its key', function (mixed $key) {
        Article::query()->create(['id' => '123', 'title' => 'Numeric', 'status' => 'draft']);
        Article::query()->create(['id' => '0123', 'title' => 'Leading zero', 'status' => 'draft']);
        $this->syncEvents = [];

        expect(fn () => livewire(ListGuardedArticles::class)->call('updateTableColumnState', 'status', $key, 'published'))
            ->toThrow(AutoSyncConfigurationException::class, 'TextInputColumn');

        expect(rawDocument('articles', '123')['status'])->toBe('draft')
            ->and(rawDocument('articles', '0123')['status'])->toBe('draft')
            ->and($this->syncEvents)->toBe([]);
    })->with(['integer' => 123, 'string' => '123', 'float' => 123.0]);

    it('leaves native records editable and keeps distinct string keys distinct', function () {
        Post::query()->create(['id' => '123', 'title' => 'Numeric', 'status' => 'draft']);
        Post::query()->create(['id' => '0123', 'title' => 'Leading zero', 'status' => 'draft']);

        livewire(ListPosts::class)->call('updateTableColumnState', 'status', 123, 'published');
        expect(rawDocument('posts', '123')['status'])->toBe('published')
            ->and(rawDocument('posts', '0123')['status'])->toBe('draft');

        livewire(ListPosts::class)->call('updateTableColumnState', 'status', '0123', 'archived');
        expect(rawDocument('posts', '0123')['status'])->toBe('archived')
            ->and(rawDocument('posts', '123')['status'])->toBe('published');
    });
});

it('deletes the selected native records with one query when the bulk action does not fetch them', function () {
    [$first, $second, $published, $other] = seedRecords(Article::class, [
        ['title' => 'First', 'status' => 'draft'],
        ['title' => 'Second', 'status' => 'draft'],
        ['title' => 'Published', 'status' => 'published'],
        ['title' => 'Other', 'status' => 'draft'],
    ]);

    livewire(ListNativeArticles::class)
        ->filterTable('status', 'draft')
        ->selectTableRecords([$first->getKey(), $second->getKey()])
        ->callAction(TestAction::make('deleteByQuery')->table()->bulk())
        ->assertNotified(__('filament-actions::delete.multiple.notifications.deleted.title'));

    expect(rawDocument('articles', $first->getKey()))->toBeNull()
        ->and(rawDocument('articles', $second->getKey()))->toBeNull()
        ->and(rawDocument('articles', $published->getKey()))->not->toBeNull()
        ->and(rawDocument('articles', $other->getKey()))->not->toBeNull()
        ->and($this->syncEvents)->toBe([]);
});

it('reports a native query deletion that fails as a complete failure', function () {
    [$article] = seedRecords(Article::class, [['title' => 'Stays', 'status' => 'draft']]);
    // a global scope whose query deletion fails (extend() runs when the scope is added to a query)
    Article::addGlobalScope('failingDelete', new class implements Scope
    {
        public function apply(EloquentBuilder $builder, Model $model): void {}

        public function extend(EloquentBuilder $builder): void
        {
            $builder->onDelete(fn () => throw new RuntimeException('query delete failed'));
        }
    });

    try {
        livewire(ListNativeArticles::class)
            ->selectTableRecords([$article->getKey()])
            ->callAction(TestAction::make('deleteByQuery')->table()->bulk())
            ->assertNotified(trans_choice('filament-actions::delete.multiple.notifications.deleted_none.title', 1, ['count' => 1, 'total' => 1]));
    } finally {
        Article::clearBootedModels();
    }

    expect(rawDocument('articles', $article->getKey()))->not->toBeNull();
});

it('counts the whole selection when a custom query deletion does not return a count', function () {
    [$first, $second] = seedRecords(Article::class, [['title' => 'First', 'status' => 'draft'], ['title' => 'Second', 'status' => 'draft']]);
    Article::addGlobalScope('booleanDelete', new class implements Scope
    {
        public function apply(EloquentBuilder $builder, Model $model): void {}

        public function extend(EloquentBuilder $builder): void
        {
            $builder->onDelete(fn (EloquentBuilder $builder): bool => $builder->toBase()->delete() > 0);
        }
    });

    try {
        livewire(ListNativeArticles::class)
            ->selectTableRecords([$first->getKey(), $second->getKey()])
            ->callAction(TestAction::make('deleteByQuery')->table()->bulk())
            ->assertNotified(__('filament-actions::delete.multiple.notifications.deleted.title'));
    } finally {
        Article::clearBootedModels();
    }

    expect(rawDocument('articles', $first->getKey()))->toBeNull()
        ->and(rawDocument('articles', $second->getKey()))->toBeNull();
});

/**
 * Replaces the query deletion of Article (the onDelete() handler Filament's selected records query runs).
 */
function articleQueryDeletion(Closure $handler): void
{
    Article::addGlobalScope('customDelete', new class($handler) implements Scope
    {
        public function __construct(private readonly Closure $handler) {}

        public function apply(EloquentBuilder $builder, Model $model): void {}

        public function extend(EloquentBuilder $builder): void
        {
            $builder->onDelete($this->handler);
        }
    });
}

dataset('native query deletion results', [
    // the handler's return value => the records it deleted (of First, Second), the notification
    'false: nothing deleted' => [fn (EloquentBuilder $builder) => false, [], 'none'],
    'false after deleting one' => [function (EloquentBuilder $builder) {
        $builder->toBase()->where('title', 'First')->delete();

        return false;
    }, ['First'], 'none'],
    'the count 0' => [fn (EloquentBuilder $builder) => 0, [], 'none'],
    'the count 1, one deleted' => [fn (EloquentBuilder $builder) => $builder->toBase()->where('title', 'First')->delete(), ['First'], 'partial'],
    'the count 2' => [fn (EloquentBuilder $builder) => $builder->toBase()->delete(), ['First', 'Second'], 'all'],
    'a negative count' => [fn (EloquentBuilder $builder) => -1, [], 'none'],
    'a count above the selection' => [fn (EloquentBuilder $builder) => $builder->toBase()->delete() + 5, ['First', 'Second'], 'all'],
    'null after deleting one' => [function (EloquentBuilder $builder) {
        $builder->toBase()->where('title', 'Second')->delete();
    }, ['Second'], 'partial'],
    'true without deleting' => [fn (EloquentBuilder $builder) => true, [], 'none'],
]);

it('reports the records a native query deletion actually deleted', function (Closure $handler, array $deleted, string $outcome) {
    [$first, $second, $unselected] = seedRecords(Article::class, [['title' => 'First', 'status' => 'draft'], ['title' => 'Second', 'status' => 'draft'], ['title' => 'Unselected', 'status' => 'draft']]);
    articleQueryDeletion($handler);

    try {
        livewire(ListNativeArticles::class)
            ->selectTableRecords([$first->getKey(), $second->getKey()])
            ->callAction(TestAction::make('deleteByQuery')->table()->bulk())
            ->assertNotified(match ($outcome) {
                'all' => __('filament-actions::delete.multiple.notifications.deleted.title'),
                'partial' => trans_choice('filament-actions::delete.multiple.notifications.deleted_partial.title', 1, ['count' => 1, 'total' => 2]),
                'none' => trans_choice('filament-actions::delete.multiple.notifications.deleted_none.title', 2, ['count' => 2, 'total' => 2]),
            });
    } finally {
        Article::clearBootedModels();
    }

    $stored = fn (Article $article) => rawDocument('articles', $article->getKey()) !== null;
    expect(array_values(array_map(fn (Article $article) => $article->title, array_filter([$first, $second], fn ($article) => ! $stored($article)))))->toBe($deleted)
        ->and($stored($unselected))->toBeTrue();
})->with('native query deletion results');

it('reports a complete failure when the records left by an indeterminate query deletion cannot be counted', function () {
    [$first, $second] = seedRecords(Article::class, [['title' => 'First', 'status' => 'draft'], ['title' => 'Second', 'status' => 'draft']]);
    $handled = false;
    articleQueryDeletion(function () use (&$handled) {
        $handled = true;

        return true;
    });
    // the first query that follows the deletion (the count of the records left) fails, not the table's render
    $failed = false;
    Article::addGlobalScope('failingAfterDelete', function () use (&$handled, &$failed) {
        if ($handled && ! $failed) {
            $failed = true;

            throw new RuntimeException('count failed');
        }
    });

    try {
        livewire(ListNativeArticles::class)
            ->selectTableRecords([$first->getKey(), $second->getKey()])
            ->callAction(TestAction::make('deleteByQuery')->table()->bulk())
            ->assertNotified(trans_choice('filament-actions::delete.multiple.notifications.deleted_none.title', 2, ['count' => 2, 'total' => 2]));
    } finally {
        Article::clearBootedModels();
    }

    expect($failed)->toBeTrue()
        ->and(rawDocument('articles', $first->getKey()))->not->toBeNull()
        ->and(rawDocument('articles', $second->getKey()))->not->toBeNull();
});

it('lets a component-only save through when the form has no relationship component', function () {
    $article = Article::query()->create(['title' => 'Kept', 'status' => 'draft']);
    $page = livewire(EditArticle::class, ['record' => (string) $article->getKey()]);

    $page->instance()->saveFormComponentOnly(collect($page->instance()->form->getFlatComponents(withHidden: true))->first(fn ($field) => $field->getName() === 'title'));

    expect(rawDocument('articles', $article->getKey()))->toMatchArray(['title' => 'Kept', 'status' => 'draft']);
});
