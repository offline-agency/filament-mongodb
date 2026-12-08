<?php

use OfflineAgency\FilamentMongoDB\Tests\TestCase;

it('keeps workers with the same ordinal in different runs on separate MongoDB databases', function () {
    $previous = getenv('UNIQUE_TEST_TOKEN');
    $ordinal = getenv('TEST_TOKEN');

    try {
        putenv('TEST_TOKEN=1');
        putenv('UNIQUE_TEST_TOKEN=run-a-1');
        $first = TestCase::databaseName();
        expect(TestCase::databaseName())->toBe($first);

        putenv('UNIQUE_TEST_TOKEN=run-b-1');
        expect(TestCase::databaseName())->not->toBe($first);

        putenv('UNIQUE_TEST_TOKEN');
        $fallback = TestCase::databaseName();
        putenv('TEST_TOKEN=2');
        expect(TestCase::databaseName())->not->toBe($fallback);

        putenv('TEST_TOKEN');
        expect(TestCase::databaseName())->toBe('filament_mongodb_testing');
    } finally {
        putenv($previous === false ? 'UNIQUE_TEST_TOKEN' : 'UNIQUE_TEST_TOKEN='.$previous);
        putenv($ordinal === false ? 'TEST_TOKEN' : 'TEST_TOKEN='.$ordinal);
    }
});
