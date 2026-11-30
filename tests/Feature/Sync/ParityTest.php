<?php

/*
 * The Filament path must cost Auto Sync exactly what the direct call costs: same writes (batches and documents,
 * counted by the driver's command monitoring) on the synchronised collections, same SyncTargetJobs in
 * background mode, same stored result. Reads are reported, not compared: Filament reads the user, the record and
 * the select options.
 */

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\Article;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\Category;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\ArticleResource\Pages\CreateArticle;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\ArticleResource\Pages\EditArticle;
use OfflineAgency\FilamentMongoDB\Tests\Support\CommandCounter;
use OfflineAgency\MongoAutoSync\Jobs\SyncTargetJob;

use function Pest\Livewire\livewire;

const SYNCED = ['articles', 'categories', 'comments'];

function categories(int $count): array
{
    return array_map(fn (int $i) => Category::query()->create(['name' => "C{$i}", 'slug' => "c{$i}", 'featured_at' => null]), range(1, $count));
}

/**
 * The relationship payload a developer writes by hand for storeWithSync() / updateWithSync().
 *
 * @param  list<Category>  $categories
 */
function handPayload(array $categories): string
{
    return json_encode(array_map(fn (Category $c) => ['ref_id' => (string) $c->getKey(), 'name' => $c->name, 'slug' => $c->slug, 'featured_at' => null], $categories));
}

/**
 * The plain fields the Filament form sends: an empty field is dehydrated as null.
 */
function handFields(string $title): array
{
    return ['title' => $title, 'body' => null, 'status' => 'draft', 'views' => null, 'published_at' => null];
}

function ids(array $categories): array
{
    return array_map(fn (Category $c) => (string) $c->getKey(), $categories);
}

/**
 * Stored state of the synchronised collections without generated ids and timestamps.
 */
function syncedState(): array
{
    $articles = array_map(fn (Article $a) => [$a->title, $a->status, array_column(rawDocument('articles', $a->getKey())['categories'] ?? [], 'name')], Article::query()->orderBy('title')->get()->all());
    $categories = array_map(fn (Category $c) => [$c->name, array_column(rawDocument('categories', $c->getKey())['articles'] ?? [], 'title')], Category::query()->orderBy('name')->get()->all());

    return [$articles, $categories];
}

/**
 * Runs the scenario through the direct Auto Sync API and through Filament on the same initial data.
 *
 * @return array{direct: array, filament: array}
 */
function compare(bool $background, int $references, string $operation): array
{
    $results = [];

    foreach (['direct', 'filament'] as $path) {
        test()->setUp(); // fresh database and application for each path
        editor();
        // identical initial data, written synchronously; only the measured operation runs in the mode under test
        config()->set('laravel-mongo-auto-sync.use_background_sync', false);
        $cats = categories($references);
        $article = (new Article)->storeWithSync(new Request, handFields('Same') + ['categories' => handPayload($cats), 'primary_category' => null], ['request_type' => 'partial']);
        $id = (string) $article->getKey();
        config()->set('laravel-mongo-auto-sync.use_background_sync', $background);
        Queue::fake([SyncTargetJob::class]);

        [, $counter] = CommandCounter::during(function () use ($path, $operation, $cats, $id) {
            match ([$path, $operation]) {
                ['direct', 'create'] => (new Article)->storeWithSync(new Request, handFields('New') + ['categories' => handPayload($cats), 'primary_category' => null], ['request_type' => 'partial']),
                ['filament', 'create'] => livewire(CreateArticle::class)->fillForm(['title' => 'New', 'status' => 'draft', 'categories' => ids($cats)])->call('create')->assertHasNoFormErrors(),
                ['direct', 'rename'] => Article::query()->find($id)->updateWithSync(new Request, handFields('Renamed') + ['categories' => handPayload($cats), 'primary_category' => null], ['request_type' => 'partial']),
                ['filament', 'rename'] => livewire(EditArticle::class, ['record' => $id])->fillForm(['title' => 'Renamed'])->call('save')->assertHasNoFormErrors(),
                ['direct', 'unchanged'] => Article::query()->find($id)->updateWithSync(new Request, handFields('Same') + ['categories' => handPayload($cats), 'primary_category' => null], ['request_type' => 'partial']),
                ['filament', 'unchanged'] => livewire(EditArticle::class, ['record' => $id])->call('save')->assertHasNoFormErrors(),
                ['direct', 'delete'] => Article::query()->find($id)->destroyWithSync(),
                ['filament', 'delete'] => livewire(EditArticle::class, ['record' => $id])->callAction('delete'),
            };
        });

        // background mode: the dispatch above, then the worker draining the queue, measured apart
        $jobs = Queue::pushed(SyncTargetJob::class);
        [, $worker] = CommandCounter::during(fn () => $jobs->each(fn (SyncTargetJob $job) => $job->handle()));

        $results[$path] = [
            'writes' => $counter->writes(SYNCED),
            'reads' => $counter->reads(SYNCED),
            'jobs' => $jobs->count(),
            'worker_writes' => $worker->writes(SYNCED),
            'state' => syncedState(), // after the queue is empty
        ];
    }

    return $results;
}

dataset('scenarios', function () {
    foreach (['sync' => false, 'background' => true] as $mode => $background) {
        foreach ([1, 20] as $references) {
            foreach (['create', 'rename', 'unchanged', 'delete'] as $operation) {
                yield "{$mode}, {$references} reference(s), {$operation}" => [$background, $references, $operation];
            }
        }
    }
});

it('writes and dispatches exactly what the direct Auto Sync call does', function (bool $background, int $references, string $operation) {
    $results = compare($background, $references, $operation);

    expect($results['filament']['writes'])->toBe($results['direct']['writes'])
        ->and($results['filament']['jobs'])->toBe($results['direct']['jobs'])
        ->and($results['filament']['worker_writes'])->toBe($results['direct']['worker_writes'])
        ->and($results['filament']['state'])->toBe($results['direct']['state'])
        ->and($results['direct']['writes']['batches'])->toBeGreaterThan(0);

    if ($background && $operation !== 'unchanged') {
        expect($results['direct']['jobs'])->toBeGreaterThan(0)
            ->and($results['direct']['worker_writes']['batches'])->toBeGreaterThan(0);
    }

    if (! $background) {
        expect($results['direct']['jobs'])->toBe(0);
    }
})->with('scenarios');

it('counts a known sequence of operations exactly', function () {
    [, $counter] = CommandCounter::during(function () {
        Category::query()->insert([['name' => 'a'], ['name' => 'b']]);
        Category::query()->where('name', 'a')->update(['slug' => 'x']);
        Category::query()->get();
        Category::query()->where('name', 'b')->delete();
    });

    expect($counter->writes(['categories']))->toBe(['batches' => 3, 'documents' => 4])
        ->and($counter->reads(['categories']))->toBe(1)
        ->and($counter->writes(['articles']))->toBe(['batches' => 0, 'documents' => 0]);
});
