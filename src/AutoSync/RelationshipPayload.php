<?php

namespace OfflineAgency\FilamentMongoDB\AutoSync;

use DateTimeInterface;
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
 * JSON string of documents. For an EmbedsOne / EmbedsMany relationship with a target, every accepted
 * representation (ids, documents with a ref_id, or a JSON string of either) is reduced to ids and resolved through
 * the scoped target query; the documents are the mini models built from the stored targets. A relationship key that is not in the state is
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

        if (in_array($type, ['EmbedsMany', 'EmbedsOne'], true) && self::hasTarget($relation)) {
            return self::encodeTargets($model, $key, $relation, $value, "{$statePath}.{$key}");
        }

        // a relationship without a target: the documents are Auto Sync's to validate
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

        throw AutoSyncConfigurationException::unsupportedRelationshipValue($model::class, $key, 'ids can only be resolved for an EmbedsOne / EmbedsMany relationship with a modelTarget; send documents (or a JSON string) instead.');
    }

    /**
     * An EmbedsOne / EmbedsMany relationship with a target: whatever the representation (ids, documents, a JSON
     * string of either), the targets are resolved through the scoped target query and the copies are rebuilt
     * from the stored targets, never from the submitted values.
     *
     * @param  array<string, mixed>  $relation
     *
     * @throws ValidationException when a reference is malformed, missing or outside the scoped target query
     */
    private static function encodeTargets(MDModel $model, string $key, array $relation, mixed $value, string $errorKey): string
    {
        if (is_string($value)) {
            // JSON: a list, a document (object) or one id; anything else is an id as typed
            $decoded = json_decode($value, true);
            $isObject = str_starts_with(ltrim($value), '{');
            $value = match (true) {
                is_array($decoded) && $isObject && $decoded === [] => throw self::invalidReference($errorKey),
                is_array($decoded), is_string($decoded), is_int($decoded) => $decoded,
                default => $value,
            };
        }

        if (is_array($value) && ! array_is_list($value)) {
            $value = match (true) {
                // a single document (EmbedsOne, or a JSON object) rather than a list
                array_key_exists('ref_id', $value) => [$value],
                // documents keyed by item (a Repeater's state)
                array_filter($value, is_array(...)) === $value => array_values($value),
                // a document without ref_id: its values are not references
                default => throw self::invalidReference($errorKey),
            };
        }

        $ids = [];
        foreach (is_array($value) ? $value : [$value] as $item) {
            $ids[] = self::referenceId(is_array($item) ? ($item['ref_id'] ?? null) : $item, $errorKey);
        }
        $ids = array_values(array_unique($ids));

        if ($relation['type'] === 'EmbedsOne' && count($ids) > 1) {
            throw AutoSyncConfigurationException::unsupportedRelationshipValue($model::class, $key, 'an EmbedsOne / HasOne relationship takes a single value.');
        }

        return (string) json_encode(self::miniDocuments($relation, $ids, $errorKey));
    }

    private static function referenceId(mixed $id, string $errorKey): string
    {
        if ((is_string($id) && $id !== '') || is_int($id) || $id instanceof ObjectId) {
            return (string) $id;
        }

        throw self::invalidReference($errorKey);
    }

    private static function invalidReference(string $errorKey): ValidationException
    {
        return ValidationException::withMessages([$errorKey => __('validation.exists', ['attribute' => $errorKey])]);
    }

    /**
     * @param  array<string, mixed>  $relation
     * @param  list<string>  $ids  distinct, in the order chosen in the form
     * @return list<array<string, mixed>>
     */
    private static function miniDocuments(array $relation, array $ids, string $errorKey): array
    {
        /** @var class-string<MDModel> $targetClass */
        $targetClass = $relation['modelTarget'];
        /** @var class-string<MDModel> $miniClass */
        $miniClass = $relation['model'];

        // one read for all the targets, through the query that the target's Resource grants in this panel (its
        // tenant scope and its own getEloquentQuery() restrictions); without one, the model's global scopes
        $targets = self::targetQuery($targetClass)->whereKey($ids)->get()->keyBy(static fn (Model $target): string => self::key($target));

        if (count($targets) !== count($ids)) {
            throw self::invalidReference($errorKey);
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
        // the same choice as for the written record: a synchronised Resource of the target wins over a native one
        $resource = MongoAutoSyncDriver::resourceFor(null, $targetClass);

        return $resource === null ? $targetClass::query() : $resource::getEloquentQuery();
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
