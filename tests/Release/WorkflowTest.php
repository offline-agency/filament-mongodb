<?php

/*
 * Structural guarantees of the workflows that actionlint does not check.
 */

use Symfony\Component\Yaml\Yaml;

function workflow(string $name): array
{
    return Yaml::parseFile(__DIR__."/../../.github/workflows/{$name}");
}

it('runs every step with bash -e -o pipefail, so a command piped into tee still fails the step', function (string $file) {
    expect(workflow($file)['defaults']['run']['shell'] ?? null)->toBe('bash');
})->with(fn () => array_map('basename', glob(__DIR__.'/../../.github/workflows/*.yml')));

it('publishes only a merged pull request, after CI on the merge commit, with write access in that job only', function () {
    $release = workflow('release.yml');

    expect($release['on'])->toBe(['pull_request' => ['types' => ['closed'], 'branches' => ['main']]])
        ->and($release)->not->toHaveKey('concurrency')
        ->and($release['permissions'])->toBe(['contents' => 'read'])
        ->and($release['jobs']['plan']['if'])->toBe('github.event.pull_request.merged == true')
        ->and($release['jobs']['plan']['steps'][0]['with']['ref'])->toBe('${{ github.event.pull_request.merge_commit_sha }}')
        ->and($release['jobs']['ci']['uses'])->toBe('./.github/workflows/ci.yml')
        ->and($release['jobs']['ci']['with']['ref'])->toBe('${{ needs.plan.outputs.sha }}')
        ->and($release['jobs']['publish']['needs'])->toBe(['plan', 'ci'])
        ->and($release['jobs']['publish']['if'])->toContain("needs.ci.result == 'success'")
        ->and($release['jobs']['publish']['permissions'])->toBe(['contents' => 'write']);

    foreach (['plan', 'ci'] as $job) {
        expect($release['jobs'][$job])->not->toHaveKey('permissions');
    }
    // pull request fields never interpolated into a shell line
    expect(file_get_contents(__DIR__.'/../../.github/workflows/release.yml'))->not->toMatch('/\$\{\{\s*github\.event\.pull_request\.(title|body|head)/');
});

it('makes the single required CI check depend on every job and fail unless all succeeded', function () {
    $ci = workflow('ci.yml');
    $jobs = array_diff(array_keys($ci['jobs']), ['ci-ok']);

    expect($ci['jobs']['ci-ok']['needs'])->toEqualCanonicalizing(array_values($jobs))
        ->and($ci['jobs']['ci-ok']['if'])->toBe('always()')
        ->and($ci['on'])->toHaveKeys(['pull_request', 'push', 'workflow_call'])
        ->and($ci['on']['push']['branches'])->toBe(['main']);
});
