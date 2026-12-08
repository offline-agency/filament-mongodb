<?php

/*
 * A synchronised deletion is journaled before the record is deleted, and an interrupted cleanup of its
 * referenced children or target copies is finished by filament-mongodb:resume-deletions, also from a fresh
 * process and when the record is gone.
 */

use Filament\Actions\Testing\TestAction;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Queue\NullQueue;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use MongoDB\BSON\ObjectId;
use MongoDB\Driver\Exception\BulkWriteException;
use OfflineAgency\FilamentMongoDB\AutoSync\MongoAutoSyncDriver;
use OfflineAgency\FilamentMongoDB\AutoSync\PendingDeletion;
use OfflineAgency\FilamentMongoDB\Exceptions\AutoSyncConfigurationException;
use OfflineAgency\FilamentMongoDB\Exceptions\DeletionInProgressException;
use OfflineAgency\FilamentMongoDB\Exceptions\IncompleteDeletionException;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\AutoSync\DatabasePerTenantResolver;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\Article;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\Category;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\Comment;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\TrashableArticle;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\ArticleResource;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\ArticleResource\Pages\CreateArticle;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\ArticleResource\Pages\EditArticle;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\ArticleResource\Pages\ListArticles;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\CategoryResource;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\CategoryResource\Pages\ListCategories;
use OfflineAgency\MongoAutoSync\Exceptions\InvalidConfigurationException;
use OfflineAgency\MongoAutoSync\Jobs\SyncTargetJob;

use function Pest\Livewire\livewire;

beforeEach(function () {
    editor();
    $this->news = Category::query()->create(['name' => 'News', 'slug' => 'news']);
    $this->tech = Category::query()->create(['name' => 'Tech', 'slug' => 'tech']);
});

function linkedArticle(string $title, array $categories, Category $primary, int $comments = 3): Article
{
    livewire(CreateArticle::class)
        ->fillForm([
            'title' => $title,
            'status' => 'draft',
            'categories' => array_map(fn (Category $category) => (string) $category->getKey(), $categories),
            'primary_category' => (string) $primary->getKey(),
        ])
        ->call('create')
        ->assertHasNoFormErrors();
    $article = Article::query()->where('title', $title)->sole();

    for ($i = 1; $i <= $comments; $i++) {
        Comment::query()->create(['body' => "{$title} {$i}", 'article_id' => (string) $article->getKey()]);
    }

    return $article;
}

/**
 * Every place the article is still referenced, read back from MongoDB.
 *
 * @return array{article: bool, comments: int, copies: list<string>}
 */
function traces(Article $article): array
{
    $id = (string) $article->getKey();
    $copies = [];
    foreach (DB::connection('mongodb')->getDatabase()->selectCollection('categories')->find([], ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]) as $category) {
        foreach (['articles', 'primary_articles'] as $relation) {
            foreach ($category[$relation] ?? [] as $copy) {
                if ((string) $copy['ref_id'] === $id) {
                    $copies[] = "{$category['slug']}.{$relation}";
                }
            }
        }
    }
    sort($copies);

    return [
        'article' => rawDocument('articles', $id) !== null,
        'comments' => DB::connection('mongodb')->getDatabase()->selectCollection('comments')->countDocuments(['article_id' => $id]),
        'copies' => $copies,
    ];
}

function journal(): array
{
    return PendingDeletion::pending();
}

/**
 * A new application on the same database: the listeners and the failing queue of the failed attempt are gone.
 */
function restartApplication(): void
{
    test()->refreshApplication();
    usePanel('admin');
}

it('finishes a cleanup that failed partway through, from a fresh process, and is idempotent', function () {
    $article = linkedArticle('Interrupted', [$this->news, $this->tech], $this->news);
    $other = linkedArticle('Other', [$this->news], $this->tech, comments: 1);
    expect(traces($article))->toBe(['article' => true, 'comments' => 3, 'copies' => ['news.articles', 'news.primary_articles', 'tech.articles']]);

    // the second comment cannot be deleted: the first is gone, the third remains
    Comment::deleting(fn (Comment $comment) => $comment->body === 'Interrupted 2' ? throw new RuntimeException('child delete failed') : null);

    expect(fn () => livewire(EditArticle::class, ['record' => (string) $article->getKey()])->callAction('delete'))
        ->toThrow(RuntimeException::class, 'child delete failed');

    expect(traces($article)['article'])->toBeFalse()
        ->and(traces($article)['comments'])->toBe(2)
        ->and(journal())->toHaveCount(1)
        ->and(journal()[0])->toMatchArray(['model' => Article::class, 'key' => (string) $article->getKey(), 'status' => 'failed', 'resource' => ArticleResource::class, 'connection' => 'mongodb'])
        ->and(journal()[0]['error'])->toContain('child delete failed');

    restartApplication();

    $this->artisan('filament-mongodb:resume-deletions', ['--dry-run' => true])
        ->expectsOutputToContain(Article::class.' ['.$article->getKey().'] (failed, attempts: 0) — RuntimeException: child delete failed')
        ->assertSuccessful();
    expect(journal())->toHaveCount(1);

    $this->artisan('filament-mongodb:resume-deletions')->expectsOutputToContain('finished')->assertSuccessful();

    expect(traces($article))->toBe(['article' => false, 'comments' => 0, 'copies' => []])
        ->and(journal())->toBe([])
        ->and(traces($other))->toBe(['article' => true, 'comments' => 1, 'copies' => ['news.articles', 'tech.primary_articles']]);

    $this->artisan('filament-mongodb:resume-deletions')->expectsOutputToContain('No pending deletion')->assertSuccessful();
    expect(traces($article))->toBe(['article' => false, 'comments' => 0, 'copies' => []])
        ->and(traces($other)['copies'])->toBe(['news.articles', 'tech.primary_articles']);
});

it('keeps a failed resume pending with its error, and finishes it on the next attempt', function () {
    $article = linkedArticle('Twice', [$this->news], $this->tech);
    Comment::deleting(fn () => throw new RuntimeException('still failing'));

    expect(fn () => MongoAutoSyncDriver::forResource(ArticleResource::class)->delete($article))->toThrow(RuntimeException::class);
    $this->artisan('filament-mongodb:resume-deletions')->expectsOutputToContain('still failing')->assertFailed();
    expect(journal()[0])->toMatchArray(['status' => 'failed', 'attempts' => 1]);

    restartApplication();
    $this->artisan('filament-mongodb:resume-deletions')->assertSuccessful();

    expect(traces($article))->toBe(['article' => false, 'comments' => 0, 'copies' => []])
        ->and(journal())->toBe([]);
});

it('finishes the background removals when the queue cannot dispatch them', function () {
    $article = linkedArticle('Queued', [$this->news, $this->tech], $this->tech);

    config()->set('laravel-mongo-auto-sync.use_background_sync', true);
    Queue::extend('unavailable', fn () => new class
    {
        public function connect(array $config): NullQueue
        {
            return new class extends NullQueue
            {
                public function push($job, $data = '', $queue = null)
                {
                    throw new RuntimeException('queue unavailable');
                }
            };
        }
    });
    config()->set('queue.connections.unavailable', ['driver' => 'unavailable']);
    config()->set('queue.default', 'unavailable');

    expect(fn () => livewire(ListArticles::class)->callAction(TestAction::make('delete')->table($article)))
        ->toThrow(RuntimeException::class, 'queue unavailable');

    // the record and its children are gone; the copies wait for jobs that were never queued
    expect(traces($article))->toBe(['article' => false, 'comments' => 0, 'copies' => ['news.articles', 'tech.articles', 'tech.primary_articles']])
        ->and(journal()[0]['status'])->toBe('failed');

    restartApplication();
    config()->set('laravel-mongo-auto-sync.use_background_sync', true); // the worker runs the jobs (sync queue)

    $this->artisan('filament-mongodb:resume-deletions')->assertSuccessful();
    expect(traces($article))->toBe(['article' => false, 'comments' => 0, 'copies' => []])
        ->and(journal())->toBe([]);

    $this->artisan('filament-mongodb:resume-deletions')->assertSuccessful();
    expect(traces($article)['copies'])->toBe([]);
});

