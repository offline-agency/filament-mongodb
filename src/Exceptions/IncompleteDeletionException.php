<?php

namespace OfflineAgency\FilamentMongoDB\Exceptions;

use MongoDB\BSON\ObjectId;
use OfflineAgency\FilamentMongoDB\AutoSync\PendingDeletion;
use RuntimeException;

/**
 * A synchronised record was deleted but its cleanup did not complete: a referenced child is still there (a
 * `deleting` listener vetoed it, or its delete() skipped it). The journal entry stays until
 * `filament-mongodb:resume-deletions` completes the cleanup.
 */
final class IncompleteDeletionException extends RuntimeException
{
    /**
     * @param  array<string, list<mixed>>  $children  the keys of the children still there, by relationship
     */
    public static function childrenLeft(string $model, mixed $key, array $children): self
    {
        $left = [];
        foreach ($children as $relation => $keys) {
            $left[] = sprintf('%s [%s]', $relation, implode(', ', array_map(self::keyLabel(...), $keys)));
        }

        return new self(sprintf(
            'The deletion of %s [%s] is incomplete: the referenced children %s were not deleted (a deleting listener vetoed them). '
            .'Run php artisan filament-mongodb:resume-deletions once they can be deleted.',
            $model,
            self::keyLabel($key),
            implode('; ', $left),
        ));
    }

    public static function keyReused(string $model, mixed $key): self
    {
        return new self(sprintf('The deletion of %s [%s] cannot be resumed because its key is in use by a replacement document: its cleanup would also remove the replacement\'s children and copies. The original journal entry is retained in %s. Compare its attributes with the replacement, then either delete the replacement outside the panel and run filament-mongodb:resume-deletions, or remove what is left of the original generation by hand and delete that entry.', $model, self::keyLabel($key), PendingDeletion::COLLECTION));
    }

    public static function keyTwin(string $model, mixed $key): self
    {
        return new self(sprintf('The deletion of %s [%s] has a surviving BSON key twin. Auto Sync cannot distinguish their inverse links. Reconcile the shared references before resuming.', $model, self::keyLabel($key)));
    }

    /**
     * A key as shown in messages: an integer as is, a string JSON-quoted, an ObjectId as its hexadecimal string.
     *
     * @internal
     */
    public static function keyLabel(mixed $key): string
    {
        return match (true) {
            is_int($key) => (string) $key,
            is_string($key) => json_encode($key, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: $key,
            $key instanceof ObjectId => (string) $key,
            default => get_debug_type($key),
        };
    }
}
