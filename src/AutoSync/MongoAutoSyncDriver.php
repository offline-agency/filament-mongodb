<?php

namespace OfflineAgency\FilamentMongoDB\AutoSync;

use Filament\Facades\Filament;
use Filament\Resources\Pages\Page as ResourcePage;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\Request;
use MongoDB\BSON\ObjectId;
use OfflineAgency\FilamentMongoDB\Contracts\SyncsWithMongoAutoSync;
use OfflineAgency\FilamentMongoDB\Exceptions\AutoSyncConfigurationException;
use OfflineAgency\FilamentMongoDB\FilamentMongoDBPlugin;
use OfflineAgency\MongoAutoSync\Helpers\SyncHelper;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;
use Throwable;

/**
 * The write boundary of a synchronised Resource: Filament has validated, authorised and transformed the data;
 * this class only hands it to storeWithSync() / updateWithSync() / destroyWithSync(). Every check that can refuse
 * the operation runs before the first write.
 *
 * Auto Sync is an optional dependency: nothing here is loaded on the native path, and the upstream classes are
 * only referenced once a Resource that implements SyncsWithMongoAutoSync writes.
 */
final class MongoAutoSyncDriver
{
    /**
     * @internal the class whose presence means "Auto Sync is installed"; replaced by the test suite only.
     */
    public static string $upstreamModel = 'OfflineAgency\MongoAutoSync\Http\Models\MDModel';

    /**
     * @param  class-string<resource>  $resource
     */
    private function __construct(private readonly string $resource) {}

    public static function isInstalled(): bool
    {
        return class_exists(self::$upstreamModel);
    }

    /**
     * @param  class-string  $resource
     */
    public static function isSynchronised(string $resource): bool
    {
        return is_subclass_of($resource, SyncsWithMongoAutoSync::class);
    }

    /**
     * The driver of a synchronised Resource, or null for a Resource on the native path.
     *
     * @param  class-string  $resource  Filament types Page::getResource() as a plain class-string
     *
     * @throws AutoSyncConfigurationException when the Resource asks for Auto Sync and it cannot be honoured
     */
    public static function forResource(string $resource): ?self
    {
        if (! is_a($resource, Resource::class, true) || ! self::isSynchronised($resource)) {
            return null;
        }

        if (! self::isInstalled()) {
            throw AutoSyncConfigurationException::notInstalled($resource);
        }

        $panel = Filament::getCurrentPanel();
        if (! FilamentMongoDBPlugin::enabledFor($panel)) {
            throw AutoSyncConfigurationException::notEnabledForPanel($resource, $panel?->getId());
        }

        $model = $resource::getModel();
        if (! is_subclass_of($model, self::$upstreamModel)) {
            throw AutoSyncConfigurationException::modelNotSynchronisable($resource, $model);
        }

        return new self($resource);
    }

    /**
     * The Resource that owns a record shown by a Livewire component: the component's own Resource when it is a
     * Resource page of that model. Elsewhere (tables of relation managers, widgets) a synchronised Resource of the
     * model in the current panel wins over a native one registered before it, so that no write on that model
     * escapes Auto Sync; otherwise the panel's Resource for the model.
     *
     * @param  class-string<Model>|Model  $model
     * @return class-string<resource>|null
     */
    public static function resourceFor(mixed $livewire, string|Model $model): ?string
    {
        $model = $model instanceof Model ? $model::class : $model;

        $resource = $livewire instanceof ResourcePage && $livewire::getResource()::getModel() === $model
            ? $livewire::getResource()
            : self::panelResourceFor($model);

        return is_string($resource) && is_a($resource, Resource::class, true) ? $resource : null;
    }