it('keeps the entry of a record the process never deleted as not deleted, and forgets it only on request', function () {
    $article = linkedArticle('Stopped', [$this->news], $this->news);
    // the process stopped after journaling, before delete()
    PendingDeletion::open($article, ArticleResource::class);

    restartApplication();
    // a record still stored does not prove that its deletion stopped: it may be about to delete it
    $this->artisan('filament-mongodb:resume-deletions')->expectsOutputToContain('in progress')->assertSuccessful();
    expect(journal())->toHaveCount(1);

    $this->travel(PendingDeletion::DEFAULT_LEASE_SECONDS + 1)->seconds();
    $this->artisan('filament-mongodb:resume-deletions')->expectsOutputToContain('not deleted')->assertSuccessful();

    expect(traces($article))->toBe(['article' => true, 'comments' => 3, 'copies' => ['news.articles', 'news.primary_articles']])
        ->and(rawEntry())->toMatchArray(['status' => 'not deleted', 'lease_until' => null, 'attempts' => 1]);

    // later runs read the record and write nothing while it is stored
    $kept = rawEntry();
    $this->travel(1)->hours();
    $this->artisan('filament-mongodb:resume-deletions')->expectsOutputToContain('not deleted')->assertSuccessful();
    expect(rawEntry())->toEqual($kept);

    $this->artisan('filament-mongodb:resume-deletions', ['--forget-not-deleted' => true])->expectsOutputToContain('forgotten')->assertSuccessful();
    expect(journal())->toBe([])
        ->and(traces($article))->toBe(['article' => true, 'comments' => 3, 'copies' => ['news.articles', 'news.primary_articles']]);
});

it('leaves no journal entry for a vetoed, refused, completed or soft deletion', function () {
    $driver = MongoAutoSyncDriver::forResource(ArticleResource::class);

    $vetoed = linkedArticle('Vetoed', [$this->news], $this->news);
    Article::deleting(fn (Article $article) => $article->title === 'Vetoed' ? false : null);
    expect($driver->delete($vetoed))->toBeFalse()
        ->and(traces($vetoed))->toBe(['article' => true, 'comments' => 3, 'copies' => ['news.articles', 'news.primary_articles']]);

    $refused = linkedArticle('Refused', [$this->news], $this->news);
    $record = Article::query()->find($refused->getKey());
    $relations = $record->getMongoRelation();
    $relations['comments']['onParentDelete'] = 'cascade-please';
    (fn () => $this->mongoRelation = $relations)->call($record);
    expect(fn () => $driver->delete($record))->toThrow(InvalidConfigurationException::class, 'onParentDelete');

    $listener = linkedArticle('Listener', [$this->tech], $this->tech);
    Article::deleted(fn (Article $article) => $article->title === 'Listener' ? throw new RuntimeException('listener failed') : null);
    expect(fn () => $driver->delete($listener))->toThrow(RuntimeException::class, 'listener failed');
    expect(traces($listener))->toBe(['article' => false, 'comments' => 0, 'copies' => []]);

    $soft = linkedArticle('Soft', [$this->tech], $this->tech);
    $events = 0;
    TrashableArticle::deleted(function () use (&$events) {
        $events++;
    });
    expect($driver->delete(TrashableArticle::query()->find($soft->getKey())))->toBeTrue()
        ->and($events)->toBe(1)
        ->and(rawDocument('articles', $soft->getKey())['deleted_at'])->not->toBeNull();

    expect(journal())->toBe([]);
});

it('reports a journal entry it cannot finish', function () {
    DB::connection('mongodb')->getDatabase()->selectCollection(PendingDeletion::COLLECTION)->insertOne(['model' => 'App\\Gone', 'key' => '1', 'status' => 'pending']);

    $this->artisan('filament-mongodb:resume-deletions')->expectsOutputToContain('not an Auto Sync model')->assertFailed();
    expect(fn () => PendingDeletion::resume(['model' => ['not a class']]))->toThrow(AutoSyncConfigurationException::class, '[array]')
        ->and(fn () => PendingDeletion::pending('sqlite'))->toThrow(AutoSyncConfigurationException::class, 'not a MongoDB connection');
});

it('has nothing to resume without Auto Sync', function () {
    MongoAutoSyncDriver::$upstreamModel = 'Missing\\AutoSync\\MDModel';

    try {
        $this->artisan('filament-mongodb:resume-deletions')->expectsOutputToContain('Auto Sync is not installed')->assertSuccessful();
    } finally {
        MongoAutoSyncDriver::$upstreamModel = 'OfflineAgency\MongoAutoSync\Http\Models\MDModel';
    }
});

it('journals a deletion in its tenant database and resumes it there, with --tenant', function () {
    config()->set('laravel-mongo-auto-sync.context_resolver', DatabasePerTenantResolver::class);
    $resolver = new DatabasePerTenantResolver;

    try {
        $article = $resolver->run('acme', function () {
            $news = Category::query()->create(['name' => 'News', 'slug' => 'news']);
            $article = linkedArticle('Tenant', [$news], $news);
            Comment::deleting(fn () => throw new RuntimeException('child delete failed'));

            expect(fn () => MongoAutoSyncDriver::forResource(ArticleResource::class)->delete($article))->toThrow(RuntimeException::class);
            expect(journal())->toHaveCount(1)
                ->and(journal()[0]['context'])->toBe(['connection' => 'mongodb', 'database' => DatabasePerTenantResolver::database('acme'), 'tenant' => 'acme']);

            return $article;
        });

        restartApplication();
        config()->set('laravel-mongo-auto-sync.context_resolver', DatabasePerTenantResolver::class);

        // the default database has no entry: the command says where to look
        $this->artisan('filament-mongodb:resume-deletions')
            ->expectsOutputToContain('Pass --tenant for each tenant')
            ->expectsOutputToContain('No pending deletion')
            ->assertSuccessful();

        $this->artisan('filament-mongodb:resume-deletions', ['--tenant' => ['acme']])->expectsOutputToContain('finished')->assertSuccessful();

        $resolver->run('acme', fn () => expect(traces($article))->toBe(['article' => false, 'comments' => 0, 'copies' => []])
            ->and(journal())->toBe([]));
    } finally {
        $resolver->run('acme', fn () => DB::connection('mongodb')->getDatabase()->drop());
    }
});

it('refuses --tenant without a context resolver', function () {
    $this->artisan('filament-mongodb:resume-deletions', ['--tenant' => ['acme']])
        ->expectsOutputToContain('--tenant needs an Auto Sync context_resolver')
        ->assertFailed();
});

it('finishes a background removal whose job failed, when the failed job is retried after a restart', function () {
    $article = linkedArticle('Worker', [$this->news, $this->tech], $this->tech);
    config()->set('laravel-mongo-auto-sync.use_background_sync', true);
    Queue::fake();

    livewire(ListArticles::class)->callAction(TestAction::make('delete')->table($article));

    // dispatched: the journal entry is done, the copies wait for the worker
    expect(journal())->toBe([])
        ->and(traces($article)['copies'])->toBe(['news.articles', 'tech.articles', 'tech.primary_articles']);
    // the payload a failed job keeps in failed_jobs, until queue:retry
    $payloads = Queue::pushed(SyncTargetJob::class)->map(fn (SyncTargetJob $job) => serialize($job))->all();
    expect($payloads)->not->toBeEmpty();

    restartApplication();

    foreach ([1, 2] as $attempt) { // a retry, then a duplicate retry
        foreach ($payloads as $payload) {
            unserialize($payload)->handle();
        }
        expect(traces($article))->toBe(['article' => false, 'comments' => 0, 'copies' => []]);
    }
});

