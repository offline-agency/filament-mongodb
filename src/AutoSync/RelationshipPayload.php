<?php

namespace OfflineAgency\FilamentMongoDB\AutoSync;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;
use OfflineAgency\FilamentMongoDB\Exceptions\AutoSyncConfigurationException;
use OfflineAgency\MongoAutoSync\Context\SyncContext;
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

            $ids = self::storedIds($data[$key]);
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
        // JSON (a list, a document or a JSON string) carries the type of each id; form state does not
        $typed = false;

        if (is_string($value)) {
            // any other string ("123", a hexadecimal ObjectId) is an id as typed, never a number
            $decoded = in_array(ltrim($value)[0] ?? '', ['[', '{', '"'], true) ? json_decode($value, true) : null;
            $typed = is_array($decoded) || is_string($decoded);
            $value = match (true) {
                $decoded === [] && str_starts_with(ltrim($value), '{') => throw self::invalidReference($errorKey),
                $typed => $decoded,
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

        // in form state 123 and "123" are one value (see candidates())
        $values = array_unique(array_map(static fn (int|string $id): string => self::identity(self::candidates($id, $typed)[0]), $ids));
        if ($relation['type'] === 'EmbedsOne' && count($values) > 1) {
            throw AutoSyncConfigurationException::unsupportedRelationshipValue($model::class, $key, 'an EmbedsOne / HasOne relationship takes a single value.');
        }

        return (string) json_encode(self::miniDocuments($model, $relation, $ids, $typed, $errorKey));
    }

    /**
     * The keys an id can stand for. A JSON id has its own type. In form state, the integer 123 and the string
     * "123" are the same value: Filament's Select casts a decimal string without leading zeros to an integer, and
     * the browser sends strings; such an id stands for both keys, and resolves to the one the target query holds.
     *
     * @return list<int|string>
     */
    private static function candidates(int|string $id, bool $typed): array
    {
        if ($typed) {
            return [$id];
        }

        $digits = (string) $id;
        $isDecimal = ctype_digit($digits) && ($digits === '0' || $digits[0] !== '0') && (strlen($digits) < 19 || (strlen($digits) === 19 && strcmp($digits, (string) PHP_INT_MAX) <= 0));

        return $isDecimal ? [(int) $digits, $digits] : [$id];
    }

    /**
     * A reference with its type: an integer stays an integer and a string a string; an ObjectId is read as its
     * hexadecimal string, the form the select holds (laravel-mongodb stores such a string as the ObjectId).
     */
    private static function referenceId(mixed $id, string $errorKey): int|string
    {
        return match (true) {
            is_string($id) && $id !== '', is_int($id) => $id,
            $id instanceof ObjectId => (string) $id,
            default => throw self::invalidReference($errorKey),
        };
    }

    /**
     * The key of an id by BSON type and value, for deduplication and lookup.
     */
    private static function identity(int|string $id): string
    {
        return get_debug_type($id).':'.$id;
    }

    /**
     * The ref_id values of the stored copies of a relationship (null, one copy or a list), with their type.
     *
     * @return list<int|string>
     */
    private static function storedIds(mixed $value): array
    {
        $copies = is_array($value) && array_key_exists('ref_id', $value) ? [$value] : (is_iterable($value) ? $value : []);

        $ids = [];
        foreach ($copies as $copy) {
            $id = is_array($copy) ? ($copy['ref_id'] ?? null) : null;
            $id = $id instanceof ObjectId ? (string) $id : $id;
            if ((is_string($id) && $id !== '') || is_int($id)) {
                $ids[self::identity($id)] ??= $id;
            }
        }

        return array_values($ids);
    }

    private static function invalidReference(string $errorKey): ValidationException
    {
        return ValidationException::withMessages([$errorKey => __('validation.exists', ['attribute' => $errorKey])]);
    }

    /**
     * The mini documents of the selected targets, rebuilt from the stored targets, distinct and in the order chosen.
     *
     * @param  array<string, mixed>  $relation
     * @param  list<int|string>  $ids  as submitted
     * @return list<array<string, mixed>>
     *
     * @throws ValidationException when an id matches no target, or both the integer and the string key in form state
     */
    private static function miniDocuments(MDModel $source, array $relation, array $ids, bool $typed, string $errorKey): array
    {
        /** @var class-string<MDModel> $targetClass */
        $targetClass = $relation['modelTarget'];
        /** @var class-string<MDModel> $miniClass */
        $miniClass = $relation['model'];

        $lookup = [];
        foreach ($ids as $id) {
            foreach (self::candidates($id, $typed) as $candidate) {
                $lookup[self::identity($candidate)] = $candidate;
            }
        }

        // one read for all the targets, through the query that the target's Resource grants in this panel (its
        // tenant scope and its own getEloquentQuery() restrictions); without one, the model's global scopes.
        // The keys are compared with their type: whereKey() would cast them to the model's key type ("123" for
        // 123), while laravel-mongodb keeps the type of a value compared with _id (a 24-hexadecimal string is
        // read as the ObjectId it stands for).
        $query = self::targetQuery($source, $targetClass);
        $keyName = $query->getModel()->getKeyName();
        $targets = $query->whereIn(in_array($keyName, ['id', '_id'], true) ? '_id' : $keyName, array_values($lookup))->get()
            ->keyBy(static fn (Model $target): string => self::identity(self::key($target)));

        // distinct by stored key, with its BSON type: the integer 123 and the string "123" are two targets
        $selected = [];
        foreach ($ids as $id) {
            $found = array_values(array_filter(array_map(static fn (int|string $candidate): ?Model => $targets->get(self::identity($candidate)), self::candidates($id, $typed))));

            if ($found === []) {
                throw self::invalidReference($errorKey);
            }
            if (count($found) > 1) {
                throw ValidationException::withMessages([$errorKey => sprintf('The selected %s is ambiguous: both the integer key %2$s and the string key "%2$s" exist, and the form cannot tell them apart.', $errorKey, $id)]);
            }

            $selected[self::identity(self::key($found[0]))] ??= $found[0];
        }

        $fields = array_keys((new $miniClass)->getItems());

        return array_values(array_map(static function (Model $target) use ($fields): array {
            $document = [];
            foreach ($fields as $field) {
                $document[$field] = $field === 'ref_id' ? self::key($target) : self::plain($target->getAttribute($field));
            }

            return $document;
        }, $selected));
    }

    /**
     * @param  class-string<MDModel>  $targetClass
     * @return Builder<covariant Model>
     */
    private static function targetQuery(MDModel $source, string $targetClass): Builder
    {
        $target = SyncContext::targetModel($source::class, SyncContext::connectionName($source), $targetClass);
        $resource = MongoAutoSyncDriver::resourceFor(null, $targetClass);
        if ($resource === null) {
            return $target->newQuery();
        }

        // A Resource can build its visibility filters using database reads of its own.
        // Its completed query can grant access only to targets in the collection it queried.
        // global scopes applied first: one of them may change the queried connection or collection
        $query = $resource::getEloquentQuery()->applyScopes();
        $base = $query->getQuery();
        if (! $query->getModel() instanceof $targetClass || $base->getConnection() !== $target->getConnection() || $base->from !== $target->getTable()) {
            throw AutoSyncConfigurationException::targetQueryMismatch($resource, $targetClass, SyncContext::connectionName($target), $target->getTable());
        }

        return $query;
    }

    /**
     * The stored key of a target with its type (an ObjectId as its hexadecimal string).
     */
    private static function key(Model $model): int|string
    {
        $key = $model->getAttributes()[$model->getKeyName()] ?? null;

        return is_int($key) ? $key : SyncHelper::toString($key);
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
