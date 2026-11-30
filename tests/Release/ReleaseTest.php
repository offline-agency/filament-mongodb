<?php

/*
 * The release script against temporary git repositories (no network, nothing published) and against a local fake
 * of the GitHub REST API for the HTTP adapter.
 */

const RELEASE_SCRIPT = __DIR__.'/../../scripts/release/release.php';

/**
 * @param  array<string, string>  $env
 * @return array{0: int, 1: string, 2: string}
 */
function runRelease(array $args, array $env = []): array
{
    $process = proc_open(array_merge([PHP_BINARY, RELEASE_SCRIPT], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env + getenv());
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);

    return [proc_close($process), $out, $err];
}

function runGit(string $dir, string ...$args): string
{
    $process = proc_open(array_merge(['git', '-C', $dir], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    if (proc_close($process) !== 0) {
        throw new RuntimeException("git {$args[0]}: {$err}");
    }

    return trim($out);
}

/**
 * A work repository with a few commits and its bare "origin" standing in for GitHub.
 *
 * @return array{remote: string, commits: list<string>}
 */
function tempRepository(int $commits = 4): array
{
    $root = sys_get_temp_dir().'/release-test-'.bin2hex(random_bytes(4));
    mkdir("{$root}/work", recursive: true);
    runGit("{$root}/work", 'init', '-q', '-b', 'main');
    runGit("{$root}/work", 'config', 'user.email', 'ci@example.test');
    runGit("{$root}/work", 'config', 'user.name', 'CI');
    $shas = [];
    for ($i = 1; $i <= $commits; $i++) {
        file_put_contents("{$root}/work/file.txt", (string) $i);
        runGit("{$root}/work", 'add', '.');
        runGit("{$root}/work", 'commit', '-q', '-m', "commit {$i}");
        $shas[] = runGit("{$root}/work", 'rev-parse', 'HEAD');
    }
    runGit($root, 'clone', '-q', '--bare', "{$root}/work", "{$root}/origin.git");

    return ['remote' => "{$root}/origin.git", 'commits' => $shas];
}

function prEvent(array $pullRequest, string $action = 'closed'): string
{
    $file = tempnam(sys_get_temp_dir(), 'event');
    file_put_contents($file, json_encode(['action' => $action, 'pull_request' => $pullRequest + [
        'number' => 7, 'title' => 'Title', 'body' => '', 'merged' => true, 'base' => ['ref' => 'main'],
        'merge_commit_sha' => str_repeat('a', 40), 'labels' => [],
    ]]));

    return $file;
}

function notesFile(string $text = "notes\n"): string
{
    $file = tempnam(sys_get_temp_dir(), 'notes');
    file_put_contents($file, $text);

    return $file;
}

function publishTo(array $repo, string $sha, string $bump = 'patch', array $env = []): array
{
    return runRelease(['publish', '--sha', $sha, '--bump', $bump, '--notes', notesFile()], ['RELEASE_GIT_REMOTE' => $repo['remote']] + $env);
}

function remoteTags(array $repo): array
{
    $out = runGit(dirname($repo['remote']), '--git-dir', $repo['remote'], 'for-each-ref', '--format=%(refname:strip=2)=%(objectname)', 'refs/tags');

    return $out === '' ? [] : array_column(array_map(fn ($l) => explode('=', $l), explode("\n", $out)), 1, 0);
}

function remoteReleases(array $repo): array
{
    return array_map(fn ($f) => basename($f, '.json'), glob($repo['remote'].'.releases/*.json') ?: []);
}

describe('plan', function () {
    it('releases a merged pull request into main with the merge commit', function () {
        [$code, $out] = runRelease(['plan', '--event', prEvent(['labels' => [['name' => 'release:minor'], ['name' => 'docs']]])]);

        expect($code)->toBe(0)->and($out)->toBe("release=true\nbump=minor\nsha=".str_repeat('a', 40)."\n");
    });

    it('skips a pull request closed without merge', function () {
        [$code, $out] = runRelease(['plan', '--event', prEvent(['merged' => false])]);

        expect($code)->toBe(0)->and($out)->toBe("release=false\nreason=not merged\n");
    });

    it('skips a pull request merged into another branch', function () {
        [$code, $out] = runRelease(['plan', '--event', prEvent(['base' => ['ref' => 'develop']])]);

        expect($code)->toBe(0)->and($out)->toBe("release=false\nreason=base branch is develop, not main\n");
    });

    it('defaults to patch and fails clearly on conflicting labels', function () {
        expect(runRelease(['plan', '--event', prEvent([])])[1])->toContain('bump=patch');

        [$code, , $err] = runRelease(['plan', '--event', prEvent(['labels' => [['name' => 'release:major'], ['name' => 'release:patch']]])]);
        expect($code)->toBe(1)->and($err)->toContain('::error::Conflicting release labels (release:major, release:patch): keep exactly one');
    });

    it('refuses an event that is not a pull request', function () {
        $file = tempnam(sys_get_temp_dir(), 'event');
        file_put_contents($file, '{"push": {}}');

        expect(runRelease(['plan', '--event', $file])[0])->toBe(1);
    });
});

describe('versions', function () {
    it('allocates v0.1.0 first, then bumps the highest version tag', function () {
        $repo = tempRepository();
        [$c1, $c2, $c3, $c4] = $repo['commits'];

        expect(publishTo($repo, $c1, 'major')[1])->toBe("tag=v0.1.0\n") // the first release is always v0.1.0
            ->and(publishTo($repo, $c2, 'patch')[1])->toBe("tag=v0.1.1\n")
            ->and(publishTo($repo, $c3, 'minor')[1])->toBe("tag=v0.2.0\n")
            ->and(publishTo($repo, $c4, 'major')[1])->toBe("tag=v1.0.0\n")
            ->and(remoteTags($repo))->toBe(['v0.1.0' => $c1, 'v0.1.1' => $c2, 'v0.2.0' => $c3, 'v1.0.0' => $c4])
            ->and(remoteReleases($repo))->toBe(['v0.1.0', 'v0.1.1', 'v0.2.0', 'v1.0.0']);
    });

    it('ignores tags that are not vMAJOR.MINOR.PATCH', function () {
        $repo = tempRepository();
        runGit(dirname($repo['remote']), '--git-dir', $repo['remote'], 'tag', 'v9.9', $repo['commits'][0]);
        runGit(dirname($repo['remote']), '--git-dir', $repo['remote'], 'tag', 'v1.2.3-rc1', $repo['commits'][0]);

        expect(publishTo($repo, $repo['commits'][1])[1])->toBe("tag=v0.1.0\n");
    });

    it('rejects an invalid sha', function () {
        [$code, , $err] = publishTo(tempRepository(), 'main');

        expect($code)->toBe(1)->and($err)->toContain('Invalid commit sha');
    });
});

describe('idempotency', function () {
    it('reruns after only the tag was created: reuses the tag, never moves it, creates the release', function () {
        $repo = tempRepository();
        $sha = $repo['commits'][0];

        [$code, , $err] = publishTo($repo, $sha, env: ['RELEASE_TEST_FAIL_RELEASE' => '1']);
        expect($code)->toBe(1)->and($err)->toContain('Simulated failure')
            ->and(remoteTags($repo))->toBe(['v0.1.0' => $sha])->and(remoteReleases($repo))->toBe([]);

        [$code, $out, $err] = publishTo($repo, $sha, 'major');
        expect($code)->toBe(0)->and($out)->toBe("tag=v0.1.0\n")->and($err)->toContain('already points at')
            ->and(remoteTags($repo))->toBe(['v0.1.0' => $sha])->and(remoteReleases($repo))->toBe(['v0.1.0']);
    });

    it('does nothing when the release is already present', function () {
        $repo = tempRepository();
        publishTo($repo, $repo['commits'][0]);
        $before = file_get_contents($repo['remote'].'.releases/v0.1.0.json');

        [$code, $out, $err] = publishTo($repo, $repo['commits'][0]);
        expect($code)->toBe(0)->and($out)->toBe("tag=v0.1.0\n")->and($err)->toContain('already present: nothing to do')
            ->and(file_get_contents($repo['remote'].'.releases/v0.1.0.json'))->toBe($before)
            ->and(remoteTags($repo))->toHaveCount(1);
    });
});

describe('assets', function () {
    it('uploads the manifest on a rerun when the first run created the release but failed the upload', function () {
        $repo = tempRepository();
        $sha = $repo['commits'][0];
        $asset = tempnam(sys_get_temp_dir(), 'manifest');
        file_put_contents($asset, '{"auto_sync_ref": "dev-develop#abc"}');
        $run = fn (array $env = []) => runRelease(['publish', '--sha', $sha, '--bump', 'patch', '--notes', notesFile(), '--asset', $asset], ['RELEASE_GIT_REMOTE' => $repo['remote']] + $env);

        [$code, , $err] = $run(['RELEASE_TEST_FAIL_ASSET' => '1']);
        expect($code)->toBe(1)->and($err)->toContain('Simulated failure while uploading');
        $release = json_decode(file_get_contents($repo['remote'].'.releases/v0.1.0.json'), true);
        expect($release['assets'])->toBe([]);

        [$code, , $err] = $run();
        expect($code)->toBe(0)->and($err)->toContain('uploaded to v0.1.0');
        $release = json_decode(file_get_contents($repo['remote'].'.releases/v0.1.0.json'), true);
        expect($release['assets'])->toBe([basename($asset) => '{"auto_sync_ref": "dev-develop#abc"}']);

        [, , $err] = $run();
        expect($err)->toContain('already present: nothing to do');
    });
});

describe('concurrency', function () {
    it('gives two close merges two versions when the other run takes the tag first', function () {
        $repo = tempRepository();
        [$first, $second] = $repo['commits'];

        // the run for $second reads no tag, then the run for $first creates v0.1.0 before $second does
        [$code, $out, $err] = publishTo($repo, $second, env: ['RELEASE_TEST_BEFORE_CREATE' => "v0.1.0={$first}"]);

        expect($code)->toBe(0)->and($out)->toBe("tag=v0.1.1\n")->and($err)->toContain("already taken by {$first}: retrying")
            ->and(remoteTags($repo))->toBe(['v0.1.0' => $first, 'v0.1.1' => $second]);
    });

    it('gives two merges released at the same moment two distinct tags', function () {
        $repo = tempRepository();
        [$first, $second] = $repo['commits'];

        $logs = [];
        $start = function (string $sha) use ($repo, &$logs) {
            $log = tempnam(sys_get_temp_dir(), 'publish');
            $logs[] = $log;

            return proc_open([PHP_BINARY, RELEASE_SCRIPT, 'publish', '--sha', $sha, '--bump', 'patch', '--notes', notesFile()], [1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']], $pipes, null, ['RELEASE_GIT_REMOTE' => $repo['remote']] + getenv());
        };
        $a = $start($first);
        $b = $start($second);

        expect([proc_close($a), proc_close($b)])->toBe([0, 0], implode("\n", array_map('file_get_contents', $logs)));
        $tags = remoteTags($repo);
        expect(array_keys($tags))->toBe(['v0.1.0', 'v0.1.1'])
            ->and(array_values($tags))->toEqualCanonicalizing([$first, $second])
            ->and(remoteReleases($repo))->toBe(['v0.1.0', 'v0.1.1']);
    });

    it('fails on an ambiguous conflict instead of guessing', function () {
        $repo = tempRepository();

        [$code, , $err] = publishTo($repo, $repo['commits'][0], env: ['RELEASE_TEST_AMBIGUOUS' => '1']);

        expect($code)->toBe(1)->and($err)->toContain('ambiguous state, nothing published')
            ->and(remoteTags($repo))->toBe([])->and(remoteReleases($repo))->toBe([]);
    });
});

describe('notes and manifest', function () {
    it('keeps the locked Auto Sync commit in the notes even when develop has moved', function () {
        $lock = tempnam(sys_get_temp_dir(), 'lock');
        file_put_contents($lock, json_encode(['packages' => [
            ['name' => 'filament/filament', 'version' => 'v5.12.1', 'source' => ['reference' => 'f1']],
        ], 'packages-dev' => [
            ['name' => 'offline-agency/laravel-mongo-auto-sync', 'version' => 'dev-develop', 'source' => ['reference' => '2f7ce7aed0d8ee152ac1e29fe2757b74f2ee3166']],
        ]]));
        $manifest = tempnam(sys_get_temp_dir(), 'manifest');
        $notes = tempnam(sys_get_temp_dir(), 'notes');

        expect(runRelease(['manifest', '--lock', $lock, '--out', $manifest])[0])->toBe(0);
        // develop advances after the lock was written: the manifest and the notes still name the tested commit
        $developHead = str_repeat('b', 40);
        expect(runRelease(['notes', '--event', prEvent(['title' => 'Add X', 'body' => "Body\n"]), '--manifest', $manifest, '--out', $notes], ['AUTO_SYNC_DEVELOP_HEAD' => $developHead])[0])->toBe(0);

        $data = json_decode(file_get_contents($manifest), true);
        expect($data['auto_sync_ref'])->toBe('dev-develop#2f7ce7aed0d8ee152ac1e29fe2757b74f2ee3166')
            ->and($data['packages']['filament/filament'])->toBe(['version' => 'v5.12.1', 'reference' => 'f1'])
            ->and(file_get_contents($notes))->toContain('`dev-develop#2f7ce7aed0d8ee152ac1e29fe2757b74f2ee3166`')
            ->and(file_get_contents($notes))->not->toContain($developHead);
    });

    it('writes pull request metadata as data, never as shell input', function () {
        $manifest = tempnam(sys_get_temp_dir(), 'manifest');
        file_put_contents($manifest, '{"auto_sync_ref": null}');
        $notes = tempnam(sys_get_temp_dir(), 'notes');
        $marker = sys_get_temp_dir().'/release-injection-'.bin2hex(random_bytes(4));
        $title = "\$(touch {$marker}) `touch {$marker}`\nsecond line";

        runRelease(['notes', '--event', prEvent(['title' => $title, 'body' => '${{ secrets.X }} $(id)']), '--manifest', $manifest, '--out', $notes]);

        expect(file_exists($marker))->toBeFalse()
            ->and(file_get_contents($notes))->toStartWith("## \$(touch {$marker}) `touch {$marker}` second line (#7)")
            ->and(file_get_contents($notes))->toContain('${{ secrets.X }} $(id)');
    });
});

/**
 * Starts the fake GitHub API (tests/Release/fake-github.php) on a free port.
 *
 * @return array{0: resource, 1: string, 2: array<string, string>}
 */
function fakeGitHub(string $race = '', array $env = []): array
{
    $state = tempnam(sys_get_temp_dir(), 'github');
    unlink($state);
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr((string) stream_socket_get_name($socket, false), strlen('127.0.0.1:'));
    fclose($socket);
    $server = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", __DIR__.'/fake-github.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, ['FAKE_GITHUB_STATE' => $state, 'FAKE_GITHUB_RACE' => $race] + $env + getenv());

    set_error_handler(fn () => true); // connection refused while the server starts
    try {
        for ($i = 0; $i < 100 && ($connection = stream_socket_client("tcp://127.0.0.1:{$port}", timeout: 0.1)) === false; $i++) {
            usleep(50_000);
        }
    } finally {
        restore_error_handler();
    }
    if (is_resource($connection ?? null)) {
        fclose($connection);
    }

    return [$server, $state, ['GITHUB_API_URL' => "http://127.0.0.1:{$port}", 'GITHUB_REPOSITORY' => 'acme/pkg', 'GITHUB_TOKEN' => 'test-token', 'RELEASE_GIT_REMOTE' => '']];
}

describe('GitHub API adapter', function () {
    beforeEach(function () {
        [$this->server, $this->state, $this->env] = fakeGitHub();
    });

    afterEach(fn () => proc_terminate($this->server));

    it('creates the tag, the release and its asset, then reruns as a no-op', function () {
        $sha = str_repeat('c', 40);
        $asset = tempnam(sys_get_temp_dir(), 'asset');
        file_put_contents($asset, '{"auto_sync_ref": "dev-develop#abc"}');
        $run = fn () => runRelease(['publish', '--sha', $sha, '--bump', 'minor', '--notes', notesFile('Release notes'), '--asset', $asset], $this->env);

        [$code, $out] = $run();
        $state = json_decode(file_get_contents($this->state), true);
        expect($code)->toBe(0)->and($out)->toBe("tag=v0.1.0\n")
            ->and($state['refs'])->toBe(['v0.1.0' => $sha])
            ->and($state['releases']['v0.1.0']['body'])->toBe('Release notes')
            ->and($state['assets']['v0.1.0'][basename($asset)])->toBe('{"auto_sync_ref": "dev-develop#abc"}');

        [$code, $out, $err] = $run();
        expect($code)->toBe(0)->and($out)->toBe("tag=v0.1.0\n")->and($err)->toContain('already present');
    });

    it('surfaces an API error', function () {
        [$code, , $err] = runRelease(['publish', '--sha', str_repeat('c', 40), '--bump', 'patch', '--notes', notesFile()], ['GITHUB_TOKEN' => 'wrong'] + $this->env);

        expect($code)->toBe(1)->and($err)->toContain('HTTP 401');
    });

    it('requires a repository and a token', function () {
        [$code, , $err] = runRelease(['publish', '--sha', str_repeat('c', 40), '--notes', notesFile()], ['GITHUB_TOKEN' => '', 'RELEASE_GIT_REMOTE' => '']);

        expect($code)->toBe(1)->and($err)->toContain('is not set');
    });
});

describe('GitHub API adapter after a failed upload', function () {
    beforeEach(function () {
        [$this->server, $this->state, $this->env] = fakeGitHub(env: ['FAKE_GITHUB_FAIL_UPLOAD' => '1']);
    });

    afterEach(fn () => proc_terminate($this->server));

    it('completes the release on the rerun', function () {
        $asset = tempnam(sys_get_temp_dir(), 'asset');
        file_put_contents($asset, '{}');
        $run = fn () => runRelease(['publish', '--sha', str_repeat('c', 40), '--bump', 'patch', '--notes', notesFile(), '--asset', $asset], $this->env);

        [$code, , $err] = $run();
        expect($code)->toBe(1)->and($err)->toContain('HTTP 502');

        [$code] = $run();
        $state = json_decode(file_get_contents($this->state), true);
        expect($code)->toBe(0)->and(array_keys($state['releases']))->toBe(['v0.1.0'])
            ->and($state['assets']['v0.1.0'])->toBe([basename($asset) => '{}']);
    });
});

describe('GitHub API adapter when a concurrent run uploads the asset first', function () {
    beforeEach(function () {
        [$this->server, $this->state, $this->env] = fakeGitHub(env: ['FAKE_GITHUB_UPLOAD_RACE' => '1']);
    });

    afterEach(fn () => proc_terminate($this->server));

    it('accepts the asset the other run uploaded and never replaces it', function () {
        $asset = tempnam(sys_get_temp_dir(), 'asset');
        file_put_contents($asset, '{}');

        [$code, , $err] = runRelease(['publish', '--sha', str_repeat('d', 40), '--bump', 'patch', '--notes', notesFile(), '--asset', $asset], $this->env);

        $state = json_decode(file_get_contents($this->state), true);
        expect($code)->toBe(0, $err)
            ->and($state['assets']['v0.1.0'])->toBe([basename($asset) => 'uploaded by the other run']);
    });
});

describe('GitHub API adapter under a race', function () {
    beforeEach(function () {
        [$this->server, $this->state, $this->env] = fakeGitHub('v0.1.0='.str_repeat('d', 40));
    });

    afterEach(fn () => proc_terminate($this->server));

    it('takes the next version when the API refuses an existing tag', function () {
        [$code, $out] = runRelease(['publish', '--sha', str_repeat('c', 40), '--bump', 'patch', '--notes', notesFile()], $this->env);

        expect($code)->toBe(0)->and($out)->toBe("tag=v0.1.1\n")
            ->and(json_decode(file_get_contents($this->state), true)['refs'])->toBe(['v0.1.0' => str_repeat('d', 40), 'v0.1.1' => str_repeat('c', 40)]);
    });
});
