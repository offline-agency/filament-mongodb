<?php

namespace OfflineAgency\FilamentMongoDB\Exceptions;

use LogicException;

/**
 * A synchronised write was requested in a configuration that cannot honour it. Every instance is thrown before
 * anything is written to MongoDB.
 */
final class AutoSyncConfigurationException extends LogicException
{
    public static function notInstalled(string $resource): self
    {
        return new self("[{$resource}] implements SyncsWithMongoAutoSync, but offline-agency/laravel-mongo-auto-sync is not installed. Install it with: composer require offline-agency/laravel-mongo-auto-sync:dev-develop (the package has no stable release with this API yet), or remove the SyncsWithMongoAutoSync contract to use the native Filament path.");
    }

    public static function notEnabledForPanel(string $resource, ?string $panel): self
    {
        $panel ??= '(none)';

        return new self("[{$resource}] implements SyncsWithMongoAutoSync, but Auto Sync is not enabled for the panel [{$panel}]. Register FilamentMongoDBPlugin::make()->autoSync() on that panel.");
    }

    public static function modelNotSynchronisable(string $resource, string $model): self
    {
        return new self("[{$resource}] implements SyncsWithMongoAutoSync, but its model [{$model}] does not extend OfflineAgency\\MongoAutoSync\\Http\\Models\\MDModel, so it has no storeWithSync() / updateWithSync() / destroyWithSync().");
    }

    public static function unsupportedEntryPoint(string $resource, string $entryPoint): self
    {
        return new self("[{$entryPoint}] would write a record of the synchronised resource [{$resource}] without Auto Sync. Use the create and edit pages with CreatesWithMongoAutoSync / EditsWithMongoAutoSync, and SyncedDeleteAction / SyncedDeleteBulkAction for deletions.");
    }

    public static function pageWithoutSync(string $resource, string $page, string $trait): self
    {
        return new self("[{$page}] of the synchronised resource [{$resource}] must use the [{$trait}] trait.");
    }

    public static function relationshipManagedByForm(string $model, string $relation): self
    {
        return new self("The form field [{$relation}] of [{$model}] uses ->relationship(): Filament would save the Auto Sync relationship [{$relation}] a second time, outside Auto Sync. Use a plain field that holds the related ids.");
    }

    public static function undeclaredField(string $model, string $field): self
    {
        return new self("The form field [{$field}] is neither in [{$model}::\$items] nor in [{$model}::\$mongoRelation]: Auto Sync would silently drop it. Declare it, or mark the field ->dehydrated(false).");
    }

    public static function unsupportedRelationshipValue(string $model, string $relation, string $reason): self
    {
        return new self("The value of the relationship [{$relation}] of [{$model}] cannot be sent to Auto Sync: {$reason}");
    }

    public static function targetQueryMismatch(string $resource, string $model, string $connection, string $collection): self
    {
        return new self("[{$resource}::getEloquentQuery()] must query [{$model}] on the Auto Sync target connection [{$connection}] and collection [{$collection}]. Apply the Resource's visibility filters to that query.");
    }

    public static function resourceQueryMismatch(string $resource, string $model, string $collection): self
    {
        return new self("[{$resource}::getEloquentQuery()] must query the collection [{$collection}] of [{$model}] to delete its records through Auto Sync.");
    }

    public static function parentRecord(string $resource): self
    {
        return new self("[{$resource}] is a nested resource: creating a record through its parent relationship is not supported by the Auto Sync bridge.");
    }

    public static function unsupportedTenantOwnership(string $resource, string $relationship): self
    {
        return new self("[{$resource}] is scoped to a tenant through [{$relationship}], which is not a BelongsTo relationship: the Auto Sync bridge can only keep a tenant ownership stored on the record itself.");
    }

    public static function bulkDeleteWithoutRecords(string $resource): self
    {
        return new self("The bulk delete of the synchronised resource [{$resource}] must fetch the selected records (->fetchSelectedRecords()): a query delete would skip destroyWithSync().");
    }

    public static function unknownPendingDeletion(string $model): self
    {
        return new self("The pending deletion names [{$model}], which is not an Auto Sync model of this application: finish or remove that journal entry by hand.");
    }

    public static function notMongoConnection(string $connection): self
    {
        return new self("The connection [{$connection}] is not a MongoDB connection: synchronised deletions are journaled in the record's own MongoDB database.");
    }

    public static function ambiguousStoredKey(string $model, string $key): self
    {
        return new self("A synchronised write on [{$model}] with key [{$key}] is ambiguous. A literal BSON string containing 24 hexadecimal characters and its ObjectId share the same Auto Sync reference. Migrate the literal string to a distinct key before writing.");
    }
}
