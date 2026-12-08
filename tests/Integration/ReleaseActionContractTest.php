<?php

use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

require_once __DIR__.'/../Support/ReleaseFixtures.php';

it('publishes the label-driven, docs-only reserved version exactly once using the pinned shared action', function () {
    $script = getenv('OA_RELEASE_SCRIPT');
    expect($script)->toBeString()->and(is_file((string) $script))->toBeTrue();

    $root = sys_get_temp_dir().'/release-action-'.bin2hex(random_bytes(6));
    $work = $root.'/work';
    mkdir($work, recursive: true);
    [$server, $state, $api] = fakeGitHub();

    try {
        runGit($work, 'init', '-q', '-b', 'main');
        runGit($work, 'config', 'user.email', 'ci@example.test');
        runGit($work, 'config', 'user.name', 'CI');
        runGit($work, 'commit', '-q', '--allow-empty', '-m', 'docs: initial');
        runGit($work, 'tag', 'v0.1.0');
        runGit($work, 'commit', '-q', '--allow-empty', '-m', 'docs: examples');
        $sha = runGit($work, 'rev-parse', 'HEAD');
        runGit($root, 'clone', '-q', '--bare', $work, $root.'/origin.git');
        runGit($work, 'remote', 'add', 'origin', $root.'/origin.git');
        runGit($work, 'fetch', '-q', 'origin');

        $env = [
            'GITHUB_SHA' => $sha,
            'RELEASE_TAG' => 'v0.2.0',
            'RELEASE_BRANCH' => 'main',
            'RELEASE_DRY_RUN' => 'false',
            'GH_TOKEN' => $api['GITHUB_TOKEN'],
            'GITHUB_REPOSITORY' => $api['GITHUB_REPOSITORY'],
            'GITHUB_API_URL' => $api['GITHUB_API_URL'],
            'GITHUB_OUTPUT' => $root.'/outputs',
            'GITHUB_STEP_SUMMARY' => $root.'/summary',
        ];
        (new Process(['bash', __DIR__.'/../../scripts/release/reserve.sh'], $work, $env))->mustRun();
        expect(runGit($root, '--git-dir', $root.'/origin.git', 'rev-parse', 'refs/tags/v0.2.0^{commit}'))->toBe($sha);

        $publish = fn () => (new Process(['python3', '-I', $script], $work, $env))->mustRun();
        $publish();
        $publish();

        $releases = json_decode(file_get_contents($state), true)['releases'];
        expect(array_keys($releases))->toBe(['v0.2.0'])
            ->and($releases['v0.2.0']['target_commitish'])->toBe($sha)
            ->and(file_get_contents($root.'/outputs'))->toContain('result=released', 'result=already-released');
    } finally {
        proc_terminate($server);
        (new Filesystem)->deleteDirectory($root);
        (new Filesystem)->delete($state);
    }
});
