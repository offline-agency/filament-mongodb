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

it('releases accepted merge commits in order, with write access only where needed', function () {
    $release = workflow('release.yml');
    $jobs = $release['jobs'];

    // The pinned public action only publishes a push to the default branch.
    expect($release['on']['push'])->toBe(['branches' => ['main']])
        ->and($release['on']['pull_request_target'])->toBe(['types' => ['closed'], 'branches' => ['main']])
        ->and($jobs['plan']['if'])->toContain('github.event.pull_request.merged == true')
        ->and($jobs['plan']['steps'][0]['run'])->toContain('if [ "$sha" = "$main_tip" ]; then sha=""; fi')
        ->and($release['on'])->not->toHaveKey('pull_request')
        ->and(array_keys($release['on']['workflow_dispatch']['inputs']))->toBe(['sha', 'supersede', 'dry_run'])
        ->and($release)->not->toHaveKey('concurrency')
        ->and($release['permissions'])->toBe(['contents' => 'read'])
        ->and($jobs['ci']['uses'])->toBe('./.github/workflows/ci.yml')
        ->and($jobs['ci']['with']['ref'])->toBe('${{ needs.plan.outputs.sha }}')
        ->and($jobs['record']['needs'])->toBe(['plan', 'ci'])
        ->and($jobs['record']['if'])->toContain('always()')
        ->and($jobs['record']['permissions'])->toBe(['contents' => 'read', 'statuses' => 'write'])
        ->and($jobs['publish']['needs'])->toBe(['plan', 'record'])
        // a dry run never replaces a pending publisher: its own group
        ->and($jobs['publish']['concurrency'])->toBe(['group' => "\${{ inputs.dry_run == true && 'release-dry-run' || 'release-publish' }}", 'cancel-in-progress' => false])
        ->and($jobs['ci']['if'])->toContain("needs.plan.outputs.supersede != 'true'")
        ->and($jobs['record']['steps'][2]['env']['RESULT'])->toBe("\${{ needs.plan.outputs.supersede == 'true' && 'superseded' || needs.ci.result }}")
        ->and($jobs['publish']['permissions'])->toBe(['contents' => 'write', 'pull-requests' => 'read', 'statuses' => 'read']);

    foreach (['plan', 'ci'] as $job) {
        expect($jobs[$job])->not->toHaveKey('permissions');
    }

    // never the pull request head: main, or the merge commit through CI
    foreach (['record', 'publish'] as $job) {
        expect($jobs[$job]['steps'][0]['uses'])->toBe('actions/checkout@v5')
            ->and($jobs[$job]['steps'][0]['with']['ref'])->toBe('main');
    }
    $steps = array_column($jobs['publish']['steps'], null, 'id');
    expect($steps['prepare']['run'])->toContain('--handoff-sha "$GITHUB_SHA"')
        ->and($steps['publish']['uses'])->toBe('offline-agency/conventional-release-action@ec74df5287edba2bd42e4a1f058948db4168bc2d')
        ->and($steps['publish']['if'])->toBe("steps.prepare.outputs.action_tag != ''");
    expect($jobs['publish']['steps'][0]['with']['fetch-depth'])->toBe(0)
        ->and(end($jobs['publish']['steps'])['run'])->toContain('reconcile --history .git --main origin/main');

    // pull request fields and inputs never interpolated into a shell line
    $text = file_get_contents(__DIR__.'/../../.github/workflows/release.yml');
    expect($text)->not->toMatch('/\$\{\{\s*github\.event\.pull_request\.(title|body|head)/')
        ->and($text)->not->toMatch('/run:[^\n]*\$\{\{/');
});

it('makes the single required CI check depend on every job and fail unless all succeeded', function () {
    $ci = workflow('ci.yml');
    $jobs = array_diff(array_keys($ci['jobs']), ['ci-ok']);

    expect($ci['jobs']['ci-ok']['needs'])->toEqualCanonicalizing(array_values($jobs))
        ->and($ci['jobs']['ci-ok']['if'])->toBe('always()')
        ->and($ci['on'])->toHaveKeys(['pull_request', 'push', 'workflow_call'])
        ->and($ci['on']['push']['branches'])->toBe(['main']);
});
