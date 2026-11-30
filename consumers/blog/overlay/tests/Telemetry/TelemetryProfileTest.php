<?php

/*
 * Telescope profiles of the blog consumer, selected by TELEMETRY_PROFILE:
 *   recording - Telescope installed and recording: request -> sync job -> outcome correlation, a sentinel kept out
 *               of the stored entries (Livewire payload included), a failed job, dashboard refused to a non-viewer;
 *   disabled  - Telescope installed, TELESCOPE_ENABLED=false: nothing recorded, no dashboard;
 *   absent    - Telescope not installed.
 * Boot, CRUD and the inverse copies are covered in every profile by tests/Feature/Filament and tests/Browser.
 */

use App\Filament\Resources\Articles\Pages\CreateArticle;
use App\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Laravel\Telescope\Telescope;
use MongoDB\BSON\ObjectId;

const SENTINEL = 'S3ntinel-7f1c-never-stored';

function profile(): string
{
    return (string) env('TELEMETRY_PROFILE', 'absent');
}

function telescopeInstalled(): bool
{
    return class_exists('Laravel\Telescope\Telescope');
}

/** @return list<array<string, mixed>> */
function entries(?string $type = null): array
{
    $query = DB::connection('telescope')->table('telescope_entries')->orderBy('sequence');
    if ($type !== null) {
        $query->where('type', $type);
    }

    return $query->get()->map(fn ($row) => ['uuid' => $row->uuid, 'batch_id' => $row->batch_id, 'type' => $row->type, 'content' => json_decode($row->content, true), 'raw' => $row->content])->all();
}

function article(string $id): ?array
{
    return DB::connection('mongodb')->getDatabase()->selectCollection('articles')->findOne(['_id' => new ObjectId($id)], ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]);
}

function category(string $id): ?array
{
    return DB::connection('mongodb')->getDatabase()->selectCollection('categories')->findOne(['_id' => new ObjectId($id)], ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]);
}

it('runs the declared profile', function () {
    match (profile()) {
        'recording' => expect(telescopeInstalled())->toBeTrue()->and(config('telescope.enabled'))->toBeTrue(),
        'disabled' => expect(telescopeInstalled())->toBeTrue()->and(config('telescope.enabled'))->toBeFalse(),
        'absent' => expect(telescopeInstalled())->toBeFalse()
            ->and(json_decode(File::get(base_path('composer.lock')), true)['packages-dev'])->not->toContain(fn ($p) => $p['name'] === 'laravel/telescope'),
    };
});

it('records nothing and serves no dashboard unless recording', function () {
    $this->actingAs($this->seedUser());

    $this->get('/telescope')->assertNotFound();
    $this->get('/filament/articles')->assertOk();

    // a write through Filament leaves no telemetry behind
    $category = $this->seedCategory('Travel');
    Pest\Livewire\livewire(CreateArticle::class)
        ->fillForm(['title' => 'Quiet', 'excerpt' => 'E', 'content' => 'C', 'author' => 'A', 'media_path' => 'dog.jpeg', 'publication_date' => '2026-03-14 10:00:00', 'categories' => [(string) $category->getKey()]])
        ->call('create')->assertHasNoFormErrors();
    expect(category((string) $category->getKey())['articles'][0]['title']['en'])->toBe('Quiet');

    if (telescopeInstalled()) {
        expect(collect(app('router')->getRoutes()->getRoutes())->filter(fn ($r) => str_starts_with($r->uri(), 'telescope')))->toBeEmpty()
            ->and(Telescope::$entriesQueue)->toBeEmpty()
            ->and(Telescope::isRecording())->toBeFalse();
    } else {
        expect(array_keys(app()->getLoadedProviders()))->not->toContain(fn ($p) => str_contains($p, 'Telescope'));
    }
})->skip(fn () => profile() === 'recording', 'recording profile');

