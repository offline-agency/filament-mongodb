<?php

/*
 * Benchmark: the same operation through the direct Auto Sync call and through the Filament page, on identical
 * data (the database is dropped and seeded identically before every run). The MongoDB driver's command
 * monitoring counts what reaches the server during the operation only (seeding, login and the user lookup run
 * before the counter starts; only the blog's synchronised collections are counted, so telemetry is excluded).
 *
 * Gate: the Filament path must send exactly the writes and dispatch exactly the jobs of the direct call.
 * Timings are recorded in storage/benchmark/filament-bridge.json, without thresholds.
 * The bridge's own deletion journal (PendingDeletion::COLLECTION) is counted apart, as journal_writes: it is not an
 * Auto Sync write, so it stays out of the gate, and its cost is asserted on its own (one upsert, one delete).
 */

use App\Filament\Resources\Articles\Pages\CreateArticle;
use App\Filament\Resources\Articles\Pages\EditArticle;
use App\Models\Article;
use App\Models\Category;
use App\Models\MiniCategory;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use OfflineAgency\FilamentMongoDB\AutoSync\PendingDeletion;
use OfflineAgency\MongoAutoSync\Jobs\SyncTargetJob;
use Tests\Support\CommandCounter;

use function Pest\Livewire\livewire;

const BENCH_COLLECTIONS = ['articles', 'categories', 'comments'];
const BENCH_RUNS = 3;

function benchCategories(int $count): array
{
    return array_map(fn (int $i) => (new Category)->storeWithSync(new Request, [
        'name' => "Category {$i}", 'slug' => "category-{$i}", 'description' => "About {$i}", 'media_path' => 'dog.jpeg', 'articles' => '[]',
    ]), range(1, $count));
}

function benchFields(string $title): array
{
    return ['title' => $title, 'excerpt' => 'Excerpt', 'content' => 'Content', 'author' => 'Jane Doe', 'media_path' => 'dog.jpeg', 'publication_date' => '2026-03-14 10:00:00'];
}

/** The blog's own relationship payload (MiniCategory::payloadFor), as a developer calling Auto Sync writes it. */
function benchPayload(array $categories): string
{
    return json_encode(array_map(fn (Category $c) => MiniCategory::payloadFor($c), $categories));
}

/**
 * @return array{writes: array{batches: int, documents: int}, reads: int, journal_writes: array{batches: int, documents: int}, jobs: int, worker_writes: array{batches: int, documents: int}, ms: float, worker_ms: float}
 */
function benchRun(string $path, string $operation, int $references, bool $background): array
{
    test()->setUp(); // drop and reseed: every run starts from the same data
    test()->actingAs(test()->seedUser());
    Filament::setCurrentPanel('filament');
    config()->set('laravel-mongo-auto-sync.use_background_sync', false);
    $categories = benchCategories($references);
    $seeded = (new Article)->storeWithSync(new Request, benchFields('Same') + ['autoincrement_id' => 1, 'slug' => 'same-1', 'categories' => benchPayload($categories), 'comments' => '[]'], ['request_type' => 'partial']);
    $id = (string) $seeded->getKey();
    $ids = array_map(fn (Category $c) => (string) $c->getKey(), $categories);
    config()->set('laravel-mongo-auto-sync.use_background_sync', $background);
    Queue::fake([SyncTargetJob::class]);

    $operationCall = match ([$path, $operation]) {
        ['direct', 'create'] => fn () => (new Article)->storeWithSync(new Request, benchFields('New') + ['autoincrement_id' => 2, 'slug' => 'new-2', 'categories' => benchPayload($categories)], ['request_type' => 'partial']),
        ['filament', 'create'] => fn () => livewire(CreateArticle::class)->fillForm(benchFields('New') + ['categories' => $ids])->call('create')->assertHasNoFormErrors(),
        ['direct', 'rename'] => fn () => Article::findOrFail($id)->updateWithSync(new Request, benchFields('Renamed') + ['slug' => 'renamed-1', 'categories' => benchPayload($categories)], ['request_type' => 'partial']),
        ['filament', 'rename'] => fn () => livewire(EditArticle::class, ['record' => $id])->fillForm(['title' => 'Renamed'])->call('save')->assertHasNoFormErrors(),
        ['direct', 'no-op'] => fn () => Article::findOrFail($id)->updateWithSync(new Request, benchFields('Same') + ['slug' => 'same-1', 'categories' => benchPayload($categories)], ['request_type' => 'partial']),
        ['filament', 'no-op'] => fn () => livewire(EditArticle::class, ['record' => $id])->call('save')->assertHasNoFormErrors(),
        ['direct', 'delete'] => fn () => Article::findOrFail($id)->destroyWithSync(),
        ['filament', 'delete'] => fn () => livewire(EditArticle::class, ['record' => $id])->callAction('delete'),
    };

    $start = hrtime(true);
    [, $counter] = CommandCounter::during($operationCall);
    $ms = (hrtime(true) - $start) / 1e6;

    // background mode: the worker's share, measured apart from the dispatch
    $jobs = Queue::pushed(SyncTargetJob::class);
    $start = hrtime(true);
    [, $worker] = CommandCounter::during(fn () => $jobs->each(fn (SyncTargetJob $job) => $job->handle()));
    $workerMs = (hrtime(true) - $start) / 1e6;

    return [
        'writes' => $counter->writes(BENCH_COLLECTIONS),
        'reads' => $counter->reads(BENCH_COLLECTIONS),
        'journal_writes' => $counter->writes([PendingDeletion::COLLECTION]),
        'jobs' => $jobs->count(),
        'worker_writes' => $worker->writes(BENCH_COLLECTIONS),
        'ms' => round($ms, 2),
        'worker_ms' => round($workerMs, 2),
    ];
}