    /**
     * @param  class-string<Model>  $model
     */
    private static function panelResourceFor(string $model): ?string
    {
        $panel = Filament::getCurrentPanel();

        foreach ($panel?->getResources() ?? [] as $resource) {
            if (self::isSynchronised($resource) && $resource::getModel() === $model) {
                return $resource;
            }
        }

        return $panel?->getModelResource($model);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, ?Schema $form = null, ?Model $parentRecord = null): MDModel
    {
        if ($parentRecord !== null) {
            throw AutoSyncConfigurationException::parentRecord($this->resource);
        }

        $model = $this->resource::getModel();
        /** @var MDModel $record */
        $record = new $model;

        $this->guardForm($record, $form);
        $this->guardTenantOwnership($record);

        // Filament's own creating() observer keeps the tenant ownership (BelongsTo) on the first save
        return $record->storeWithSync(new Request, RelationshipPayload::build($record, $data, creating: true), ['request_type' => 'partial']);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(MDModel $record, array $data, ?Schema $form = null): MDModel
    {
        $this->guardForm($record, $form);

        self::guardWritableKey($record);
        $record = self::writable($record);

        // partial: a field or relationship absent from the state (hidden, not dehydrated, other section) is kept
        return $record->updateWithSync(new Request, RelationshipPayload::build($record, $data, creating: false), ['request_type' => 'partial']);
    }

    /**
     * destroyWithSync() removes the target copies and the referenced children before delete(), and ignores a
     * deletion that a `deleting` listener vetoes. The record's own delete() therefore runs first, as
     * destroyWithSync() would run it (target sync enabled, same events and observer jobs):
     * - a veto, or a failure before the record is deleted, leaves the record, its copies and its children
     *   untouched and is reported to Filament (false, or the exception);
     * - once the record is deleted, destroyWithSync() removes the copies and the children, also when a `deleted`
     *   listener then fails (the exception is rethrown after the cleanup), and without deleting the record a
     *   second time (a soft-deleted instance stays marked as existing).
     *
     * The record is journaled before it is deleted (PendingDeletion): a cleanup that fails, or a process that
     * stops, leaves a journal entry that `filament-mongodb:resume-deletions` finishes.
     */
    public function delete(MDModel $record): bool
    {
        self::guardWritableKey($record);

        // destroyWithSync() validates these before deleting anything: keep that guarantee with delete() first
        foreach ($record->getMongoRelation() as $relation) {
            SyncHelper::deletesReferencedChildren($relation);
        }

        // Keep the Resource's visibility constraints and the instance's actual connection. The Resource's
        // SELECT or embedded eager loads are presentation details and cannot supply a deletion snapshot.
        $visible = $this->resource::getEloquentQuery()->applyScopes();
        // only the WHERE constraints are merged below: a query of another collection would select another document
        if ($visible->getQuery()->from !== $record->getTable()) {
            throw AutoSyncConfigurationException::resourceQueryMismatch($this->resource, $record::class, $record->getTable());
        }
        $snapshot = self::storedQuery($record, PendingDeletion::key($record))
            ->where(static fn (Builder $query) => $query->mergeConstraintsFrom($visible))
            ->firstOrFail();
        if ($record->getParentRelation() !== null) {
            $record = $snapshot;
        } else {
            // Preserve model-specific listeners, relation configuration and target-sync settings.
            $record->setRawAttributes($snapshot->getAttributes(), sync: true)->unsetRelations();
        }

        $pending = PendingDeletion::open($record, $this->resource);

        try {
            $deleted = $record->delete() === true;
        } catch (Throwable $exception) {
            // Eloquent marks the instance deleted before firing its deleted listeners. One of those
            // listeners may already have recreated this key and then thrown.
            if ($record->exists && ! (method_exists($record, 'trashed') && $record->trashed()) && self::isStored($record)) {
                $pending->release();

                throw $exception;
            }

            try {
                // the `deleted` observer may have stopped before dispatching every background removal
                $pending->deleted();
                $pending->finish(dispatchJobs: true);
            } catch (Throwable) {
                // journaled with its error; the deletion failure is the one reported
            }

            throw $exception;
        }

        if (! $deleted) {
            $pending->release();

            return false;
        }

        $pending->deleted();
        $pending->finish(dispatchJobs: false);

        return true;
    }

    /**
     * Whether the record is still stored and not soft-deleted. The record is read by its key as stored, with its
     * BSON type: find() casts the key with the model's key type and would read the string "123" for the integer
     * 123. Global scopes are left out (a record outside them is still stored), soft deletes are checked here.
     *
     * @internal
     */
    public static function isStored(MDModel $record): bool
    {
        $stored = self::storedQuery($record, PendingDeletion::key($record))->first();

        return $stored instanceof MDModel && ! (method_exists($stored, 'trashed') && $stored->trashed());
    }

    /**
     * @return Builder<MDModel>
     */
    private static function storedQuery(MDModel $record, mixed $key): Builder
    {
        $field = in_array($record->getKeyName(), ['id', '_id'], true) ? '_id' : $record->getKeyName();

        // An expression with a BSON literal keeps a stored string's type, even if it looks like an ObjectId.
        return $record->newQueryWithoutScopes()->withoutEagerLoads()
            ->where(['$expr' => ['$eq' => ['$'.$field, ['$literal' => $key]]]]);
    }

    /** @internal Auto Sync's inverse ref_id can represent both forms of the same hexadecimal key. */
    public static function hasKeyTwin(MDModel $record): bool
    {
        $key = PendingDeletion::key($record);
        $twin = match (true) {
            $key instanceof ObjectId => (string) $key,
            is_string($key) && strlen($key) === 24 && ctype_xdigit($key) => new ObjectId($key),
            default => null,
        };

        return $twin !== null && self::storedQuery($record, $twin)->exists();
    }

    private static function guardWritableKey(MDModel $record): void
    {
        $key = PendingDeletion::key($record);
        if ((is_string($key) && strlen($key) === 24 && ctype_xdigit($key)) || self::hasKeyTwin($record)) {
            throw AutoSyncConfigurationException::ambiguousStoredKey($record::class, SyncHelper::toString($key));
        }
    }

    /**
     * A record Filament loaded with an Auto Sync embedded relationship eager loaded (a table column such as
     * categories.name) is marked by Auto Sync's EmbedsOneOrMany::match() as an embedded child of that relation:
     * its save() / delete() would $pull from every document of the collection instead of writing itself. Such an
     * instance is replaced by the stored document, already authorised and scoped by Filament.
     */
    private static function writable(MDModel $record): MDModel
    {
        if ($record->getParentRelation() === null) {
            return $record;
        }

        /** @var MDModel $fresh */
        $fresh = self::storedQuery($record, PendingDeletion::key($record))->firstOrFail();

        return $fresh;
    }

    /**
     * Refuses a form that would save an Auto Sync relationship through ->relationship(), outside Auto Sync.
     */
    public function guardForm(MDModel $record, ?Schema $form): void
    {
        if ($form === null) {
            return;
        }

        $relations = $record->getMongoRelation();

        foreach ($form->getFlatComponents(withActions: false, withHidden: true) as $component) {
            $relationship = self::relationshipName($component);

            if ($relationship !== null && array_key_exists($relationship, $relations)) {
                throw AutoSyncConfigurationException::relationshipManagedByForm($record::class, $relationship);
            }
        }
    }

    private static function relationshipName(object $component): ?string
    {
        if (! method_exists($component, 'getRelationshipName')) {
            return null;
        }

        $name = $component->getRelationshipName();

        return is_string($name) && $name !== '' ? $name : null;
    }

    private function guardTenantOwnership(MDModel $record): void
    {
        $panel = Filament::getCurrentPanel();

        if (! $panel?->hasTenancy() || Filament::getTenant() === null || ! $this->resource::isScopedToTenant()) {
            return;
        }

        $relationship = $this->resource::getTenantOwnershipRelationship($record);

        if (! $relationship instanceof BelongsTo) {
            throw AutoSyncConfigurationException::unsupportedTenantOwnership($this->resource, $this->resource::getTenantOwnershipRelationshipName());
        }
    }
}