describe('recording', function () {
    beforeEach(function () {
        if (profile() !== 'recording') {
            return; // Pest evaluates the skip below after the hooks
        }

        $file = database_path('telescope-testing.sqlite');
        File::put($file, '');
        config(['database.connections.telescope.database' => $file]);
        DB::purge('telescope');
        Artisan::call('migrate', ['--database' => 'telescope', '--path' => File::glob(database_path('migrations/*_create_telescope_entries_table.php'))[0], '--realpath' => true, '--force' => true]);

        config([
            'laravel-mongo-auto-sync.use_background_sync' => true,
            'laravel-mongo-auto-sync.queue_connection' => 'mongodb',
        ]);

        $this->user = User::query()->forceCreate(['name' => 'Ada', 'surname' => 'Lovelace', 'email' => 'ada@example.test', 'password' => bcrypt(SENTINEL)]);
        $this->travel = $this->seedCategory('Travel');
    });

    it('correlates the Livewire edit request with its sync job and the worker outcome, and keeps the sentinel out', function () {
        config(['laravel-mongo-auto-sync.use_background_sync' => false]);
        $article = $this->seedArticle($this->travel, 'Before');
        $id = (string) $article->getKey();
        config(['laravel-mongo-auto-sync.use_background_sync' => true]);

        visit('/filament/login')
            ->fill('[id="form.email"]', 'ada@example.test')
            ->fill('[id="form.password"]', SENTINEL)
            ->click('button[type="submit"]')
            ->waitForText('New article')
            ->navigate("/filament/articles/{$id}/edit")
            ->clear('[id="form.title"]')
            ->fill('[id="form.title"]', 'After')
            ->click('button[type="submit"][wire\:target="save"]')
            ->waitForText('Saved');

        // the request: a Livewire update that called save()
        $request = collect(entries('request'))->first(fn ($e) => str_contains($e['content']['uri'], '/livewire') && str_contains($e['raw'], '"save"'));
        expect($request)->not->toBeNull('the Livewire edit request was recorded');

        // the sync job dispatched by that request carries the same batch id, pending until a worker runs it
        $job = collect(entries('job'))->first(fn ($e) => $e['batch_id'] === $request['batch_id'] && str_contains($e['content']['name'], 'SyncTargetJob'));
        expect($job)->not->toBeNull('the SyncTargetJob is in the batch of the request')
            ->and($job['content']['status'])->toBe('pending')
            ->and(category((string) $this->travel->getKey())['articles'][0]['title']['en'])->toBe('Before');

        Artisan::call('queue:work', ['connection' => 'mongodb', '--once' => true, '--stop-when-empty' => true]);

        $after = collect(entries('job'))->firstWhere('uuid', $job['uuid']);
        expect($after['content']['status'])->toBe('processed')
            ->and(category((string) $this->travel->getKey())['articles'][0]['title']['en'])->toBe('After')
            ->and(article($id)['title']['en'])->toBe('After');

        // the sentinel (login password) is in no stored entry, though the login request itself was recorded
        $login = collect(entries('request'))->first(fn ($e) => str_contains($e['raw'], 'authenticate'));
        expect($login)->not->toBeNull('the Livewire login request was recorded')
            ->and($login['raw'])->toContain('********');
        foreach (entries() as $entry) {
            expect($entry['raw'])->not->toContain(SENTINEL);
        }
    });

    it('records a failed sync job with its exception', function () {
        $article = $this->seedArticle($this->travel, 'Queued');
        expect(DB::connection('mongodb')->table('jobs')->count())->toBeGreaterThan(0);

        // the target document is corrupted before the worker runs: the sync fails
        DB::connection('mongodb')->getDatabase()->selectCollection('categories')
            ->updateOne(['_id' => new ObjectId((string) $this->travel->getKey())], ['$set' => ['articles' => 'corrupted']]);

        Artisan::call('queue:work', ['connection' => 'mongodb', '--once' => true, '--stop-when-empty' => true, '--tries' => 1]);

        $failed = collect(entries('job'))->first(fn ($e) => str_contains($e['content']['name'], 'SyncTargetJob') && $e['content']['status'] === 'failed');
        expect($failed)->not->toBeNull('the failed SyncTargetJob is recorded')
            ->and($failed['content']['exception']['message'] ?? '')->not->toBe('')
            ->and($failed['content']['exception']['trace'] ?? [])->not->toBeEmpty()
            ->and(DB::connection('mongodb')->table('failed_jobs')->count())->toBe(1);
    });

    it('refuses the dashboard to a user who is not a viewer', function () {
        putenv('TELESCOPE_VIEWERS=test@test.com');
        $viewer = $this->seedUser();

        $this->actingAs($this->user)->get('/telescope')->assertForbidden();
        $this->actingAs($viewer)->get('/telescope')->assertOk();
        putenv('TELESCOPE_VIEWERS');
    });
})->skip(fn () => profile() !== 'recording', 'recording profile only');