it('keeps one journal entry per record when two keys have the same string form', function () {
    $driver = MongoAutoSyncDriver::forResource(ArticleResource::class);
    // Both numeric keys can be created through Eloquent. TypedKeysTest also covers native BSON imports.
    $number = Article::query()->create(['id' => 123, 'title' => 'Number', 'status' => 'draft']);
    $digits = Article::query()->create(['id' => '123', 'title' => 'Digits', 'status' => 'draft']);
    $generated = Article::query()->create(['title' => 'Generated', 'status' => 'draft']);
    // the cleanup of Number and Generated fails on their child
    Comment::query()->create(['body' => 'Number cleanup failed', 'article_id' => $number->getKey()]);
    Comment::query()->create(['body' => 'Generated cleanup failed', 'article_id' => (string) $generated->getKey()]);
    Comment::deleting(fn (Comment $comment) => throw new RuntimeException($comment->body));

    expect(fn () => $driver->delete($number))->toThrow(RuntimeException::class, 'Number cleanup failed')
        ->and(fn () => $driver->delete($generated))->toThrow(RuntimeException::class, 'Generated cleanup failed');
    // the twin is deleted normally: its entry opens and closes without touching the failed one
    expect($driver->delete($digits))->toBeTrue();

    expect(array_map(fn (array $entry) => get_debug_type($entry['key']), journal()))->toBe(['int', ObjectId::class]);

    restartApplication();
    Comment::query()->update(['body' => 'fixed']);
    $this->artisan('filament-mongodb:resume-deletions', ['--dry-run' => true])
        ->expectsOutputToContain(Article::class.' [123]')
        ->expectsOutputToContain(Article::class." [{$generated->getKey()}]")
        ->assertSuccessful();
    $this->artisan('filament-mongodb:resume-deletions')->assertSuccessful();
    expect(journal())->toBe([]);
});

it('warns when failed background jobs are not kept', function () {
    config()->set('laravel-mongo-auto-sync.use_background_sync', true);
    config()->set('queue.failed.driver', 'null');

    $this->artisan('filament-mongodb:resume-deletions')->expectsOutputToContain('queue.failed.driver is null')->assertSuccessful();

    config()->set('queue.failed.driver', 'database-uuids');
    $this->artisan('filament-mongodb:resume-deletions')->doesntExpectOutputToContain('queue.failed.driver')->assertSuccessful();
});

/**
 * filament-mongodb:resume-deletions run by another process while this one is paused (inside a model listener).
 *
 * @param  array<string, mixed>  $options
 */
function resumeElsewhere(array $options = []): string
{
    Artisan::call('filament-mongodb:resume-deletions', $options);

    return Artisan::output();
}

/**
 * @return array<string, mixed>
 */
function rawEntry(): array
{
    expect(journal())->toHaveCount(1);

    return journal()[0];
}

it('cleans the inverse copies of a category deleted from a projected table', function (bool $background) {
    $article = linkedArticle('Both categories', [$this->news, $this->tech], $this->tech, comments: 0);
    CategoryResource::$scope = fn ($query) => $query->select(['id', 'name']);

    try {
        $row = CategoryResource::getEloquentQuery()->whereKey($this->news->getKey())->sole();
        expect($row->getAttributes())->not->toHaveKey('articles');
        config()->set('laravel-mongo-auto-sync.use_background_sync', $background);
        if ($background) {
            Queue::fake();
        }

        livewire(ListCategories::class)->callAction(TestAction::make('delete')->table($row))->assertNotified();

        if ($background) {
            Queue::assertPushed(SyncTargetJob::class);
            Queue::pushed(SyncTargetJob::class)->each(fn (SyncTargetJob $job) => $job->handle());
        }
    } finally {
        CategoryResource::$scope = null;
    }

    $stored = rawDocument('articles', $article->getKey());
    expect(rawDocument('categories', $this->news->getKey()))->toBeNull()
        ->and(array_map('strval', array_column($stored['categories'], 'ref_id')))->toBe([(string) $this->tech->getKey()])
        ->and((string) $stored['primary_category']['ref_id'])->toBe((string) $this->tech->getKey())
        ->and(journal())->toBe([]);
})->with(['synchronous' => false, 'queued' => true]);

it('resumes a failed cleanup using all the references in a projected source', function () {
    $article = linkedArticle('Projected journal', [$this->news], $this->tech, comments: 1);
    $projected = Article::query()->select(['id', 'title'])->whereKey($article->getKey())->sole();
    expect($projected->getAttributes())->not->toHaveKey('categories');
    Comment::deleting(fn () => throw new RuntimeException('worker stopped'));

    expect(fn () => MongoAutoSyncDriver::forResource(ArticleResource::class)->delete($projected))
        ->toThrow(RuntimeException::class, 'worker stopped');
    $snapshot = rawEntry()['attributes'];
    expect((string) $snapshot['categories'][0]['ref_id'])->toBe((string) $this->news->getKey())
        ->and((string) $snapshot['primary_category']['ref_id'])->toBe((string) $this->tech->getKey());

    restartApplication();
    $this->artisan('filament-mongodb:resume-deletions')->assertSuccessful();
    expect(traces($article))->toBe(['article' => false, 'comments' => 0, 'copies' => []])
        ->and(journal())->toBe([]);
});

it('keeps the selected category id when the Resource has ungrouped OR conditions', function () {
    // Both Tech records meet the second condition. The earlier one must survive.
    $selected = Category::query()->create(['name' => 'Selected tech', 'slug' => 'tech']);
    $selectedKey = $selected->getKey();
    $archived = Category::query()->create(['name' => 'Archived', 'slug' => 'archive']);
    CategoryResource::$scope = fn ($query) => $query->where('slug', 'news')->orWhere('slug', 'tech');

    try {
        $driver = MongoAutoSyncDriver::forResource(CategoryResource::class);
        expect($driver->delete($selected))->toBeTrue()
            ->and(fn () => $driver->delete($archived))->toThrow(ModelNotFoundException::class);
    } finally {
        CategoryResource::$scope = null;
    }

    expect(rawDocument('categories', $selectedKey))->toBeNull()
        ->and(rawDocument('categories', $archived->getKey())['name'])->toBe('Archived')
        ->and(rawDocument('categories', $this->tech->getKey())['name'])->toBe('Tech')
        ->and(rawDocument('categories', $this->news->getKey())['name'])->toBe('News')
        ->and(journal())->toBe([]);
});

it('removes a synchronous reverse EmbedsOne while preserving a reassigned or unrelated primary category', function () {
    $linked = linkedArticle('Still linked', [], $this->news, comments: 0);
    $reassigned = linkedArticle('Reassigned', [], $this->news, comments: 0);
    $unrelated = linkedArticle('Unrelated', [], $this->tech, comments: 0);
    $newPrimary = rawDocument('articles', $unrelated->getKey())['primary_category'];
    expect((string) rawDocument('articles', $linked->getKey())['primary_category']['ref_id'])->toBe((string) $this->news->getKey());

    // The inverse changed after the source snapshot. Removing an old link must compare its current ref_id.
    Category::deleted(function () use ($reassigned, $newPrimary) {
        DB::connection('mongodb')->getDatabase()->selectCollection('articles')->updateOne(
            ['_id' => $reassigned->getAttributes()['id']],
            ['$set' => ['primary_category' => $newPrimary]],
        );
    });

    livewire(ListCategories::class)->callAction(TestAction::make('delete')->table($this->news))->assertNotified();

    expect(rawDocument('articles', $linked->getKey())['primary_category']['ref_id'] ?? null)->toBeNull()
        ->and(rawDocument('articles', $reassigned->getKey())['primary_category'])->toEqual($newPrimary)
        ->and(rawDocument('articles', $unrelated->getKey())['primary_category'])->toEqual($newPrimary)
        ->and(journal())->toBe([]);
});

