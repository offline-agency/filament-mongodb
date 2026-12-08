<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\AutoSync;

use Illuminate\Support\Facades\DB;
use OfflineAgency\FilamentMongoDB\Tests\TestCase;
use OfflineAgency\MongoAutoSync\Context\SyncContextResolver;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * A database per tenant on the same connection name, as an Auto Sync context_resolver switches it.
 */
final class DatabasePerTenantResolver implements SyncContextResolver
{
    public static ?string $current = null;

    public static function database(string $tenant): string
    {
        return TestCase::databaseName().'_'.$tenant;
    }

    public function current(MDModel $source): ?string
    {
        return self::$current;
    }

    public function run(string $tenant, callable $callback): mixed
    {
        [$previous, $database] = [self::$current, config('database.connections.mongodb.database')];
        self::switchTo($tenant, self::database($tenant));

        try {
            return $callback();
        } finally {
            self::switchTo($previous, $database);
        }
    }

    private static function switchTo(?string $tenant, mixed $database): void
    {
        self::$current = $tenant;
        config()->set('database.connections.mongodb.database', $database);
        DB::purge('mongodb');
    }
}
