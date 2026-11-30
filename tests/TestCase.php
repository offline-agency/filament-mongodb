<?php

namespace OfflineAgency\FilamentMongoDB\Tests;

use BladeUI\Heroicons\BladeHeroiconsServiceProvider;
use BladeUI\Icons\BladeIconsServiceProvider;
use Filament\Actions\ActionsServiceProvider;
use Filament\Facades\Filament;
use Filament\FilamentServiceProvider;
use Filament\Forms\FormsServiceProvider;
use Filament\Infolists\InfolistsServiceProvider;
use Filament\Notifications\NotificationsServiceProvider;
use Filament\Schemas\SchemasServiceProvider;
use Filament\Support\SupportServiceProvider;
use Filament\Tables\TablesServiceProvider;
use Filament\Widgets\WidgetsServiceProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Kirschbaum\PowerJoins\PowerJoinsServiceProvider;
use Livewire\LivewireServiceProvider;
use MongoDB\Laravel\Connection;
use MongoDB\Laravel\MongoDBServiceProvider;
use OfflineAgency\FilamentMongoDB\FilamentMongoDBServiceProvider;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Policies\EditorPolicy;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Providers\TestPanelProvider;
use OfflineAgency\MongoAutoSync\MongoAutoSyncServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;
use RyanChandler\BladeCaptureDirective\BladeCaptureDirectiveServiceProvider;

/**
 * Real MongoDB (MONGODB_URI, default mongodb://127.0.0.1:27017). Every test starts on an empty database whose
 * name carries the Pest/Paratest token, so concurrent runs never share data.
 */
abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return array_values(array_filter([
            BladeIconsServiceProvider::class,
            BladeHeroiconsServiceProvider::class,
            BladeCaptureDirectiveServiceProvider::class,
            PowerJoinsServiceProvider::class,
            LivewireServiceProvider::class,
            MongoDBServiceProvider::class,
            SupportServiceProvider::class,
            ActionsServiceProvider::class,
            FormsServiceProvider::class,
            InfolistsServiceProvider::class,
            NotificationsServiceProvider::class,
            SchemasServiceProvider::class,
            TablesServiceProvider::class,
            WidgetsServiceProvider::class,
            FilamentServiceProvider::class,
            // optional: absent from the installation without Auto Sync
            class_exists(MongoAutoSyncServiceProvider::class) ? MongoAutoSyncServiceProvider::class : null,
            FilamentMongoDBServiceProvider::class,
            TestPanelProvider::class,
        ]));
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('database.default', 'mongodb');
        $app['config']->set('database.connections.mongodb', [
            'driver' => 'mongodb',
            'dsn' => env('MONGODB_URI', 'mongodb://127.0.0.1:27017'),
            'database' => self::databaseName(),
        ]);
        $app['config']->set('auth.providers.users.model', Models\User::class);
        $app['config']->set('session.driver', 'array');
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('laravel-mongo-auto-sync.use_background_sync', false);
    }

    public static function databaseName(): string
    {
        return 'filament_mongodb_testing'.(getenv('TEST_TOKEN') ?: '');
    }

    protected function setUp(): void
    {
        parent::setUp();

        /** @var Connection $connection */
        $connection = DB::connection('mongodb');
        $connection->getDatabase()->drop();

        foreach ([Models\Article::class, Models\Category::class, Models\Post::class, Models\Product::class, Models\Gadget::class, Models\Note::class, Models\Author::class] as $model) {
            Gate::policy($model, EditorPolicy::class);
        }

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }
}