it('preserves the original journal and the replacement record when an import reuses a deleted key', function (bool $legacy) {
    $original = linkedArticle('Original', [$this->news], $this->news, comments: 1);
    $key = $original->getAttributes()['id'];
    Comment::deleting(fn () => throw new RuntimeException('interrupted cleanup'));
    expect(fn () => MongoAutoSyncDriver::forResource(ArticleResource::class)->delete($original))
        ->toThrow(RuntimeException::class, 'interrupted cleanup');
    $entry = rawEntry();
    $snapshot = $entry['attributes'];
    if ($legacy) {
        $journalCollection = DB::connection('mongodb')->getDatabase()->selectCollection(PendingDeletion::COLLECTION);
        $journalCollection->deleteOne(['_id' => $entry['_id']]);
        $entry['_id'] = new ObjectId;
        unset($entry['source_deleted']);
        $journalCollection->insertOne($entry);
    }
    expect(rawDocument('articles', $key))->toBeNull();

    restartApplication();
    $collection = DB::connection('mongodb')->getDatabase()->selectCollection('articles');
    $newPrimary = ['ref_id' => (string) $this->tech->getKey(), 'name' => 'Tech'];
    $collection->insertOne(['_id' => $key, 'title' => 'Replacement', 'status' => 'draft', 'primary_category' => $newPrimary]);
    Comment::query()->create(['body' => 'Replacement child', 'article_id' => (string) $key]);
    $replacement = Article::query()->where('title', 'Replacement')->sole();

    expect(fn () => MongoAutoSyncDriver::forResource(ArticleResource::class)->delete($replacement))
        ->toThrow(IncompleteDeletionException::class, 'key is in use');
    foreach ([[], ['--forget-not-deleted' => true]] as $options) {
        $this->artisan('filament-mongodb:resume-deletions', $options)->expectsOutputToContain('key is in use')->assertFailed();
    }

    expect(rawEntry()['attributes'])->toEqual($snapshot)
        ->and(rawDocument('articles', $key)['primary_category'])->toEqual($newPrimary)
        ->and(Comment::query()->where('article_id', (string) $key)->orderBy('body')->pluck('body')->all())
        ->toBe(['Original 1', 'Replacement child']);
})->with(['current journal' => false, 'legacy journal with generated ObjectId' => true]);

it('preserves both generations when a deleted listener imports a replacement before cleanup', function (bool $listenerFails) {
    $original = linkedArticle('First generation', [$this->news], $this->news, comments: 1);
    Article::deleted(function (Article $deleted) use ($listenerFails) {
        DB::connection('mongodb')->getDatabase()->selectCollection('articles')->insertOne([
            '_id' => $deleted->getAttributes()['id'], 'title' => 'Second generation', 'status' => 'draft',
        ]);
        Comment::query()->create(['body' => 'New child', 'article_id' => (string) $deleted->getKey()]);
        if ($listenerFails) {
            throw new RuntimeException('import hook failed');
        }
    });

    expect(fn () => MongoAutoSyncDriver::forResource(ArticleResource::class)->delete($original))
        ->toThrow($listenerFails ? RuntimeException::class : IncompleteDeletionException::class, $listenerFails ? 'import hook failed' : 'key is in use');

    $entry = rawEntry();
    expect($entry['status'])->toBe('failed')
        ->and($entry['error'])->toContain('key is in use')
        ->and($entry['attributes']['title'])->toBe('First generation')
        ->and(rawDocument('articles', $original->getKey())['title'])->toBe('Second generation')
        ->and(traces($original))->toBe([
            'article' => true, 'comments' => 2, 'copies' => ['news.articles', 'news.primary_articles'],
        ]);
})->with(['listener returns' => false, 'listener throws' => true]);

