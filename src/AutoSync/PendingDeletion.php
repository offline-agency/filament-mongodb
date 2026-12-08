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
use MongoDB\Driver\Exception\BulkWriteException;
use MongoDB\Laravel\Connection;
use MongoDB\Operation\FindOneAndUpdate;
use OfflineAgency\FilamentMongoDB\Exceptions\AutoSyncConfigurationException;
use OfflineAgency\FilamentMongoDB\Exceptions\DeletionInProgressException;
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
 * operation never closes a newer one. A record that is still stored is therefore only taken as "not deleted"
 * once the deletion that journaled it has stopped writing for a whole lease, and even then its entry is kept (with
 * that status and no lease), provided the journal has no confirmation of its deletion. A live document with a
 * confirmed deletion is a replacement: its children and the original journal must be preserved. A deletion
 * paused for longer than its lease may still delete the record, and stop
 * before its cleanup. Such an entry is finished once the record is gone, replaced when the record is deleted again,
 * and only dropped on request (resume-deletions --forget-not-deleted). A deletion that deletes its record after its
 * lease expired journals it again before its cleanup.
 *
 * Identity: an entry's _id is the record's class and stored key (with its BSON type), so the unique _id index
 * keeps one entry per record, also when two processes journal it at the same time. Entries journaled by earlier
 * versions have an ObjectId _id; they are resumed by that _id.
 *
 * With an Auto Sync context_resolver (a database per tenant), the entry is written in the tenant's database and
 * carries the context Auto Sync captures for its jobs (connection, database, tenant); resume() runs inside it.
 *
 * A successful deletion writes the journal before the source delete, confirms that delete, then closes the entry.
 */
final class PendingDeletion
{
    public const COLLECTION = 'filament_mongodb_pending_deletions';

    public const DEFAULT_LEASE_SECONDS = 600;

    private const TYPE_MAP = ['root' => 'array', 'document' => 'array', 'array' => 'array'];

    private const CLEANUP_STATES = ['cleaning', 'failed'];

    private readonly ObjectId $operation;

    /** the _id of the entry: the record's identity, or the ObjectId of an entry journaled by an earlier version */
    private readonly mixed $id;

    /** whether open() took over an entry that an earlier operation left (its lease expired): see release() */
    private bool $tookOver = false;

    private function __construct(private readonly MDModel $record, private readonly string $connection, private readonly string $resource, ?ObjectId $operation = null, mixed $id = null)
    {
        $this->operation = $operation ?? new ObjectId;
        $this->id = $id ?? self::identity($record);
    }

    /**
     * Journals the record before it is deleted. The entry is taken only when no other operation holds its lease:
     * otherwise a second deletion of the same record could replace the first one's entry and then remove it (when
     * it is vetoed), leaving nothing to finish the first one's cleanup.
     *
     * @param  class-string  $resource
     *
     * @throws DeletionInProgressException when another deletion of the record, or a resume of its entry, is running
     */
    public static function open(MDModel $record, string $resource): self
    {
        $pending = new self($record, $record->getConnectionName() ?? self::defaultConnection(), $resource);

        // Old journals used independent ObjectIds. They cannot collide with the current compound _id,
        // but a confirmed cleanup for this source still owns its snapshot.
        $legacy = self::collection($pending->connection)->findOne([
            '_id' => ['$type' => 'objectId'],
            ...self::identity($record),
            '$or' => [['source_deleted' => true], ['status' => ['$in' => self::CLEANUP_STATES]], ['status' => 'resuming', 'error' => ['$type' => 'string']]],
        ], ['projection' => ['_id' => 1]]);
        if ($legacy !== null) {
            throw IncompleteDeletionException::keyReused($record::class, self::key($record));
        }

        $taken = $pending->journal('deleting', self::availableForDeletion());
        if ($taken === null) {
            $existing = self::collection($pending->connection)->findOne(['_id' => $pending->id], ['typeMap' => self::TYPE_MAP]);
            if (is_array($existing) && self::sourceDeleted($existing)) {
                throw IncompleteDeletionException::keyReused($record::class, self::key($record));
            }

            throw DeletionInProgressException::of($record::class, self::key($record));
        }
        $pending->tookOver = $taken;

        return $pending;
    }

    /**
     * Confirm the source delete before any child or inverse cleanup. A delayed operation may reclaim an
     * unconfirmed entry after the lease expires. A different operation's confirmed snapshot is preserved.
     */
    public function deleted(): void
    {
        $this->journal('cleaning', ['$or' => [['operation' => $this->operation], self::availableForDeletion()]]);
    }

