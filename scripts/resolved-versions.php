<?php

/**
 * Prints the resolved version and source reference of the required packages, read once from Composer's
 * installed.json, and fails when one is missing.
 *
 *   php scripts/resolved-versions.php [--installed=vendor/composer/installed.json] package/a package/b ...
 *
 * `composer show a b c` is not a substitute: Composer reads the second argument as a version constraint.
 */
$installedFile = 'vendor/composer/installed.json';
$required = [];

foreach (array_slice($argv, 1) as $argument) {
    if (str_starts_with($argument, '--installed=')) {
        $installedFile = substr($argument, strlen('--installed='));
    } else {
        $required[] = $argument;
    }
}

if ($required === []) {
    fwrite(STDERR, "Usage: php scripts/resolved-versions.php [--installed=path] package/name ...\n");
    exit(2);
}

$installed = is_file($installedFile) ? json_decode((string) file_get_contents($installedFile), true) : null;
// Composer 2 wraps the list in {"packages": [...]}, Composer 1 wrote the list itself
$packages = is_array($installed) ? ($installed['packages'] ?? $installed) : null;

if (! is_array($packages)) {
    fwrite(STDERR, "Cannot read the installed packages from {$installedFile}\n");
    exit(1);
}

$byName = [];
foreach ($packages as $package) {
    if (is_array($package) && isset($package['name'])) {
        $byName[$package['name']] = $package;
    }
}

$missing = [];
foreach ($required as $name) {
    if (! isset($byName[$name])) {
        $missing[] = $name;

        continue;
    }

    $package = $byName[$name];
    $reference = $package['source']['reference'] ?? $package['dist']['reference'] ?? '-';
    printf("%s %s %s\n", $name, $package['version'] ?? '?', $reference);
}

if ($missing !== []) {
    fwrite(STDERR, 'Not installed: '.implode(', ', $missing)."\n");
    exit(1);
}
