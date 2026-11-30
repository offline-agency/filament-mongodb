<?php

namespace Tests;

use App\AdminPanelProvider;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    /** Like a real application: every installed package registers itself through package discovery. */
    protected $enablesPackageDiscoveries = true;

    protected function getPackageProviders($app): array
    {
        return [AdminPanelProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('c', 32)));
        $app['config']->set('database.default', 'mongodb');
        $app['config']->set('database.connections.mongodb', ['driver' => 'mongodb', 'dsn' => env('MONGODB_URI', 'mongodb://127.0.0.1:27017'), 'database' => 'filament_mongodb_standard_consumer']);
        $app['config']->set('auth.providers.users.model', User::class);
        $app['config']->set('session.driver', 'array');
    }

    protected function setUp(): void
    {
        parent::setUp();
        DB::connection('mongodb')->getDatabase()->drop();
    }
}
