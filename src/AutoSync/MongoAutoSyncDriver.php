<?php

namespace OfflineAgency\FilamentMongoDB\AutoSync;

use Filament\Facades\Filament;
use Filament\Resources\Pages\Page as ResourcePage;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\Request;
use OfflineAgency\FilamentMongoDB\Contracts\SyncsWithMongoAutoSync;
use OfflineAgency\FilamentMongoDB\Exceptions\AutoSyncConfigurationException;
use OfflineAgency\FilamentMongoDB\FilamentMongoDBPlugin;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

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
     * Resource page of that model, otherwise the Resource registered for the model in the current panel (tables
     * of relation managers and widgets).
     *
     * @param  class-string<Model>|Model  $model
     * @return class-string<resource>|null
     */
    public static function resourceFor(mixed $livewire, string|Model $model): ?string
    {
        $model = $model instanceof Model ? $model::class : $model;

        $resource = $livewire instanceof ResourcePage && $livewire::getResource()::getModel() === $model
            ? $livewire::getResource()
            : Filament::getCurrentPanel()?->getModelResource($model);

        return is_string($resource) && is_a($resource, Resource::class, true) ? $resource : null;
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

        $record = self::writable($record);

        // partial: a field or relationship absent from the state (hidden, not dehydrated, other section) is kept
        return $record->updateWithSync(new Request, RelationshipPayload::build($record, $data, creating: false), ['request_type' => 'partial']);
    }

    public function delete(MDModel $record): bool
    {
        self::writable($record)->destroyWithSync();

        return true;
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
        $fresh = $record->newQueryWithoutScopes()->findOrFail($record->getKey());

        return $fresh;
    }

    private function guardForm(MDModel $record, ?Schema $form): void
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
