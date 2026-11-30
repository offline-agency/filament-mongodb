<?php

namespace OfflineAgency\FilamentMongoDB\AutoSync;

use DateTimeInterface;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;
use OfflineAgency\FilamentMongoDB\Exceptions\AutoSyncConfigurationException;
use OfflineAgency\MongoAutoSync\Helpers\SyncHelper;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;

/**
 * Turns the validated Filament form state into the additional data of storeWithSync() / updateWithSync().
 *
 * Plain fields are passed as they are. A relationship of $mongoRelation is sent in the format Auto Sync reads: a
 * JSON string of documents. A select holds ids, so for an EmbedsOne / EmbedsMany relationship with a target the
 * documents are the mini models built from the stored targets. A relationship key that is not in the state is
 * not sent: the request is partial, and Auto Sync keeps the stored relationship (and still refreshes the copies
 * on its targets). An empty value ([] / null / '') is an explicit clear.
 *
 * @internal
 */
final class RelationshipPayload
{
    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     *
     * @throws ValidationException when a selected target does not exist (or is outside the current tenant scope)
     */
    public static function build(MDModel $model, array $data, bool $creating, string $statePath = 'data'): array
    {
        /** @var array<string, array<string, mixed>> $relations */
        $relations = $model->getMongoRelation();
        $items = $model->getItems();

        foreach ($data as $key => $value) {
            if (array_key_exists($key, $relations)) {
                $data[$key] = self::encode($model, $key, $relations[$key], $value, $statePath);
            } elseif (! array_key_exists($key, $items)) {
                throw AutoSyncConfigurationException::undeclaredField($model::class, $key);
            }
        }

        if ($creating) {
            // a full creation needs every relationship that has targets: absent means "none"
            foreach ($relations as $key => $relation) {
                if (! array_key_exists($key, $data) && self::hasTarget($relation)) {
                    $data[$key] = null;
                }
            }
        }

        return $data;
    }

    /**
     * The form state of a stored record: an EmbedsOne / EmbedsMany relationship with a target is shown by the ids
     * of its embedded copies (the value a select holds), the reverse of build().
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function fill(MDModel $model, array $data): array
    {
        /** @var array<string, array<string, mixed>> $relations */
        $relations = $model->getMongoRelation();

        foreach ($relations as $key => $relation) {
            if (! array_key_exists($key, $data) || ! in_array($relation['type'] ?? null, ['EmbedsMany', 'EmbedsOne'], true) || ! self::hasTarget($relation)) {
                continue;
            }

            $ids = SyncHelper::refIds($data[$key]);
            $data[$key] = $relation['type'] === 'EmbedsMany' ? $ids : ($ids[0] ?? null);
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $relation
     */
    private static function encode(MDModel $model, string $key, array $relation, mixed $value, string $statePath): ?string
    {
        $type = $relation['type'] ?? null;
        $isMany = in_array($type, ['EmbedsMany', 'HasMany'], true);

        if ($value === null || $value === '' || $value === []) {
            return $isMany ? '[]' : null;
        }

        // an already encoded payload (built by the Resource, e.g. in mutateFormDataBeforeSave()) is kept as it is
        if (is_string($value) && is_array(json_decode($value, true))) {
            return $value;
        }

        $values = is_array($value) ? array_values($value) : [$value];

        if (! $isMany && count($values) > 1) {
            throw AutoSyncConfigurationException::unsupportedRelationshipValue($model::class, $key, 'an EmbedsOne / HasOne relationship takes a single value.');
        }

        // Auto Sync reads every relationship payload as a JSON list of documents, EmbedsOne included
        if (self::isListOfDocuments($values)) {
            return (string) json_encode($values);
        }

        if (! in_array($type, ['EmbedsMany', 'EmbedsOne'], true) || ! self::hasTarget($relation)) {
            throw AutoSyncConfigurationException::unsupportedRelationshipValue($model::class, $key, 'ids can only be resolved for an EmbedsOne / EmbedsMany relationship with a modelTarget; send documents (or a JSON string) instead.');
        }

        return (string) json_encode(self::miniDocuments($relation, $values, "{$statePath}.{$key}"));
    }

    /**
     * @param  array<string, mixed>  $relation
     * @param  list<mixed>  $ids
     * @return list<array<string, mixed>>
     */
    private static function miniDocuments(array $relation, array $ids, string $errorKey): array
    {
        $ids = array_values(array_unique(array_map(static fn (mixed $id): string => is_scalar($id) || $id instanceof ObjectId ? (string) $id : '', $ids)));

        /** @var class-string<MDModel> $targetClass */
        $targetClass = $relation['modelTarget'];
        /** @var class-string<MDModel> $miniClass */
        $miniClass = $relation['model'];

        // one read for all the targets, through the query that the target's Resource grants in this panel (its
        // tenant scope and its own getEloquentQuery() restrictions); without one, the model's global scopes
        $targets = self::targetQuery($targetClass)->whereKey($ids)->get()->keyBy(static fn (Model $target): string => self::key($target));

        if (count($targets) !== count($ids)) {
            throw ValidationException::withMessages([$errorKey => __('validation.exists', ['attribute' => $errorKey])]);
        }

        $fields = array_keys((new $miniClass)->getItems());

        // keep the order chosen in the form
        return array_map(static function (string $id) use ($targets, $fields): array {
            /** @var Model $target */
            $target = $targets[$id];
            $document = [];
            foreach ($fields as $field) {
                $document[$field] = $field === 'ref_id' ? $id : self::plain($target->getAttribute($field));
            }

            return $document;
        }, $ids);
    }

    /**
     * @param  class-string<MDModel>  $targetClass
     * @return Builder<covariant Model>
     */
    private static function targetQuery(string $targetClass): Builder
    {
        $resource = Filament::getCurrentPanel()?->getModelResource($targetClass);

        return is_string($resource) && is_a($resource, Resource::class, true) ? $resource::getEloquentQuery() : $targetClass::query();
    }

    private static function key(Model $model): string
    {
        $key = $model->getKey();

        return is_scalar($key) || $key instanceof ObjectId ? (string) $key : '';
    }

    /**
     * A JSON-encodable copy of a stored value, readable by Auto Sync (dates become ISO 8601 strings).
     */
    private static function plain(mixed $value): mixed
    {
        return match (true) {
            $value instanceof UTCDateTime => $value->toDateTime()->format(DateTimeInterface::ATOM),
            $value instanceof DateTimeInterface => $value->format(DateTimeInterface::ATOM),
            $value instanceof ObjectId => (string) $value,
            is_array($value) => array_map(self::plain(...), $value),
            default => $value,
        };
    }

    /**
     * @param  list<mixed>  $values
     */
    private static function isListOfDocuments(array $values): bool
    {
        foreach ($values as $value) {
            if (! is_array($value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $relation
     */
    private static function hasTarget(array $relation): bool
    {
        return SyncHelper::hasTarget($relation) && isset($relation['modelTarget']);
    }
}