describe('ownership of a journal entry', function () {
    it('keeps the entry of a deletion that a resume meets before delete(), and finishes its failed cleanup later', function () {
        $article = linkedArticle('Overlap', [$this->news, $this->tech], $this->news);
        $other = linkedArticle('Other', [$this->news], $this->tech, comments: 1);
        $during = null;
        // the writer is paused after journaling, before the document is deleted: a resume runs on the same entry
        Article::deleting(function (Article $deleting) use (&$during) {
            $during = resumeElsewhere();
            expect(rawDocument('articles', $deleting->getKey()))->not->toBeNull()
                ->and(rawEntry()['status'])->toBe('deleting');
        });
        Comment::deleting(fn (Comment $comment) => $comment->body === 'Overlap 2' ? throw new RuntimeException('child delete failed') : null);

        expect(fn () => livewire(EditArticle::class, ['record' => (string) $article->getKey()])->callAction('delete'))
            ->toThrow(RuntimeException::class, 'child delete failed');

        expect($during)->toContain('in progress')
            ->and(rawDocument('articles', $article->getKey()))->toBeNull()
            ->and(traces($article)['comments'])->toBe(2)
            ->and(rawEntry())->toMatchArray(['model' => Article::class, 'key' => $article->getAttributes()['id'], 'status' => 'failed', 'lease_until' => null, 'attempts' => 0])
            ->and(rawEntry()['error'])->toContain('child delete failed');

        restartApplication();
        $this->artisan('filament-mongodb:resume-deletions')->expectsOutputToContain('finished')->assertSuccessful();
        $this->artisan('filament-mongodb:resume-deletions')->expectsOutputToContain('No pending deletion')->assertSuccessful();

        expect(traces($article))->toBe(['article' => false, 'comments' => 0, 'copies' => []])
            ->and(journal())->toBe([])
            ->and(traces($other))->toBe(['article' => true, 'comments' => 1, 'copies' => ['news.articles', 'tech.primary_articles']]);
    });

    it('journals again a deletion whose entry a resume dropped as never deleted, after its lease expired', function () {
        $article = linkedArticle('Late writer', [$this->news], $this->tech);
        $during = null;
        Article::deleting(function () use (&$during) {
            // the writer stays paused for longer than its lease: the resume takes the stored record as never deleted
            test()->travel(PendingDeletion::DEFAULT_LEASE_SECONDS + 1)->seconds();
            $during = resumeElsewhere();
            expect(rawEntry()['status'])->toBe('not deleted');
        });
        Comment::deleting(fn () => throw new RuntimeException('child delete failed'));

        expect(fn () => MongoAutoSyncDriver::forResource(ArticleResource::class)->delete($article))->toThrow(RuntimeException::class, 'child delete failed');

        // the writer then deleted the record: its entry is back, with the failed cleanup
        expect($during)->toContain('not deleted')
            ->and(rawDocument('articles', $article->getKey()))->toBeNull()
            ->and(rawEntry())->toMatchArray(['status' => 'failed', 'resource' => ArticleResource::class])
            ->and(traces($article)['comments'])->toBe(3);

        restartApplication();
        $this->artisan('filament-mongodb:resume-deletions')->expectsOutputToContain('finished')->assertSuccessful();
        expect(traces($article))->toBe(['article' => false, 'comments' => 0, 'copies' => []])
            ->and(journal())->toBe([]);
    });

    it('lets only one of two resumes claim an entry', function () {
        $article = linkedArticle('Contended', [$this->news], $this->news);
        Comment::deleting(fn () => throw new RuntimeException('child delete failed'));
        expect(fn () => MongoAutoSyncDriver::forResource(ArticleResource::class)->delete($article))->toThrow(RuntimeException::class);

        restartApplication();
        // both workers listed the same entry; the second one runs while the first one is inside the cleanup
        $listed = rawEntry();
        $second = null;
        Comment::deleting(function () use ($listed, &$second) {
            $second ??= PendingDeletion::resume($listed);
        });

        expect(PendingDeletion::resume($listed))->toBe('finished')
            ->and($second)->toBe('in progress')
            // a worker that listed the entry before it was finished leaves it alone
            ->and(PendingDeletion::resume($listed))->toBe('changed, skipped')
            ->and(traces($article))->toBe(['article' => false, 'comments' => 0, 'copies' => []])
            ->and(journal())->toBe([]);
    });

    it('never lets a late resume close an entry that a newer operation owns', function () {
        $article = linkedArticle('Stale worker', [$this->news], $this->news);
        Comment::deleting(fn () => throw new RuntimeException('child delete failed'));
        expect(fn () => MongoAutoSyncDriver::forResource(ArticleResource::class)->delete($article))->toThrow(RuntimeException::class);

        restartApplication();
        $phase = 'first';
        $newer = null;
        Comment::deleting(function () use (&$phase, &$newer) {
            if ($phase === 'first') {
                // the first worker stalls for longer than its lease; a newer worker claims the entry and fails
                $phase = 'newer';
                test()->travel(PendingDeletion::DEFAULT_LEASE_SECONDS + 1)->seconds();
                try {
                    PendingDeletion::resume(rawEntry());
                } catch (RuntimeException $exception) {
                    $newer = $exception->getMessage();
                }
                $phase = 'late';
            } elseif ($phase === 'newer') {
                throw new RuntimeException('newer worker failed');
            }
        });

        $owner = fn () => rawEntry()['operation'];
        expect(PendingDeletion::resume(rawEntry()))->toBe('finished, taken over')
            ->and($newer)->toBe('newer worker failed')
            // the late worker finished the cleanup but did not close the newer operation's entry
            ->and(traces($article))->toBe(['article' => false, 'comments' => 0, 'copies' => []])
            ->and(rawEntry())->toMatchArray(['status' => 'failed', 'error' => 'RuntimeException: newer worker failed', 'attempts' => 2])
            ->and($owner())->toBeInstanceOf(ObjectId::class);

        restartApplication();
        $this->artisan('filament-mongodb:resume-deletions')->expectsOutputToContain('finished')->assertSuccessful();
        expect(journal())->toBe([]);
    });

    it('waits for the lease of a deletion that stopped after delete(), then finishes it', function () {
        $article = linkedArticle('Stopped after', [$this->news], $this->tech);
        $pending = PendingDeletion::open($article, ArticleResource::class);
        $article->delete();
        $pending->deleted();
        // the process stops before the cleanup

        restartApplication();
        $this->artisan('filament-mongodb:resume-deletions')->expectsOutputToContain('in progress')->assertSuccessful();
        expect(traces($article))->toBe(['article' => false, 'comments' => 3, 'copies' => ['news.articles', 'tech.primary_articles']]);

        $this->travel(PendingDeletion::DEFAULT_LEASE_SECONDS + 1)->seconds();
        $this->artisan('filament-mongodb:resume-deletions')->expectsOutputToContain('finished')->assertSuccessful();
        expect(traces($article))->toBe(['article' => false, 'comments' => 0, 'copies' => []])
            ->and(journal())->toBe([]);
    });

    it('honours a configured lease', function () {
        config()->set('filament-mongodb.deletion_lease_seconds', 30);
        $article = linkedArticle('Short lease', [$this->news], $this->news);
        PendingDeletion::open($article, ArticleResource::class);

        $this->travel(29)->seconds();
        expect(resumeElsewhere())->toContain('in progress');
        $this->travel(2)->seconds();
        expect(resumeElsewhere())->toContain('not deleted')
            ->and(rawEntry()['status'])->toBe('not deleted');
    });

    it('resumes the entries journaled before operations and leases existed', function () {
        $stored = linkedArticle('Old stored', [$this->news], $this->news);
        $deleted = linkedArticle('Old deleted', [$this->tech], $this->tech);
        $deleted->delete();
        foreach ([$stored, $deleted] as $article) {
            DB::connection('mongodb')->getDatabase()->selectCollection(PendingDeletion::COLLECTION)->insertOne([
                'model' => Article::class, 'key' => $article->getAttributes()['id'], 'connection' => 'mongodb', 'context' => null,
                'resource' => ArticleResource::class, 'attributes' => $article->getAttributes(), 'status' => 'pending', 'error' => null, 'attempts' => 0,
            ]);
        }

        restartApplication();
        $this->artisan('filament-mongodb:resume-deletions')->expectsOutputToContain('not deleted')->expectsOutputToContain('finished')->assertSuccessful();

        expect(traces($stored))->toBe(['article' => true, 'comments' => 3, 'copies' => ['news.articles', 'news.primary_articles']])
            ->and(traces($deleted))->toBe(['article' => false, 'comments' => 0, 'copies' => []])
            // the entry of the stored record keeps its ObjectId _id
            ->and(rawEntry())->toMatchArray(['key' => $stored->getAttributes()['id'], 'status' => 'not deleted'])
            ->and(rawEntry()['_id'])->toBeInstanceOf(ObjectId::class);

        // deleted from the panel now, the record gets an entry of its own; the old one is finished once it is gone
        MongoAutoSyncDriver::forResource(ArticleResource::class)->delete(Article::query()->find($stored->getKey()));
        expect(journal())->toHaveCount(1);
        $this->artisan('filament-mongodb:resume-deletions')->expectsOutputToContain('finished')->assertSuccessful();
        expect(journal())->toBe([])
            ->and(traces($stored))->toBe(['article' => false, 'comments' => 0, 'copies' => []]);
    });

    it('keeps a recoverable entry when a deletion paused past its lease deletes its record and stops before journaling it again', function () {
        $article = linkedArticle('Paused writer', [$this->news], $this->tech);
        // the writer journals, then stays paused for longer than its lease, before delete()
        $pending = PendingDeletion::open($article, ArticleResource::class);
        $this->travel(PendingDeletion::DEFAULT_LEASE_SECONDS + 1)->seconds();
        expect(resumeElsewhere())->toContain('not deleted')
            ->and(rawEntry()['status'])->toBe('not deleted');

        // it wakes up, deletes the record and stops between delete() and deleted()
        $article->delete();
        unset($pending);

        restartApplication();
        $this->artisan('filament-mongodb:resume-deletions')->expectsOutputToContain('finished')->assertSuccessful();
        expect(traces($article))->toBe(['article' => false, 'comments' => 0, 'copies' => []])
            ->and(journal())->toBe([]);
    });

    it('closes the kept entry of a record that is deleted again from the panel', function () {
        $article = linkedArticle('Deleted again', [$this->news], $this->news);
        PendingDeletion::open($article, ArticleResource::class);
        $this->travel(PendingDeletion::DEFAULT_LEASE_SECONDS + 1)->seconds();
        expect(resumeElsewhere())->toContain('not deleted');

        livewire(EditArticle::class, ['record' => (string) $article->getKey()])->callAction('delete');

        expect(traces($article))->toBe(['article' => false, 'comments' => 0, 'copies' => []])
            ->and(journal())->toBe([]);
    });

    it('lets one of several processes deleting the same record at the same time take its entry', function () {
        if (! function_exists('pcntl_fork')) {
            $this->markTestSkipped('needs pcntl to run concurrent processes');
        }

        $articles = [];
        for ($i = 1; $i <= 5; $i++) {
            $articles[] = linkedArticle("Concurrent {$i}", [$this->news], $this->news, comments: 0);
        }

        $outcomes = [];
        foreach ($articles as $article) {
            // eight processes journal the same record, released together; each reports how it ended in its exit code
            $start = microtime(true) + 0.3;
            $children = [];
            for ($worker = 0; $worker < 8; $worker++) {
                $pid = pcntl_fork();
                if ($pid === 0) {
                    $code = 1;
                    try {
                        DB::purge('mongodb');
                        time_sleep_until($start);
                        PendingDeletion::open($article, ArticleResource::class);
                        $code = 0;
                    } catch (DeletionInProgressException) {
                        $code = 3;
                    } finally {
                        // leave at once, without running the rest of the suite or PHPUnit's shutdown
                        pcntl_exec('/bin/sh', ['-c', "exit {$code}"]);
                    }
                }
                $children[] = $pid;
            }
            $codes = [];
            foreach ($children as $pid) {
                pcntl_waitpid($pid, $status);
                $codes[] = pcntl_wexitstatus($status);
            }
            sort($codes);
            $outcomes[] = $codes;
        }
        DB::purge('mongodb');

        // one process took each entry, the others were refused before deleting anything
        expect($outcomes)->toBe(array_fill(0, 5, [0, 3, 3, 3, 3, 3, 3, 3]));
        $entries = journal();
        expect($entries)->toHaveCount(5)
            ->and(array_map(fn (array $entry) => $entry['_id'], $entries))->toEqual(array_map(fn (Article $article) => ['model' => Article::class, 'key' => $article->getAttributes()['id']], $articles));
    });

    it('refuses a second deletion of a record while the first one runs, so a veto of the second cannot drop the first one\'s entry', function () {
        $article = linkedArticle('Twice', [$this->news], $this->tech);
        $second = null;
        $calls = 0;
        Article::deleting(function () use ($article, &$second, &$calls) {
            if (++$calls > 1) {
                return false; // the second deletion is vetoed
            }
            // the first deletion is paused after journaling: a second one of the same record starts
            try {
                $second = MongoAutoSyncDriver::forResource(ArticleResource::class)->delete(Article::query()->find($article->getKey()));
            } catch (DeletionInProgressException $exception) {
                $second = $exception->getMessage();
            }
        });
        Comment::deleting(fn () => throw new RuntimeException('child delete failed'));

        expect(fn () => MongoAutoSyncDriver::forResource(ArticleResource::class)->delete($article))->toThrow(RuntimeException::class, 'child delete failed');

        // the first deletion keeps its entry, with its failed cleanup
        expect($second)->toBeString()->toContain('is refused: another deletion of this record')
            ->and(rawDocument('articles', $article->getKey()))->toBeNull()
            ->and(rawEntry())->toMatchArray(['status' => 'failed', 'error' => 'RuntimeException: child delete failed'])
            ->and(traces($article)['comments'])->toBe(3);

        restartApplication();
        $this->artisan('filament-mongodb:resume-deletions')->expectsOutputToContain('finished')->assertSuccessful();
        expect(traces($article))->toBe(['article' => false, 'comments' => 0, 'copies' => []])
            ->and(journal())->toBe([]);
    });

    it('leaves the entry to the operation that took it after the lease expired, so that its failed cleanup stays recoverable', function () {
        $article = linkedArticle('Expired writer', [$this->news], $this->tech);
        // A journals, then stays paused for longer than its lease, before delete()
        $first = PendingDeletion::open($article, ArticleResource::class);
        $this->travel(PendingDeletion::DEFAULT_LEASE_SECONDS + 1)->seconds();

        $firstFinished = null;
        $phase = 'second';
        Comment::deleting(function () use ($article, $first, &$firstFinished, &$phase) {
            if ($phase !== 'second') {
                return null;
            }
            // B, a second deletion that took the expired entry, is inside its cleanup: A wakes up and goes on
            $phase = 'first';
            $article->delete();
            $first->deleted();
            $firstFinished = $first->finish(dispatchJobs: false);
            // then B's cleanup fails
            throw new RuntimeException('second cleanup failed');
        });

        expect(fn () => MongoAutoSyncDriver::forResource(ArticleResource::class)->delete(Article::query()->find($article->getKey())))
            ->toThrow(RuntimeException::class, 'second cleanup failed');

        // A did not take the entry back from B, nor close it: B's failure is recorded in it
        expect($firstFinished)->toBeFalse()
            ->and(rawEntry())->toMatchArray(['status' => 'failed', 'error' => 'RuntimeException: second cleanup failed']);

        restartApplication();
        $this->artisan('filament-mongodb:resume-deletions')->expectsOutputToContain('finished')->assertSuccessful();
        expect(traces($article))->toBe(['article' => false, 'comments' => 0, 'copies' => []])
            ->and(journal())->toBe([]);
    });

    it('keeps the entry that a vetoed deletion took over, for the earlier deletion that may still delete the record', function () {
        $article = linkedArticle('Vetoed takeover', [$this->news], $this->tech);
        // A journals, then stays paused for longer than its lease, before delete()
        PendingDeletion::open($article, ArticleResource::class);
        $this->travel(PendingDeletion::DEFAULT_LEASE_SECONDS + 1)->seconds();

        // B takes the expired entry and is vetoed
        Article::deleting(fn () => false);
        expect(MongoAutoSyncDriver::forResource(ArticleResource::class)->delete(Article::query()->find($article->getKey())))->toBeFalse()
            ->and(rawEntry())->toMatchArray(['status' => 'not deleted', 'lease_until' => null]);

        // A wakes up, deletes the record and stops before journaling it again
        restartApplication();
        $article->delete();

        $this->artisan('filament-mongodb:resume-deletions')->expectsOutputToContain('finished')->assertSuccessful();
        expect(traces($article))->toBe(['article' => false, 'comments' => 0, 'copies' => []])
            ->and(journal())->toBe([]);
    });

    it('reports any other journal write error as it is, before deleting anything', function () {
        $article = linkedArticle('Unwritable', [$this->news], $this->news);
        // a collection validator that rejects every entry: a write error other than a duplicate key
        DB::connection('mongodb')->getDatabase()->createCollection(PendingDeletion::COLLECTION, ['validator' => ['status' => ['$in' => ['never']]]]);

        expect(fn () => MongoAutoSyncDriver::forResource(ArticleResource::class)->delete($article))
            ->toThrow(fn (BulkWriteException $exception) => expect($exception->getCode())->toBe(121));

        expect(traces($article))->toBe(['article' => true, 'comments' => 3, 'copies' => ['news.articles', 'news.primary_articles']])
            ->and(journal())->toBe([]);
    });

    it('reports a deletion refused by a running one as a failed record of a bulk deletion', function () {
        $running = linkedArticle('Running', [$this->news], $this->news);
        $other = linkedArticle('Free', [$this->tech], $this->tech);
        PendingDeletion::open($running, ArticleResource::class);

        livewire(ListArticles::class)
            ->selectTableRecords([(string) $running->getKey(), (string) $other->getKey()])
            ->callAction(TestAction::make('delete')->table()->bulk())
            ->assertNotified(trans_choice('filament-actions::delete.multiple.notifications.deleted_partial.title', 1, ['count' => 1, 'total' => 2]));

        expect(traces($running))->toBe(['article' => true, 'comments' => 3, 'copies' => ['news.articles', 'news.primary_articles']])
            ->and(traces($other))->toBe(['article' => false, 'comments' => 0, 'copies' => []])
            ->and(rawEntry())->toMatchArray(['key' => $running->getAttributes()['id'], 'status' => 'deleting']);
    });

    it('leaves no entry when the deletion that a resume met is vetoed', function () {
        $article = linkedArticle('Vetoed meanwhile', [$this->news], $this->news);
        $during = null;
        Article::deleting(function () use (&$during) {
            $during = resumeElsewhere();

            return false;
        });

        expect(MongoAutoSyncDriver::forResource(ArticleResource::class)->delete($article))->toBeFalse()
            ->and($during)->toContain('in progress')
            ->and(traces($article))->toBe(['article' => true, 'comments' => 3, 'copies' => ['news.articles', 'news.primary_articles']])
            ->and(journal())->toBe([]);
    });

    it('keeps the entry of a soft deletion that a resume met, and finishes it without restoring the record', function () {
        $article = linkedArticle('Soft overlap', [$this->news], $this->tech);
        $during = null;
        TrashableArticle::deleting(function () use (&$during) {
            $during = resumeElsewhere();
        });
        Comment::deleting(fn () => throw new RuntimeException('child delete failed'));

        expect(fn () => MongoAutoSyncDriver::forResource(ArticleResource::class)->delete(TrashableArticle::query()->find($article->getKey())))
            ->toThrow(RuntimeException::class);

        expect($during)->toContain('in progress')
            ->and(rawDocument('articles', $article->getKey())['deleted_at'])->not->toBeNull()
            ->and(rawEntry())->toMatchArray(['model' => TrashableArticle::class, 'status' => 'failed']);

        restartApplication();
        $this->artisan('filament-mongodb:resume-deletions')->expectsOutputToContain('finished')->assertSuccessful();

        expect(rawDocument('articles', $article->getKey())['deleted_at'])->not->toBeNull()
            ->and(traces($article)['comments'])->toBe(0)
            ->and(traces($article)['copies'])->toBe([])
            ->and(journal())->toBe([]);
    });

    it('keeps the entry of a tenant deletion that a resume of that tenant met', function () {
        config()->set('laravel-mongo-auto-sync.context_resolver', DatabasePerTenantResolver::class);
        $resolver = new DatabasePerTenantResolver;

        try {
            $article = $resolver->run('acme', function () {
                $news = Category::query()->create(['name' => 'News', 'slug' => 'news']);
                $article = linkedArticle('Tenant overlap', [$news], $news);
                $during = null;
                Article::deleting(function () use (&$during) {
                    $during = resumeElsewhere(['--tenant' => ['acme']]);
                });
                Comment::deleting(fn () => throw new RuntimeException('child delete failed'));

                expect(fn () => MongoAutoSyncDriver::forResource(ArticleResource::class)->delete($article))->toThrow(RuntimeException::class);
                expect($during)->toContain('in progress')
                    ->and(rawEntry())->toMatchArray(['status' => 'failed', 'context' => ['connection' => 'mongodb', 'database' => DatabasePerTenantResolver::database('acme'), 'tenant' => 'acme']]);

                return $article;
            });
            expect(journal())->toBe([]);

            restartApplication();
            config()->set('laravel-mongo-auto-sync.context_resolver', DatabasePerTenantResolver::class);
            $this->artisan('filament-mongodb:resume-deletions', ['--tenant' => ['acme']])->expectsOutputToContain('finished')->assertSuccessful();

            $resolver->run('acme', fn () => expect(traces($article))->toBe(['article' => false, 'comments' => 0, 'copies' => []])
                ->and(journal())->toBe([]));
        } finally {
            $resolver->run('acme', fn () => DB::connection('mongodb')->getDatabase()->drop());
        }
    });
});

