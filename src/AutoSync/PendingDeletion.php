<?php

namespace OfflineAgency\FilamentMongoDB\AutoSync;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Collection;
use MongoDB\Laravel\Connection;
use OfflineAgency\FilamentMongoDB\Exceptions\AutoSyncConfigurationException;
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
 * With an Auto Sync context_resolver (a database per tenant), the entry is written in the tenant's database and
 * carries the context Auto Sync captures for its jobs (connection, database, tenant); resume() runs inside it.
 *
 * Bookkeeping cost: one upsert before and one delete after every synchronised deletion.
 */
final class PendingDeletion
{
    public const COLLECTION = 'filament_mongodb_pending_deletions';

    private function __construct(private readonly MDModel $record, private readonly string $connection) {}

    /**
     * Journals the record before it is deleted.
     *
     * @param  class-string  $resource
     */
    public static function open(MDModel $record, string $resource): self
    {
        $connection = $record->getConnectionName() ?? self::defaultConnection();
        $now = new UTCDateTime;

        self::collection($connection)->updateOne(
            ['model' => $record::class, 'key' => self::key($record)],
            [
                '$set' => ['connection' => $connection, 'context' => SyncContext::capture($record)->toArray(), 'resource' => $resource, 'attributes' => $record->getAttributes(), 'status' => 'pending', 'error' => null, 'updated_at' => $now],
                '$setOnInsert' => ['attempts' => 0, 'created_at' => $now],
            ],
            ['upsert' => true],
        );

        return new self($record, $connection);
    }

    /**
     * The record was not deleted (vetoed, or a failure before the deletion): nothing to finish.
     */
    public function discard(): void
    {
        self::collection($this->connection)->deleteOne(['model' => $this->record::class, 'key' => self::key($this->record)]);
    }

    /**
     * Removes the children and the target copies of the deleted record, then the journal entry. On failure the
     * entry stays, with the error, for resume().
     *
     * @param  bool  $dispatchJobs  re-dispatch the background removals: the `deleted` observer may not have
     *                              dispatched them (a failure during or after the deletion, or a resume)
     *
     * @throws Throwable the cleanup failure
     */
    public function finish(bool $dispatchJobs): void
    {
        try {
            $this->record->exists = false;
            // destroyWithSync()'s own delete() then returns without writing or firing events
            $this->record->destroyWithSync();

            if ($dispatchJobs) {
                self::dispatchTargetRemovals($this->record);
            }
        } catch (Throwable $exception) {
            self::collection($this->connection)->updateOne(
                ['model' => $this->record::class, 'key' => self::key($this->record)],
                ['$set' => ['status' => 'failed', 'error' => $exception::class.': '.$exception->getMessage(), 'updated_at' => new UTCDateTime]],
            );

            throw $exception;
        }

        $this->discard();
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
            'typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array'],
        ]);

        /** @var list<array<string, mixed>> */
        return iterator_to_array($entries, false);
    }

    /**
     * Finishes one journal entry: a record that is still stored was never deleted (the process stopped before
     * the deletion), its entry is dropped; otherwise its cleanup runs again from the journaled attributes.
     *
     * @param  array<string, mixed>  $entry  an entry of pending()
     * @return 'finished'|'not deleted'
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
     * @return 'finished'|'not deleted'
     */
    private static function resumeHere(array $entry): string
    {
        $class = $entry['model'];
        if (! is_string($class) || ! is_subclass_of($class, MDModel::class)) {
            throw AutoSyncConfigurationException::unknownPendingDeletion(is_string($class) ? $class : get_debug_type($class));
        }

        $connection = is_string($entry['connection'] ?? null) ? $entry['connection'] : self::defaultConnection();
        /** @var array<string, mixed> $attributes */
        $attributes = is_array($entry['attributes'] ?? null) ? $entry['attributes'] : [];

        /** @var MDModel $record */
        $record = new $class;
        $record->setConnection($connection);
        $record->setRawAttributes($attributes, sync: true);

        self::collection($connection)->updateOne(['_id' => $entry['_id'] ?? new ObjectId], ['$inc' => ['attempts' => 1]]);
        $pending = new self($record, $connection);

        if (MongoAutoSyncDriver::isStored($record)) {
            $pending->discard();

            return 'not deleted';
        }

        $pending->finish(dispatchJobs: true);

        return 'finished';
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

    private static function defaultConnection(): string
    {
        $connection = config('database.default');

        return is_string($connection) ? $connection : 'mongodb';
    }

    /**
     * The key as stored, with its BSON type: an ObjectId and its hexadecimal string, or 123 and "123", are
     * different records and must not share a journal entry.
     */
    private static function key(MDModel $record): mixed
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
