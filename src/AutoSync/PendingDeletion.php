<?php

namespace OfflineAgency\FilamentMongoDB\AutoSync;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Collection;
use MongoDB\Laravel\Connection;
use MongoDB\Operation\FindOneAndUpdate;
use OfflineAgency\FilamentMongoDB\Exceptions\AutoSyncConfigurationException;
use OfflineAgency\FilamentMongoDB\Exceptions\IncompleteDeletionException;
use OfflineAgency\MongoAutoSync\Context\SyncContext;
use OfflineAgency\MongoAutoSync\Helpers\SyncHelper;
use OfflineAgency\MongoAutoSync\Http\Models\MDModel;
use OfflineAgency\MongoAutoSync\Jobs\SyncTargetJob;
use Throwable;

/**
 * The durable journal of a synchronised deletion, in the record's own MongoDB database.
 *
 * Deleting the record is irreversible; removing its referenced children and the copies on its targets comes
 * after it and can fail (a child's listener, the queue, the server). Before the record is deleted, its class,
 * key, connection, Resource and stored attributes are journaled; the entry is removed once the cleanup is
 * complete. An entry that remains is a deletion to finish: `php artisan filament-mongodb:resume-deletions`
 * finishes it from the journaled attributes, also after a restart and when the record is gone. Finishing is
 * idempotent: Auto Sync removes only the copies and children that still reference the record.
 *
 * Ownership: every write of an entry is made by one operation (the deletion, or a resume) and carries its id and a
 * lease (filament-mongodb.deletion_lease_seconds, 600 by default). A resume claims an entry atomically, only when
 * the entry is still the one it listed and its lease has expired, so it never works on an entry that a running
 * deletion or another resume owns; an operation only closes or fails the entry while it still owns it, so a late
 * operation never closes a newer one. A record that is still stored is therefore only taken as "never deleted"
 * once the deletion that journaled it has stopped writing for a whole lease. A deletion that deletes its record
 * after its lease expired journals it again before its cleanup.
 *
 * With an Auto Sync context_resolver (a database per tenant), the entry is written in the tenant's database and
 * carries the context Auto Sync captures for its jobs (connection, database, tenant); resume() runs inside it.
 *
 * Bookkeeping cost: one upsert before and one delete after every synchronised deletion, plus one read per
 * referenced relationship whose children are deleted with the record (the check that none was left).
 */
final class PendingDeletion
{
    public const COLLECTION = 'filament_mongodb_pending_deletions';

    public const DEFAULT_LEASE_SECONDS = 600;

    private const TYPE_MAP = ['root' => 'array', 'document' => 'array', 'array' => 'array'];

    private readonly ObjectId $operation;

    private readonly UTCDateTime $leasedAt;

    private function __construct(private readonly MDModel $record, private readonly string $connection, private readonly string $resource, ?ObjectId $operation = null)
    {
        $this->operation = $operation ?? new ObjectId;
        $this->leasedAt = self::now();
    }

    /**
     * Journals the record before it is deleted.
     *
     * @param  class-string  $resource
     */
    public static function open(MDModel $record, string $resource): self
    {
        $pending = new self($record, $record->getConnectionName() ?? self::defaultConnection(), $resource);
        $pending->journal('deleting');

        return $pending;
    }

    /**
     * The record is deleted: its cleanup starts. While the lease of this deletion holds, no resume took its entry;
     * past half of it (the clocks of two servers may differ), the entry is journaled again, since a resume may
     * have dropped it as "never deleted" while this deletion was paused before delete().
     */
    public function deleted(): void
    {
        if (self::now()->toDateTime()->getTimestamp() - $this->leasedAt->toDateTime()->getTimestamp() >= intdiv(self::leaseSeconds(), 2)) {
            $this->journal('cleaning');
        }
    }

    /**
     * The record was not deleted (vetoed, or a failure before the deletion): nothing to finish. Only an entry this
     * operation still owns is removed.
     *
     * @return bool false when another operation owns the entry
     */
    public function discard(): bool
    {
        return self::collection($this->connection)->deleteOne($this->owned())->getDeletedCount() === 1;
    }