describe('a child whose deletion is vetoed', function () {
    it('reports an incomplete deletion and keeps it pending until the veto is lifted', function () {
        $article = linkedArticle('Veto', [$this->news, $this->tech], $this->news, comments: 2);
        $other = linkedArticle('Other', [$this->news], $this->tech, comments: 1);
        $vetoedKey = Comment::query()->where('body', 'Veto 2')->sole()->getAttributes()['id'];
        // the first child is deleted, the listener of the second one returns false
        Comment::deleting(fn (Comment $comment) => $comment->body === 'Veto 2' ? false : null);

        expect(fn () => livewire(EditArticle::class, ['record' => (string) $article->getKey()])->callAction('delete'))
            ->toThrow(IncompleteDeletionException::class, "the referenced children comments [{$vetoedKey}] were not deleted");

        expect(rawDocument('articles', $article->getKey()))->toBeNull()
            ->and(traces($article))->toBe(['article' => false, 'comments' => 1, 'copies' => []])
            ->and(rawDocument('comments', $vetoedKey)['body'])->toBe('Veto 2')
            ->and(rawEntry())->toMatchArray(['status' => 'failed', 'lease_until' => null])
            ->and(rawEntry()['error'])->toStartWith(IncompleteDeletionException::class.': The deletion of '.Article::class);

        // a resume while the veto still holds: still incomplete, still pending
        $this->artisan('filament-mongodb:resume-deletions')->expectsOutputToContain('is incomplete')->assertFailed();
        expect(rawEntry())->toMatchArray(['status' => 'failed', 'attempts' => 1])
            ->and(traces($article)['comments'])->toBe(1);

        restartApplication(); // the veto is lifted
        $this->artisan('filament-mongodb:resume-deletions')->expectsOutputToContain('finished')->assertSuccessful();
        $this->artisan('filament-mongodb:resume-deletions')->expectsOutputToContain('No pending deletion')->assertSuccessful();

        expect(traces($article))->toBe(['article' => false, 'comments' => 0, 'copies' => []])
            ->and(journal())->toBe([])
            ->and(traces($other))->toBe(['article' => true, 'comments' => 1, 'copies' => ['news.articles', 'tech.primary_articles']]);
    });

    it('reports a vetoed child of a bulk deletion as a failed record', function () {
        $vetoed = linkedArticle('Bulk veto', [$this->news], $this->news, comments: 1);
        $clean = linkedArticle('Bulk clean', [$this->tech], $this->tech, comments: 1);
        Comment::deleting(fn (Comment $comment) => $comment->body === 'Bulk veto 1' ? false : null);

        livewire(ListArticles::class)
            ->selectTableRecords([(string) $vetoed->getKey(), (string) $clean->getKey()])
            ->callAction(TestAction::make('delete')->table()->bulk())
            ->assertNotified(trans_choice('filament-actions::delete.multiple.notifications.deleted_partial.title', 1, ['count' => 1, 'total' => 2]));

        expect(traces($vetoed))->toBe(['article' => false, 'comments' => 1, 'copies' => []])
            ->and(traces($clean))->toBe(['article' => false, 'comments' => 0, 'copies' => []])
            ->and(rawEntry()['key'])->toEqual($vetoed->getAttributes()['id']);
    });
});

