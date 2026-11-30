<?php

/*
 * The coverage gate itself: it must reject what a rounded percentage would accept.
 */

function runVerifier(string $clover, string $source): array
{
    exec(sprintf('%s %s %s %s 2>&1', escapeshellarg(PHP_BINARY), escapeshellarg(dirname(__DIR__, 3).'/scripts/verify-coverage.php'), escapeshellarg($clover), escapeshellarg($source)), $output, $code);

    return [$code, implode("\n", $output)];
}

function cloverFixture(string $source, array $files, ?array $totals = null): string
{
    $xml = '<?xml version="1.0"?><coverage><project>';
    $statements = 0;
    $covered = 0;
    foreach ($files as $name => $lines) {
        $xml .= '<file name="'.$source.'/'.$name.'">';
        foreach ($lines as $num => $count) {
            $xml .= '<line num="'.$num.'" type="stmt" count="'.$count.'"/>';
        }
        $fileCovered = count(array_filter($lines));
        $xml .= '<metrics statements="'.count($lines).'" coveredstatements="'.$fileCovered.'"/></file>';
        $statements += count($lines);
        $covered += $fileCovered;
    }
    [$statements, $covered] = $totals ?? [$statements, $covered];
    $xml .= '<metrics statements="'.$statements.'" coveredstatements="'.$covered.'"/></project></coverage>';
    $path = tempnam(sys_get_temp_dir(), 'clover');
    file_put_contents($path, $xml);

    return $path;
}

beforeEach(function () {
    $this->source = sys_get_temp_dir().'/verify-src-'.uniqid();
    mkdir($this->source.'/Sub', recursive: true);
    file_put_contents($this->source.'/A.php', '<?php');
    file_put_contents($this->source.'/Sub/B.php', '<?php');
    $this->source = realpath($this->source);
});

it('accepts a report where every line of every file is covered', function () {
    [$code, $output] = runVerifier(cloverFixture($this->source, ['A.php' => [3 => 1, 4 => 2], 'Sub/B.php' => [5 => 1]]), $this->source);

    expect($code)->toBe(0)->and($output)->toContain('lines covered: 3/3');
});

it('rejects a single uncovered line out of a thousand', function () {
    $lines = array_fill(1, 999, 1) + [1000 => 0];
    [$code, $output] = runVerifier(cloverFixture($this->source, ['A.php' => $lines, 'Sub/B.php' => [1 => 1]]), $this->source);

    expect($code)->toBe(1)->and($output)->toContain('A.php: 999/1000 lines covered, uncovered lines: 1000');
});

it('rejects a source file missing from the report', function () {
    [$code, $output] = runVerifier(cloverFixture($this->source, ['A.php' => [1 => 1]]), $this->source);

    expect($code)->toBe(1)->and($output)->toContain('Sub/B.php: missing from the report');
});

it('rejects totals that do not match the files', function () {
    [$code, $output] = runVerifier(cloverFixture($this->source, ['A.php' => [1 => 1], 'Sub/B.php' => [1 => 1]], [3, 3]), $this->source);

    expect($code)->toBe(1)->and($output)->toContain('project totals 3/3 differ');
});

it('rejects a missing report', function () {
    [$code, $output] = runVerifier('/nonexistent/clover.xml', $this->source);

    expect($code)->toBe(1)->and($output)->toContain('Clover report not found');
});
