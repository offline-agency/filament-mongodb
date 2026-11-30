<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Support;

use MongoDB\Driver\Monitoring\CommandFailedEvent;
use MongoDB\Driver\Monitoring\CommandStartedEvent;
use MongoDB\Driver\Monitoring\CommandSubscriber;
use MongoDB\Driver\Monitoring\CommandSucceededEvent;

use function MongoDB\Driver\Monitoring\addSubscriber;
use function MongoDB\Driver\Monitoring\removeSubscriber;

/**
 * Counts the commands the MongoDB driver really sends (APM), by kind: a batch is one command, documents are the
 * entries of the batch (insert documents, update / delete statements).
 */
final class CommandCounter implements CommandSubscriber
{
    private const WRITES = ['insert' => 'documents', 'update' => 'updates', 'delete' => 'deletes', 'findAndModify' => null];

    /** @var list<array{command: string, collection: string, documents: int}> */
    public array $commands = [];

    /**
     * @return array{0: mixed, 1: self}
     */
    public static function during(callable $operation): array
    {
        $counter = new self;
        addSubscriber($counter);

        try {
            $result = $operation();
        } finally {
            removeSubscriber($counter);
        }

        return [$result, $counter];
    }

    public function commandStarted(CommandStartedEvent $event): void
    {
        $name = $event->getCommandName();
        $command = $event->getCommand();
        $collection = (string) ($command->{$name} ?? '');
        $field = self::WRITES[$name] ?? null;
        $documents = $field !== null && isset($command->{$field}) ? count((array) $command->{$field}) : 1;

        $this->commands[] = ['command' => $name, 'collection' => $collection, 'documents' => $documents];
    }

    public function commandSucceeded(CommandSucceededEvent $event): void {}

    public function commandFailed(CommandFailedEvent $event): void {}

    /**
     * @param  list<string>|null  $collections
     * @return array{batches: int, documents: int}
     */
    public function writes(?array $collections = null): array
    {
        $writes = array_filter($this->commands, fn (array $c) => array_key_exists($c['command'], self::WRITES)
            && ($collections === null || in_array($c['collection'], $collections, true)));

        return ['batches' => count($writes), 'documents' => array_sum(array_column($writes, 'documents'))];
    }

    /**
     * @param  list<string>  $collections
     */
    public function reads(array $collections): int
    {
        return count(array_filter($this->commands, fn (array $c) => in_array($c['command'], ['find', 'aggregate', 'count'], true)
            && in_array($c['collection'], $collections, true)));
    }
}
