<?php

use Symfony\Component\Process\Process;

it('verifies the merged Clover report against every source file', function (
    int $total,
    int $covered,
    int $lineHits,
    int $projectCovered,
    bool $includeSecondSource,
    string $expected,
    bool $duplicate = false,
) {
    $directory = sys_get_temp_dir().'/filament-clover-'.bin2hex(random_bytes(8));
    mkdir($directory.'/src', recursive: true);
    $first = $directory.'/src/First.php';
    $second = $directory.'/src/Second.php';
    $report = $directory.'/clover.xml';

    try {
        touch($first);
        touch($second);
        $xml = new SimpleXMLElement('<coverage><project/></coverage>');
        $file = $xml->project->addChild('file');
        $file->addAttribute('name', $first);
        $line = $file->addChild('line');
        $line->addAttribute('num', '7');
        $line->addAttribute('type', 'stmt');
        $line->addAttribute('count', (string) $lineHits);
        $metrics = $file->addChild('metrics');
        $metrics->addAttribute('statements', (string) $total);
        $metrics->addAttribute('coveredstatements', (string) $covered);
        if ($duplicate) {
            $copy = $xml->project->addChild('file');
            $copy->addAttribute('name', $first);
            $copyMetrics = $copy->addChild('metrics');
            $copyMetrics->addAttribute('statements', '1');
            $copyMetrics->addAttribute('coveredstatements', '1');
        }
        if ($includeSecondSource) {
            $empty = $xml->project->addChild('file');
            $empty->addAttribute('name', $second);
            $metrics = $empty->addChild('metrics');
            $metrics->addAttribute('statements', '0');
            $metrics->addAttribute('coveredstatements', '0');
        }
        $project = $xml->project->addChild('metrics');
        $project->addAttribute('statements', (string) ($total + ($duplicate ? 1 : 0)));
        $project->addAttribute('coveredstatements', (string) $projectCovered);
        $xml->asXML($report);

        $process = new Process([PHP_BINARY, __DIR__.'/../../scripts/verify-coverage.php', $report, $directory.'/src']);
        $process->run();
        if ($expected === '') {
            expect($process->isSuccessful())->toBeTrue()
                ->and($process->getOutput())->toContain('Line coverage is exactly 100%.');
        } else {
            expect($process->getExitCode())->toBe(1)
                ->and($process->getErrorOutput())->toContain($expected);
        }
    } finally {
        unlink($report);
        unlink($first);
        unlink($second);
        rmdir($directory.'/src');
        rmdir($directory);
    }
})->with([
    'full coverage, including a file with no statements' => [1, 1, 1, 1, true, ''],
    'one uncovered statement despite rounded percentage' => [10000, 9999, 0, 9999, true, '9999/10000 lines covered'],
    'file counters miss an uncovered line' => [1, 1, 0, 1, true, 'uncovered lines: 7'],
    'a source file omitted by every worker' => [1, 1, 1, 1, false, 'Second.php: missing from the report'],
    'merged project counters disagree with the files' => [1, 1, 1, 0, true, 'project totals 0/1'],
    'a duplicate worker entry hides an uncovered line' => [9999, 9998, 0, 9999, true, 'duplicate file in the Clover report', true],
]);
