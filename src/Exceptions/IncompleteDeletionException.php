<?php

namespace OfflineAgency\FilamentMongoDB\Exceptions;

use MongoDB\BSON\ObjectId;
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
            $left[] = sprintf('%s [%s]', $relation, implode(', ', array_map(self::label(...), $keys)));
        }

        return new self(sprintf(
            'The deletion of %s [%s] is incomplete: the referenced children %s were not deleted (a deleting listener vetoed them). '
            .'Run php artisan filament-mongodb:resume-deletions once they can be deleted.',
            $model,
            self::label($key),
            implode('; ', $left),
        ));
    }

    private static function label(mixed $key): string
    {
        return match (true) {
            is_int($key) => (string) $key,
            is_string($key) => json_encode($key, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: $key,
            $key instanceof ObjectId => (string) $key,
            default => get_debug_type($key),
        };
    }
}
