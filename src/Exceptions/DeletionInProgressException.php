<?php

namespace OfflineAgency\FilamentMongoDB\Exceptions;

use RuntimeException;

/**
 * Another operation (a deletion of the same record, or a resume of its journal entry) holds the lease of the
 * record's journal entry: this deletion is refused before anything is deleted, so that the running operation keeps
 * the only entry that can finish its cleanup.
 */
final class DeletionInProgressException extends RuntimeException
{
    public static function of(string $model, mixed $key): self
    {
        return new self(sprintf(
            'The deletion of %s [%s] is refused: another deletion of this record, or a resume of its journal entry, is still running. Try again once it has finished.',
            $model,
            IncompleteDeletionException::keyLabel($key),
        ));
    }
}