    /**
     * Removes the children and the target copies of the deleted record, checks that no referenced child is left,
     * then removes the journal entry. On failure the entry stays, with the error and without a lease, for resume().
     *
     * @param  bool  $dispatchJobs  re-dispatch the background removals: the `deleted` observer may not have
     *                              dispatched them (a failure during or after the deletion, or a resume)
     * @return bool false when another operation took the entry over meanwhile (it closes or keeps it)
     *
     * @throws Throwable the cleanup failure, or IncompleteDeletionException
     */
    public function finish(bool $dispatchJobs): bool
    {
        try {
            $this->record->exists = false;
            // destroyWithSync()'s own delete() then returns without writing or firing events
            $this->record->destroyWithSync();

            if ($dispatchJobs) {
                self::dispatchTargetRemovals($this->record);
            }

            self::assertNoChildLeft($this->record);
        } catch (Throwable $exception) {
            self::collection($this->connection)->updateOne(
                $this->owned(),
                ['$set' => ['status' => 'failed', 'error' => $exception::class.': '.$exception->getMessage(), 'lease_until' => null, 'updated_at' => self::now()]],
            );

            throw $exception;
        }

        return $this->discard();
    }

    /**
     * The journal entries of a connection, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public static function pending(?string $connection = null): array
    {
        $entries = self::collection($connection ?? self::defaultConnection())->find([], [
            'sort' => ['created_at' => 1, '_id' => 1],
            'typeMap' => self::TYPE_MAP,
        ]);

        /** @var list<array<string, mixed>> */
        return iterator_to_array($entries, false);
    }

    /**
     * Finishes one journal entry, once claimed: a record that is still stored was never deleted (the deletion
     * stopped before delete() and its lease expired), its entry is dropped; otherwise its cleanup runs again from
     * the journaled attributes. An entry that another operation owns, or that changed since it was listed, is
     * left to that operation.
     *
     * @param  array<string, mixed>  $entry  an entry of pending()
     * @return 'finished'|'not deleted'|'in progress'|'changed, skipped'|'finished, taken over'
     *
     * @throws Throwable the cleanup failure (the entry stays, with the error)
     */
    public static function resume(array $entry): string
    {
        $context = $entry['context'] ?? null;

        // the context of the deletion (its database, its tenant), checked against the connection as Auto Sync does
        return is_array($context) ? SyncContext::fromArray($context)->run(static fn (): string => self::resumeHere($entry)) : self::resumeHere($entry);
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return 'finished'|'not deleted'|'in progress'|'changed, skipped'|'finished, taken over'
     */
    private static function resumeHere(array $entry): string
    {
        $class = $entry['model'];
        if (! is_string($class) || ! is_subclass_of($class, MDModel::class)) {
            throw AutoSyncConfigurationException::unknownPendingDeletion(is_string($class) ? $class : get_debug_type($class));
        }

        $connection = is_string($entry['connection'] ?? null) ? $entry['connection'] : self::defaultConnection();
        $operation = new ObjectId;
        $claimed = self::claim($connection, $entry, $operation);

        if ($claimed === null) {
            $current = self::collection($connection)->findOne(['_id' => $entry['_id'] ?? null], ['typeMap' => self::TYPE_MAP]);

            return is_array($current) && self::leased($current) ? 'in progress' : 'changed, skipped';
        }

        /** @var array<string, mixed> $attributes */
        $attributes = is_array($claimed['attributes'] ?? null) ? $claimed['attributes'] : [];

        /** @var MDModel $record */
        $record = new $class;
        $record->setConnection($connection);
        $record->setRawAttributes($attributes, sync: true);

        $pending = new self($record, $connection, is_string($claimed['resource'] ?? null) ? $claimed['resource'] : '', $operation);

        if (MongoAutoSyncDriver::isStored($record)) {
            $pending->discard();

            return 'not deleted';
        }

        return $pending->finish(dispatchJobs: true) ? 'finished' : 'finished, taken over';
    }

    /**
     * Takes an entry over for $operation: only the entry as it was listed (same operation, also none for an entry
     * journaled before operations existed) and only once its lease has expired.
     *
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>|null the claimed entry, or null when it is owned by, or was changed by, another operation
     */
    private static function claim(string $connection, array $entry, ObjectId $operation): ?array
    {
        $now = self::now();

        /** @var array<string, mixed>|null */
        return self::collection($connection)->findOneAndUpdate(
            [
                '_id' => $entry['_id'] ?? null,
                'operation' => $entry['operation'] ?? null,
                '$or' => [['lease_until' => null], ['lease_until' => ['$lte' => $now]]],
            ],
            [
                '$set' => ['operation' => $operation, 'status' => 'resuming', 'lease_until' => self::leaseUntil(), 'updated_at' => $now],
                '$inc' => ['attempts' => 1],
            ],
            ['returnDocument' => FindOneAndUpdate::RETURN_DOCUMENT_AFTER, 'typeMap' => self::TYPE_MAP],
        );
    }

    /**
     * @param  array<mixed>  $entry
     */
    private static function leased(array $entry): bool
    {
        $until = $entry['lease_until'] ?? null;

        return $until instanceof UTCDateTime && $until->toDateTime() > self::now()->toDateTime();
    }

    /**
     * Writes the whole entry for this operation (creating it again if it was dropped), with a new lease.
     */
    private function journal(string $status): void
    {
        $now = self::now();

        self::collection($this->connection)->updateOne(
            self::filter($this->record),
            [
                '$set' => [
                    'operation' => $this->operation,
                    'status' => $status,
                    'lease_until' => self::leaseUntil(),
                    'connection' => $this->connection,
                    'context' => SyncContext::capture($this->record)->toArray(),
                    'resource' => $this->resource,
                    'attributes' => $this->record->getAttributes(),
                    'error' => null,
                    'updated_at' => $now,
                ],
                '$setOnInsert' => ['attempts' => 0, 'created_at' => $now],
            ],
            ['upsert' => true],
        );
    }

    /**
     * A referenced child that its relationship deletes with the record and that is still there: Auto Sync deletes
     * the children one by one and ignores a delete() that a `deleting` listener vetoed.
     *
     * @throws IncompleteDeletionException
     */
    private static function assertNoChildLeft(MDModel $record): void
    {
        $left = [];

        foreach ($record->getMongoRelation() as $method => $relation) {
            $type = $relation['type'] ?? null;
            if (! (SyncHelper::is_HM($type) || SyncHelper::is_HO($type)) || ! SyncHelper::deletesReferencedChildren($relation)) {
                continue;
            }

            // the relationship's query, with the child's global scopes, as destroyWithSync() loads the children
            $relationship = $record->{$method}();
            $children = $relationship instanceof Relation ? $relationship->get()->all() : [];
            $keys = array_values(array_map(static fn (Model $child): mixed => $child->getAttributes()[$child->getKeyName()] ?? $child->getKey(), $children));
            if ($keys !== []) {
                $left[$method] = $keys;
            }
        }

        if ($left !== []) {
            throw IncompleteDeletionException::childrenLeft($record::class, self::key($record), $left);
        }
    }

    /**
     * The background removals the `deleted` observer dispatches; SyncTargetJob reloads the source, so a job for
     * a deleted source only removes copies, and a duplicate job changes nothing.
     */
    private static function dispatchTargetRemovals(MDModel $record): void
    {
        if (! config('laravel-mongo-auto-sync.use_background_sync') || ! $record->targetSyncEnabled()) {
            return;
        }

        foreach ($record->getMongoRelation() as $method => $relation) {
            $isEmbedded = SyncHelper::is_EO($relation['type'] ?? null) || SyncHelper::is_EM($relation['type'] ?? null);
            $removed = SyncHelper::refIds($record->getAttributes()[$method] ?? null);

            if ($isEmbedded && SyncHelper::hasTarget($relation) && $removed !== []) {
                SyncTargetJob::dispatchFor($record, $method, $relation, [], $removed);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function filter(MDModel $record): array
    {
        return ['model' => $record::class, 'key' => self::key($record)];
    }

    /**
     * @return array<string, mixed>
     */
    private function owned(): array
    {
        return self::filter($this->record) + ['operation' => $this->operation];
    }

    private static function now(): UTCDateTime
    {
        return new UTCDateTime(Date::now());
    }

    private static function leaseUntil(): UTCDateTime
    {
        return new UTCDateTime(Date::now()->addSeconds(self::leaseSeconds()));
    }

    private static function leaseSeconds(): int
    {
        $seconds = config('filament-mongodb.deletion_lease_seconds');

        return is_int($seconds) && $seconds > 0 ? $seconds : self::DEFAULT_LEASE_SECONDS;
    }

    private static function defaultConnection(): string
    {
        $connection = config('database.default');

        return is_string($connection) ? $connection : 'mongodb';
    }

    /**
     * The key as stored, with its BSON type: an ObjectId and its hexadecimal string, or 123 and "123", are
     * different records and must not share a journal entry.
     */
    public static function key(MDModel $record): mixed
    {
        return $record->getAttributes()[$record->getKeyName()] ?? $record->getKey();
    }

    private static function collection(string $connection): Collection
    {
        /** @var ConnectionInterface $database */
        $database = DB::connection($connection);

        if (! $database instanceof Connection) {
            throw AutoSyncConfigurationException::notMongoConnection($connection);
        }

        return $database->getDatabase()->selectCollection(self::COLLECTION);
    }
}
