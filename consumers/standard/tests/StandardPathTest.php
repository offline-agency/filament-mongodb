<?php

use App\AdminPanelProvider;
use App\Filament\Resources\Flagged\Pages\CreateFlaggedNote;
use App\Filament\Resources\Notes\Pages\CreateNote;
use App\Filament\Resources\Notes\Pages\EditNote;
use App\Filament\Resources\Notes\Pages\ListNotes;
use App\Models\Note;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\ObjectId;
use OfflineAgency\FilamentMongoDB\Exceptions\AutoSyncConfigurationException;
use OfflineAgency\FilamentMongoDB\FilamentMongoDBServiceProvider;

use function Pest\Livewire\livewire;

function stored(string $id): ?array
{
    return DB::connection('mongodb')->getDatabase()->selectCollection('notes')
        ->findOne(['_id' => new ObjectId($id)], ['typeMap' => ['root' => 'array', 'document' => 'array']]);
}

beforeEach(function () {
    $this->actingAs(User::query()->create(['name' => 'Ada', 'email' => 'ada@example.test', 'password' => 'secret']));
    Filament::setCurrentPanel('admin');
});

it('resolves a graph without Auto Sync and never loads it', function () {
    $installed = json_decode(file_get_contents(__DIR__.'/../vendor/composer/installed.json'), true)['packages'];

    expect(array_column($installed, 'name'))->not->toContain('offline-agency/laravel-mongo-auto-sync')
        ->and(class_exists('OfflineAgency\MongoAutoSync\Http\Models\MDModel'))->toBeFalse()
        ->and(app()->getProviders(FilamentMongoDBServiceProvider::class))->not->toBeEmpty();
});

it('boots the panel over HTTP', function () {
    $this->get('/admin/notes')->assertOk();
});

it('creates, edits, searches and deletes a note on MongoDB', function () {
    livewire(CreateNote::class)->fillForm(['title' => 'First', 'body' => 'hello'])->call('create')->assertHasNoFormErrors();
    livewire(CreateNote::class)->fillForm(['title' => 'Second'])->call('create')->assertHasNoFormErrors();
    $first = Note::query()->where('title', 'First')->sole();
    expect(stored($first->getKey()))->toMatchArray(['title' => 'First', 'body' => 'hello']);

    $this->get("/admin/notes/{$first->getKey()}/edit")->assertOk()->assertSee('First');
    livewire(EditNote::class, ['record' => (string) $first->getKey()])->fillForm(['title' => 'First edited'])->call('save')->assertHasNoFormErrors();
    expect(stored($first->getKey())['title'])->toBe('First edited');

    livewire(ListNotes::class)->searchTable('EDITED')->assertCanSeeTableRecords([$first])->assertCountTableRecords(1)
        ->callAction(TestAction::make('delete')->table($first));
    expect(stored($first->getKey()))->toBeNull()->and(Note::query()->count())->toBe(1);
});

it('refuses a Resource that asks for Auto Sync with the install instruction, before writing', function () {
    expect(fn () => livewire(CreateFlaggedNote::class)->fillForm(['title' => 'x'])->call('create'))
        ->toThrow(AutoSyncConfigurationException::class, 'composer require offline-agency/laravel-mongo-auto-sync:dev-develop');

    expect(Note::query()->count())->toBe(0);
});

it('refuses a panel that enables sync mode without Auto Sync installed', function () {
    AdminPanelProvider::$requestAutoSync = true;

    try {
        $this->refreshApplication();
        Filament::getPanel('admin');
        $this->fail('The panel booted');
    } catch (AutoSyncConfigurationException $exception) {
        expect($exception->getMessage())->toContain('composer require offline-agency/laravel-mongo-auto-sync:dev-develop');
    } finally {
        AdminPanelProvider::$requestAutoSync = false;
    }
});
