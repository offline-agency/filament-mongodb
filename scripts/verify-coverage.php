<?php

/**
 * Exact line-coverage gate on a Clover report.
 *
 *   php scripts/verify-coverage.php build/coverage/clover.xml src
 *
 * Every PHP source file must appear exactly once, including files the tests never load. Each file must have
 * all its statements covered and the project totals must match the sum of the files. Integer counters keep
 * percentages such as 9999/10000 from passing by rounding.
 */
[$script, $clover, $sourceDir] = $argv + [null, 'build/coverage/clover.xml', 'src'];

if (! is_file($clover)) {
    fwrite(STDERR, "Clover report not found: {$clover}\n");
    exit(1);
}

$sourceDir = realpath($sourceDir) ?: exit(fwrite(STDERR, "Source directory not found\n") ? 1 : 1);
$xml = simplexml_load_file($clover) ?: exit(fwrite(STDERR, "Invalid Clover XML\n") ? 1 : 1);

$reported = [];
$errors = [];
$statements = 0;
$covered = 0;
foreach ($xml->xpath('//file') as $file) {
    $path = realpath((string) $file['name']) ?: (string) $file['name'];
    if (isset($reported[$path])) {
        $errors[] = "{$path}: duplicate file in the Clover report";
    }

    $metrics = $file->metrics;
    $fileStatements = (int) $metrics['statements'];
    $fileCovered = (int) $metrics['coveredstatements'];

    $uncoveredLines = [];
    foreach ($file->line as $line) {
        if ((string) $line['type'] === 'stmt' && (int) $line['count'] === 0) {
            $uncoveredLines[] = (int) $line['num'];
        }
    }

    $reported[$path] = ['statements' => $fileStatements, 'covered' => $fileCovered, 'uncovered' => $uncoveredLines];
    $statements += $fileStatements;
    $covered += $fileCovered;
}

$sources = new RegexIterator(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($sourceDir, FilesystemIterator::SKIP_DOTS)), '/\.php$/');
$sourceCount = 0;
foreach ($sources as $source) {
    $sourceCount++;
    $path = $source->getRealPath();
    $relative = substr($path, strlen($sourceDir) + 1);

    if (! array_key_exists($path, $reported)) {
        $errors[] = "{$relative}: missing from the report";

        continue;
    }

    $file = $reported[$path];
    if ($file['covered'] !== $file['statements'] || $file['uncovered'] !== []) {
        $errors[] = sprintf('%s: %d/%d lines covered, uncovered lines: %s', $relative, $file['covered'], $file['statements'], implode(', ', $file['uncovered']));
    }
}

$projectMetrics = $xml->project->metrics;
if ((int) $projectMetrics['statements'] !== $statements || (int) $projectMetrics['coveredstatements'] !== $covered) {
    $errors[] = sprintf('project totals %d/%d differ from the sum of the files %d/%d', (int) $projectMetrics['coveredstatements'], (int) $projectMetrics['statements'], $covered, $statements);
}

$extra = array_diff(array_keys($reported), array_map(fn ($f) => $f->getRealPath(), iterator_to_array(new RegexIterator(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($sourceDir, FilesystemIterator::SKIP_DOTS)), '/\.php$/'), false)));
foreach ($extra as $path) {
    $errors[] = "{$path}: reported but not under the source directory";
}

printf("Source files: %d, reported files: %d, lines covered: %d/%d\n", $sourceCount, count($reported), $covered, $statements);

if ($errors !== [] || $statements === 0) {
    fwrite(STDERR, implode("\n", $errors ?: ['no executable line reported'])."\n");
    exit(1);
}

echo "Line coverage is exactly 100%.\n";
