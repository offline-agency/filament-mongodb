<?php

/*
 * The version report of the CI matrix: one read of installed.json, every required package, a visible failure.
 */

function resolvedVersions(array $arguments): array
{
    exec(sprintf('%s %s %s 2>&1', escapeshellarg(PHP_BINARY), escapeshellarg(dirname(__DIR__, 3).'/scripts/resolved-versions.php'), implode(' ', array_map('escapeshellarg', $arguments))), $output, $code);

    return [$code, implode("\n", $output)];
}

it('reports the version and reference of every required package of this installation', function () {
    [$code, $output] = resolvedVersions(['laravel/framework', 'filament/filament', 'livewire/livewire', 'mongodb/laravel-mongodb', 'offline-agency/laravel-mongo-auto-sync']);

    $installed = json_decode((string) file_get_contents(dirname(__DIR__, 3).'/vendor/composer/installed.json'), true)['packages'];
    $autoSync = collect($installed)->firstWhere('name', 'offline-agency/laravel-mongo-auto-sync');

    expect($code)->toBe(0)
        ->and(explode("\n", $output))->toHaveCount(5)
        ->and($output)->toContain('offline-agency/laravel-mongo-auto-sync dev-develop '.$autoSync['source']['reference'])
        ->and($output)->toMatch('/^filament\/filament v?5\.\d+\.\d+ [0-9a-f]{40}$/m');
});

it('fails visibly when a required package is missing', function () {
    [$code, $output] = resolvedVersions(['laravel/framework', 'offline-agency/not-installed']);

    expect($code)->toBe(1)
        ->and($output)->toContain('laravel/framework ')
        ->and($output)->toContain('Not installed: offline-agency/not-installed');
});

it('reads both installed.json layouts and refuses an unreadable one', function () {
    $file = tempnam(sys_get_temp_dir(), 'installed');

    file_put_contents($file, json_encode([['name' => 'a/b', 'version' => '1.2.3', 'dist' => ['reference' => 'abc']], 'junk']));
    expect(resolvedVersions(["--installed={$file}", 'a/b']))->toBe([0, 'a/b 1.2.3 abc']);

    file_put_contents($file, json_encode(['packages' => [['name' => 'a/b']]]));
    expect(resolvedVersions(["--installed={$file}", 'a/b']))->toBe([0, 'a/b ? -']);

    file_put_contents($file, 'not json');
    expect(resolvedVersions(["--installed={$file}", 'a/b'])[0])->toBe(1)
        ->and(resolvedVersions([])[0])->toBe(2);
});
