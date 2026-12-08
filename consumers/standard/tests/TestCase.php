<?php

namespace Tests;

use App\AdminPanelProvider;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use MongoDB\Database;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    /** Like a real application: every installed package registers itself through package discovery. */
    protected $enablesPackageDiscoveries = true;

    private ?Database $testDatabase = null;

    protected function getPackageProviders($app): array
    {
        return [AdminPanelProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('c', 32)));
        $app['config']->set('database.default', 'mongodb');
        $token = getenv('UNIQUE_TEST_TOKEN') ?: getenv('TEST_TOKEN');
        $app['config']->set('database.connections.mongodb', [
            'driver' => 'mongodb',
            'dsn' => env('MONGODB_URI', 'mongodb://127.0.0.1:27017'),
            'database' => 'filament_mongodb_standard_consumer'.($token === false ? '' : '_'.substr(hash('sha256', $token), 0, 16)),
        ]);
        $app['config']->set('auth.providers.users.model', User::class);
        $app['config']->set('session.driver', 'array');
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->testDatabase = DB::connection('mongodb')->getDatabase();
        $this->testDatabase->drop();
    }

    protected function tearDown(): void
    {
        try {
            $this->testDatabase?->drop();
        } finally {
            parent::tearDown();
        }
    }
}