function median(array $values): float
{
    sort($values);

    return $values[intdiv(count($values), 2)];
}

dataset('benchmark', function () {
    foreach (['sync' => false, 'background' => true] as $mode => $background) {
        foreach ([1, 25] as $references) {
            foreach (['create', 'rename', 'no-op', 'delete'] as $operation) {
                yield "{$mode} · {$references} ref · {$operation}" => [$mode, $background, $references, $operation];
            }
        }
    }
});

it('costs exactly what the direct Auto Sync call costs', function (string $mode, bool $background, int $references, string $operation) {
    expect(config('telescope.enabled', false))->toBeFalse('the benchmark runs with Telescope recording disabled');

    $runs = ['direct' => [], 'filament' => []];
    for ($i = 0; $i < BENCH_RUNS; $i++) {
        foreach (['direct', 'filament'] as $path) {
            $runs[$path][] = benchRun($path, $operation, $references, $background);
        }
    }

    $row = ['mode' => $mode, 'references' => $references, 'operation' => $operation];
    foreach ($runs as $path => $results) {
        // counters are deterministic: every run must report the same numbers
        $counts = array_map(fn (array $r) => array_diff_key($r, ['ms' => 0, 'worker_ms' => 0]), $results);
        expect(array_unique(array_map('serialize', $counts)))->toHaveCount(1);
        $row[$path] = $counts[0] + ['median_ms' => median(array_column($results, 'ms')), 'median_worker_ms' => median(array_column($results, 'worker_ms'))];
    }

    expect($row['filament']['writes'])->toBe($row['direct']['writes'], 'duplicated or missing sync writes')
        ->and($row['filament']['jobs'])->toBe($row['direct']['jobs'], 'duplicated or missing sync jobs')
        ->and($row['filament']['worker_writes'])->toBe($row['direct']['worker_writes'], 'different worker writes')
        ->and($row['direct']['journal_writes'])->toBe(['batches' => 0, 'documents' => 0])
        // the journal of a synchronised deletion: one upsert before delete(), one delete once the cleanup is done
        ->and($row['filament']['journal_writes'])->toBe($operation === 'delete' ? ['batches' => 2, 'documents' => 2] : ['batches' => 0, 'documents' => 0]);

    $file = storage_path('benchmark/filament-bridge.json');
    @mkdir(dirname($file), recursive: true);
    $report = is_file($file) ? json_decode(file_get_contents($file), true) : [];
    $report[implode(' · ', [$mode, $references, $operation])] = $row;
    file_put_contents($file, json_encode($report, JSON_PRETTY_PRINT));
})->with('benchmark');

it('counts a known sequence of commands exactly', function () {
    [, $counter] = CommandCounter::during(function () {
        DB::connection('mongodb')->table('categories')->insert([['name' => 'a'], ['name' => 'b']]);
        DB::connection('mongodb')->table('categories')->where('name', 'a')->update(['slug' => 'x']);
        DB::connection('mongodb')->table('categories')->get();
        DB::connection('mongodb')->table('categories')->where('name', 'b')->delete();
        DB::connection('mongodb')->table('users')->get(); // outside the counted collections
    });

    expect($counter->writes(BENCH_COLLECTIONS))->toBe(['batches' => 3, 'documents' => 4])
        ->and($counter->reads(BENCH_COLLECTIONS))->toBe(1);
});