describe('second review', function () {
    /**
     * The reverse EmbedsOne links of the articles, and the EmbedsMany copies left on the unrelated article.
     *
     * @return array<string, mixed>
     */
    function reverseLinks(Article $linked, Article $reassigned, Article $unrelated): array
    {
        return [
            'linked' => rawDocument('articles', $linked->getKey())['primary_category'] ?? null,
            'unrelated categories' => rawDocument('articles', $unrelated->getKey())['categories'] ?? [],
            'reassigned' => rawDocument('articles', $reassigned->getKey())['primary_category'] ?? null,
            'unrelated' => rawDocument('articles', $unrelated->getKey())['primary_category'] ?? null,
        ];
    }

    it('clears the reverse EmbedsOne of a category deleted from its table, and a replayed cleanup keeps reassigned and unrelated links', function (bool $background) {
        // only the reverse EmbedsOne links these articles to News: its removal alone touches them
        $linked = linkedArticle('Linked', [], $this->news, comments: 0);
        $reassigned = linkedArticle('Reassigned', [], $this->news, comments: 0);
        $unrelated = linkedArticle('Unrelated', [$this->news], $this->tech, comments: 0);
        $techPrimary = rawDocument('articles', $unrelated->getKey())['primary_category'];
        $touched = rawDocument('articles', $linked->getKey())['updated_at'];
        $this->travel(1)->minutes();
        $database = DB::connection('mongodb')->getDatabase();
        $captured = null;
        // after the snapshot and before the cleanup, another write moves this primary category to Tech
        Category::deleted(function () use ($database, $reassigned, $techPrimary, &$captured) {
            $database->selectCollection('articles')->updateOne(['_id' => $reassigned->getAttributes()['id']], ['$set' => ['primary_category' => $techPrimary]]);
            $captured = $database->selectCollection(PendingDeletion::COLLECTION)->findOne([]);
        });
        config()->set('laravel-mongo-auto-sync.use_background_sync', $background);
        $drain = function () use ($background) {
            if ($background) {
                Queue::pushed(SyncTargetJob::class)->each(fn (SyncTargetJob $job) => $job->handle());
            }
        };
        if ($background) {
            Queue::fake();
        }

        livewire(ListCategories::class)->callAction(TestAction::make('delete')->table($this->news))->assertNotified('Deleted');
        $drain();

        $expected = ['linked' => null, 'unrelated categories' => [], 'reassigned' => $techPrimary, 'unrelated' => $techPrimary];
        expect(reverseLinks($linked, $reassigned, $unrelated))->toEqual($expected)
            ->and(rawDocument('categories', $this->news->getKey()))->toBeNull()
            ->and((int) (string) rawDocument('articles', $linked->getKey())['updated_at'])->toBeGreaterThan((int) (string) $touched)
            ->and(journal())->toBe([])
            ->and($captured['attributes']['primary_articles'])->toHaveCount(2);

        // the same journaled cleanup runs again, from the maintenance command
        $database->selectCollection(PendingDeletion::COLLECTION)->insertOne(['status' => 'failed', 'source_deleted' => true, 'lease_until' => null, 'error' => 'replayed'] + (array) $captured);
        if ($background) {
            Queue::fake();
        }
        $this->artisan('filament-mongodb:resume-deletions')->expectsOutputToContain('finished')->assertSuccessful();
        $drain();
        $this->artisan('filament-mongodb:resume-deletions')->expectsOutputToContain('No pending deletion')->assertSuccessful();

        expect(reverseLinks($linked, $reassigned, $unrelated))->toEqual($expected)->and(journal())->toBe([]);
    })->with(['synchronous' => false, 'queued' => true]);

    it('deletes a projected article row with its complete stored snapshot', function (bool $background) {
        $article = linkedArticle('Projected row', [$this->news], $this->tech, comments: 1);
        $bystander = linkedArticle('Bystander', [$this->news], $this->tech, comments: 1);
        ArticleResource::$scope = fn ($query) => $query->select(['id', 'title']);
        $row = ArticleResource::getEloquentQuery()->whereKey($article->getKey())->sole();
        expect($row->getAttributes())->not->toHaveKey('categories')->not->toHaveKey('primary_category');
        config()->set('laravel-mongo-auto-sync.use_background_sync', $background);
        if ($background) {
            Queue::fake();
        }

        livewire(ListArticles::class)->callAction(TestAction::make('delete')->table($row))->assertNotified('Deleted');
        if ($background) {
            Queue::pushed(SyncTargetJob::class)->each(fn (SyncTargetJob $job) => $job->handle());
        }

        expect(traces($article))->toBe(['article' => false, 'comments' => 0, 'copies' => []])
            ->and(traces($bystander))->toBe(['article' => true, 'comments' => 1, 'copies' => ['news.articles', 'tech.primary_articles']])
            ->and(rawDocument('categories', $this->news->getKey())['name'])->toBe('News')
            ->and(rawDocument('categories', $this->tech->getKey())['name'])->toBe('Tech')
            ->and(journal())->toBe([]);
    })->with(['synchronous' => false, 'queued' => true]);

    it('recovers an interrupted deletion of a projected article row from its complete snapshot', function () {
        $article = linkedArticle('Projected interrupted', [$this->news], $this->tech, comments: 2);
        ArticleResource::$scope = fn ($query) => $query->select(['id', 'title']);
        $row = ArticleResource::getEloquentQuery()->whereKey($article->getKey())->sole();
        Comment::deleting(fn (Comment $comment) => $comment->body === 'Projected interrupted 2' ? throw new RuntimeException('worker stopped') : null);

        expect(fn () => livewire(ListArticles::class)->callAction(TestAction::make('delete')->table($row)))
            ->toThrow(RuntimeException::class, 'worker stopped');
        $entry = rawEntry();
        expect($entry['status'])->toBe('failed')
            ->and(array_map('strval', array_column($entry['attributes']['categories'], 'ref_id')))->toBe([(string) $this->news->getKey()])
            ->and((string) $entry['attributes']['primary_category']['ref_id'])->toBe((string) $this->tech->getKey());

        restartApplication();
        $this->artisan('filament-mongodb:resume-deletions')->expectsOutputToContain('finished')->assertSuccessful();

        expect(traces($article))->toBe(['article' => false, 'comments' => 0, 'copies' => []])->and(journal())->toBe([]);
    });

    it('recognises a source that is already gone instead of journaling a projection', function () {
        $article = linkedArticle('Gone', [$this->news], $this->tech, comments: 1);
        ArticleResource::$scope = fn ($query) => $query->select(['id', 'title']);
        $row = ArticleResource::getEloquentQuery()->whereKey($article->getKey())->sole();
        DB::connection('mongodb')->getDatabase()->selectCollection('articles')->deleteOne(['_id' => $row->getAttributes()['id']]);

        expect(fn () => MongoAutoSyncDriver::forResource(ArticleResource::class)->delete($row))->toThrow(ModelNotFoundException::class)
            ->and(journal())->toBe([])
            ->and(traces($article))->toBe(['article' => false, 'comments' => 1, 'copies' => ['news.articles', 'tech.primary_articles']]);
    });

    it('refuses a Resource query of another collection before journaling a deletion', function () {
        $article = linkedArticle('Live', [$this->news], $this->tech, comments: 1);
        $key = $article->getAttributes()['id'];
        DB::connection('mongodb')->getDatabase()->selectCollection('archived_articles')->insertOne(['_id' => $key, 'title' => 'Archived', 'status' => 'draft']);
        ArticleResource::$scope = fn ($query) => $query->from('archived_articles');
        $row = ArticleResource::getEloquentQuery()->whereKey($key)->sole();
        expect($row->title)->toBe('Archived');

        expect(fn () => MongoAutoSyncDriver::forResource(ArticleResource::class)->delete($row))
            ->toThrow(AutoSyncConfigurationException::class, 'must query the collection [articles]')
            ->and(traces($article))->toBe(['article' => true, 'comments' => 1, 'copies' => ['news.articles', 'tech.primary_articles']])
            ->and(journal())->toBe([]);
    });

    it('keeps the snapshot of a deletion that stopped before its confirmation when the key is reused', function (bool $veto, bool $background) {
        $original = linkedArticle('Original', [$this->news], $this->news, comments: 1);
        $key = $original->getAttributes()['id'];
        // the deletion journaled the record, deleted it and stopped before confirming it
        PendingDeletion::open(Article::query()->whereKey($key)->sole(), ArticleResource::class);
        DB::connection('mongodb')->getDatabase()->selectCollection('articles')->deleteOne(['_id' => $key]);
        $this->travel(PendingDeletion::DEFAULT_LEASE_SECONDS + 1)->seconds();

        restartApplication();
        DB::connection('mongodb')->getDatabase()->selectCollection('articles')->insertOne(['_id' => $key, 'title' => 'Replacement', 'status' => 'draft']);
        $replacement = Article::query()->whereKey($key)->sole();
        MongoAutoSyncDriver::forResource(ArticleResource::class)->update($replacement, ['categories' => [(string) $this->tech->getKey()], 'primary_category' => (string) $this->tech->getKey()]);
        expect(traces($original)['copies'])->toBe(['news.articles', 'news.primary_articles', 'tech.articles', 'tech.primary_articles']);

        // recovery cannot tell a replacement from a record it never deleted: it removes nothing
        $this->artisan('filament-mongodb:resume-deletions')->expectsOutputToContain('not deleted')->assertSuccessful();
        expect(rawDocument('articles', $key)['title'])->toBe('Replacement')
            ->and(traces($original)['copies'])->toBe(['news.articles', 'news.primary_articles', 'tech.articles', 'tech.primary_articles']);

        if ($veto) {
            Article::deleting(fn () => false);
        }
        config()->set('laravel-mongo-auto-sync.use_background_sync', $background);
        if ($background) {
            Queue::fake();
        }
        livewire(ListArticles::class)->callAction(TestAction::make('delete')->table(Article::query()->whereKey($key)->sole()));
        if ($background) {
            Queue::pushed(SyncTargetJob::class)->each(fn (SyncTargetJob $job) => $job->handle());
        }

        if ($veto) {
            $entry = rawEntry();
            expect($entry['status'])->toBe('not deleted')
                ->and(array_column($entry['superseded'], 'attributes')[0]['title'])->toBe('Original')
                ->and(traces($original)['copies'])->toBe(['news.articles', 'news.primary_articles', 'tech.articles', 'tech.primary_articles']);

            // forgetting the entry would also drop the only evidence of the first generation
            $this->travel(PendingDeletion::DEFAULT_LEASE_SECONDS + 1)->seconds();
            $this->artisan('filament-mongodb:resume-deletions', ['--forget-not-deleted' => true])->expectsOutputToContain('key is in use')->assertFailed();
            $this->artisan('filament-mongodb:resume-deletions')->expectsOutputToContain('not deleted')->assertSuccessful();
            expect(rawEntry()['status'])->toBe('not deleted')
                ->and(array_column(rawEntry()['superseded'], 'attributes')[0]['title'])->toBe('Original');

            return;
        }
        // both generations are gone: the copies of the original and of the replacement are removed
        expect(traces($original))->toBe(['article' => false, 'comments' => 0, 'copies' => []])->and(journal())->toBe([]);
    })->with(['replacement deleted' => false, 'deletion of the replacement vetoed' => true])->with(['synchronous' => false, 'queued' => true]);
});