    /**
     * The record was not deleted (vetoed, or a failure before the deletion): nothing to finish. An entry this
     * deletion created is removed; an entry it took over from an earlier operation is kept as "not deleted", since
     * that operation may still delete the record and stop before its cleanup. Only an entry this operation still
     * owns is changed.
     */
    public function release(): void
    {
        $this->tookOver ? $this->keepAsNotDeleted() : $this->discard();
    }

    /**
     * Removes the entry, if this operation still owns it.
     *
     * @return bool false when another operation owns the entry
     */
    private function discard(): bool
    {
        return self::collection($this->connection)->deleteOne($this->owned())->getDeletedCount() === 1;
    }

    /**
     * The record is still stored after the lease of its deletion: the entry stays, without a lease, as "not deleted".
     */
    private function keepAsNotDeleted(): void
    {
        self::collection($this->connection)->updateOne(
            $this->owned(),
            ['$set' => ['status' => 'not deleted', 'lease_until' => null, 'updated_at' => self::now()]],
        );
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
            if (MongoAutoSyncDriver::isStored($this->record)) {
                throw IncompleteDeletionException::keyReused($this->record::class, self::key($this->record));
            }
            if (MongoAutoSyncDriver::hasKeyTwin($this->record)) {
                throw IncompleteDeletionException::keyTwin($this->record::class, self::key($this->record));
            }

            $this->record->exists = false;
            // destroyWithSync()'s own delete() then returns without writing or firing events
            $this->record->destroyWithSync();

            self::removeTargetCopies($this->record, $dispatchJobs);
            $this->cleanSuperseded();

            self::assertNoChildLeft($this->record);
        } catch (Throwable $exception) {
            self::collection($this->connection)->updateOne(
                $this->owned(),
                ['$set' => ['status' => 'failed', 'source_deleted' => true, 'error' => $exception::class.': '.$exception->getMessage(), 'lease_until' => null, 'updated_at' => self::now()]],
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
     * Finishes one journal entry, once claimed: a record that is still stored was not deleted (the deletion
     * stopped before delete() and its lease expired), its entry is kept as "not deleted", or dropped with $forget;
     * otherwise its cleanup runs again from the journaled attributes. An entry that another operation owns, or that
     * changed since it was listed, is left to that operation.
     *
     * @param  array<string, mixed>  $entry  an entry of pending()
     * @param  bool  $forget  drop the entry of a record that is still stored
     * @return 'finished'|'not deleted'|'forgotten'|'in progress'|'changed, skipped'|'finished, taken over'
     *
     * @throws Throwable the cleanup failure (the entry stays, with the error)
     */
    public static function resume(array $entry, bool $forget = false): string
    {
        $context = $entry['context'] ?? null;

        // the context of the deletion (its database, its tenant), checked against the connection as Auto Sync does
        return is_array($context) ? SyncContext::fromArray($context)->run(static fn (): string => self::resumeHere($entry, $forget)) : self::resumeHere($entry, $forget);
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return 'finished'|'not deleted'|'forgotten'|'in progress'|'changed, skipped'|'finished, taken over'
     */
    private static function resumeHere(array $entry, bool $forget): string
    {
        $class = $entry['model'];
        if (! is_string($class) || ! is_subclass_of($class, MDModel::class)) {
            throw AutoSyncConfigurationException::unknownPendingDeletion(is_string($class) ? $class : get_debug_type($class));
        }

        $connection = is_string($entry['connection'] ?? null) ? $entry['connection'] : self::defaultConnection();

        // an entry already found "not deleted" whose record is still stored: nothing to write
        if (! $forget && ($entry['status'] ?? null) === 'not deleted' && ! self::sourceDeleted($entry) && MongoAutoSyncDriver::isStored(self::rebuild($class, $connection, $entry))) {
            return 'not deleted';
        }

        $operation = new ObjectId;
        $claimed = self::claim($connection, $entry, $operation);

        if ($claimed === null) {
            $current = self::collection($connection)->findOne(['_id' => $entry['_id'] ?? null], ['typeMap' => self::TYPE_MAP]);

            return is_array($current) && self::leased($current) ? 'in progress' : 'changed, skipped';
        }

        $record = self::rebuild($class, $connection, $claimed);
        $pending = new self($record, $connection, is_string($claimed['resource'] ?? null) ? $claimed['resource'] : '', $operation, $claimed['_id'] ?? null);

        if (MongoAutoSyncDriver::isStored($record)) {
            if (self::sourceDeleted($claimed)) {
                // Keep the original error and attributes for the operator. --forget only applies to an
                // unconfirmed deletion whose source is still present.
                self::collection($connection)->updateOne($pending->owned(), ['$set' => ['status' => 'failed', 'lease_until' => null]]);

                throw IncompleteDeletionException::keyReused($class, self::key($record));
            }
            if ($forget && is_array($claimed['superseded'] ?? null) && $claimed['superseded'] !== []) {
                // an earlier generation of this key may have been deleted without its cleanup: keep its snapshot
                $pending->keepAsNotDeleted();

                throw IncompleteDeletionException::keyReused($class, self::key($record));
            }
            if ($forget) {
                $pending->discard();

                return 'forgotten';
            }

            $pending->keepAsNotDeleted();

            return 'not deleted';
        }

        if (! self::sourceDeleted($claimed)) {
            // A crash between deleting the source and writing its confirmation reached recovery. Persist
            // the observed absence before starting its cleanup, including for a legacy journal.
            self::collection($connection)->updateOne($pending->owned(), ['$set' => ['source_deleted' => true]]);
        }

        return $pending->finish(dispatchJobs: true) ? 'finished' : 'finished, taken over';
    }

    /**
     * The record of an entry, from its journaled attributes.
     *
     * @param  class-string<MDModel>  $class
     * @param  array<string, mixed>  $entry
     */
    private static function rebuild(string $class, string $connection, array $entry): MDModel
    {
        /** @var array<string, mixed> $attributes */
        $attributes = is_array($entry['attributes'] ?? null) ? $entry['attributes'] : [];

        $record = new $class;
        $record->setConnection($connection);
        $record->setRawAttributes($attributes, sync: true);

        return $record;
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
                'status' => $entry['status'] ?? null,
                '$or' => [['lease_until' => null], ['lease_until' => ['$lte' => $now]]],
            ],
            [
                // the confirmation of the delete only ever goes from false to true
                '$set' => ['operation' => $operation, 'status' => 'resuming', 'lease_until' => self::leaseUntil(), 'updated_at' => $now] + (self::sourceDeleted($entry) ? ['source_deleted' => true] : []),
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
     * A new deletion may acquire only an unconfirmed snapshot with no active lease.
     *
     * @return array<string, mixed>
     */
    private static function availableForDeletion(): array
    {
        return [
            '$or' => [['lease_until' => null], ['lease_until' => ['$lte' => self::now()]]],
            'source_deleted' => ['$ne' => true],
            'status' => ['$nin' => self::CLEANUP_STATES],
            'error' => null,
        ];
    }

    /** @param array<mixed> $entry */
    private static function sourceDeleted(array $entry): bool
    {
        // Entries written before the explicit marker recorded confirmation in these cleanup states.
        $status = $entry['status'] ?? null;

        return ($entry['source_deleted'] ?? false) === true || in_array($status, self::CLEANUP_STATES, true) || ($status === 'resuming' && is_string($entry['error'] ?? null));
    }

    /**
     * Writes the whole entry for this operation (creating it if there is none), with a new lease, when the existing
     * entry matches $condition.
     *
     * @param  array<string, mixed>  $condition  on the existing entry
     * @return bool|null true when an existing entry was taken over, false when the entry was created, null when
     *                   another operation holds it (the upsert found no entry to update, and the _id is taken)
     */
    private function journal(string $status, array $condition): ?bool
    {
        $now = self::now();
        $attributes = $this->record->getAttributes();
        $fields = [
            'model' => $this->record::class,
            'key' => self::key($this->record),
            'operation' => $this->operation,
            'status' => $status,
            'source_deleted' => $status === 'cleaning',
            'lease_until' => self::leaseUntil(),
            'connection' => $this->connection,
            'context' => SyncContext::capture($this->record)->toArray(),
            'resource' => $this->resource,
            'attributes' => $attributes,
            'error' => null,
            'updated_at' => $now,
        ];

        // An update pipeline: values are literals, never field paths or operators.
        $literal = static fn (mixed $value): array => ['$literal' => $value];
        // Taking over the entry of another operation keeps that operation's snapshot. Its deletion may have
        // removed a different generation of this key (stopped before confirming it), and that generation's copies
        // are only known from it: the cleanup removes them too, once the key is no longer stored.
        $takesOverOtherSnapshot = ['$and' => [
            ['$ne' => [['$type' => '$attributes'], 'missing']],
            ['$ne' => ['$operation', $literal($this->operation)]],
            ['$ne' => ['$attributes', $literal($attributes)]],
        ]];

        try {
            $result = self::collection($this->connection)->updateOne(
                ['_id' => self::identity($this->record)] + $condition,
                [
                    ['$set' => [
                        'superseded' => ['$cond' => [
                            $takesOverOtherSnapshot,
                            ['$concatArrays' => [['$ifNull' => ['$superseded', []]], [[
                                'operation' => '$operation', 'status' => '$status', 'attributes' => '$attributes', 'updated_at' => '$updated_at',
                            ]]]],
                            ['$ifNull' => ['$superseded', '$$REMOVE']],
                        ]],
                        'attempts' => ['$ifNull' => ['$attempts', 0]],
                        'created_at' => ['$ifNull' => ['$created_at', $literal($now)]],
                    ]],
                    ['$set' => array_map($literal, $fields)],
                ],
                ['upsert' => true],
            );
        } catch (BulkWriteException $exception) {
            if ($exception->getCode() !== 11000) {
                throw $exception;
            }

            return null;
        }

        return $result->getUpsertedCount() === 0;
    }

    /**
     * Removes the target copies and the children of the earlier generations whose snapshots this entry keeps
     * (see journal()). Their key is no longer stored, so every copy and child that references it is stale.
     */
    private function cleanSuperseded(): void
    {
        $entry = self::collection($this->connection)->findOne($this->owned(), ['projection' => ['superseded' => 1], 'typeMap' => self::TYPE_MAP]);
        $superseded = is_array($entry) && is_array($entry['superseded'] ?? null) ? $entry['superseded'] : [];

        // journal() only keeps a snapshot that differs from the one it writes
        foreach (array_filter(array_column($superseded, 'attributes'), is_array(...)) as $attributes) {
            $earlier = self::rebuild($this->record::class, $this->connection, ['attributes' => $attributes]);
            $earlier->exists = false;
            $earlier->destroyWithSync();
            // the `deleted` observer never ran for this snapshot: its background removals are always dispatched
            self::removeTargetCopies($earlier, dispatchJobs: true);
        }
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
     * Replay missing background jobs, or handle reverse EmbedsOne in foreground mode: upstream's synchronous
     * batchHandleSubTarget() (4083c96) returns early unless the inverse is EmbedsMany.
     */
    private static function removeTargetCopies(MDModel $record, bool $dispatchJobs): void
    {
        $background = (bool) config('laravel-mongo-auto-sync.use_background_sync');
        if (! $record->targetSyncEnabled() || ($background && ! $dispatchJobs)) {
            return;
        }

        foreach ($record->getMongoRelation() as $method => $relation) {
            $isEmbedded = SyncHelper::is_EO($relation['type'] ?? null) || SyncHelper::is_EM($relation['type'] ?? null);
            $removed = SyncHelper::refIds($record->getAttributes()[$method] ?? null);

            if (! $isEmbedded || ! SyncHelper::hasTarget($relation) || $removed === []) {
                continue;
            }
            if ($background) {
                SyncTargetJob::dispatchFor($record, $method, $relation, [], $removed);
            } elseif (SyncHelper::is_EO($relation['typeOnTarget'] ?? null)) {
                // what SyncTargetJob does for the background path: removeRelationWithSync() clears the EmbedsOne
                // only where it still references this record, and touches the target as any other removal
                $targets = SyncContext::targetModel($record::class, SyncContext::connectionName($record), SyncHelper::toString($relation['modelTarget']))
                    ->newQuery()->whereIn('id', $removed)->get();
                foreach ($targets as $target) {
                    /** @var MDModel $target */
                    $target->removeRelationWithSync(SyncHelper::toString($relation['methodOnTarget']), SyncHelper::storedKey($record), true, false);
                }
            }
        }
    }

    /**
     * The _id of a record's entry: its class and its stored key, with the key's BSON type (an ObjectId and its
     * hexadecimal string, or 123 and "123", are different records and must not share an entry).
     *
     * @return array{model: class-string<MDModel>, key: mixed}
     */
    private static function identity(MDModel $record): array
    {
        return ['model' => $record::class, 'key' => self::key($record)];
    }

    /**
     * @return array<string, mixed>
     */
    private function owned(): array
    {
        return ['_id' => $this->id, 'operation' => $this->operation];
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
