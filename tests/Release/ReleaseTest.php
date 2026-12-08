<?php

/*
 * The release script against temporary git histories with real merge commits (no network, nothing published) and
 * against a local fake of the GitHub REST API for the HTTP adapter.
 */

require_once __DIR__.'/../Support/ReleaseFixtures.php';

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

function prEvent(array $pullRequest, string $action = 'closed'): string
{
    $file = tempnam(sys_get_temp_dir(), 'event');
    file_put_contents($file, json_encode(['action' => $action, 'pull_request' => $pullRequest + [
        'number' => 7, 'title' => 'Title', 'body' => '', 'merged' => true, 'base' => ['ref' => 'main'],
        'merge_commit_sha' => str_repeat('a', 40), 'labels' => [],
    ]]));

    return $file;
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

    it('releases a pull request from a fork like any other, by its merge commit', function () {
        [$code, $out] = runRelease(['plan', '--event', prEvent(['head' => ['sha' => str_repeat('f', 40), 'repo' => ['fork' => true, 'full_name' => 'someone/filament-mongodb']]])]);

        expect($code)->toBe(0)->and($out)->toBe("release=true\nbump=patch\nsha=".str_repeat('a', 40)."\n");
    });

    it('refuses an event that is not a pull request', function () {
        $file = tempnam(sys_get_temp_dir(), 'event');
        file_put_contents($file, '{"push": {}}');

        expect(runRelease(['plan', '--event', $file])[0])->toBe(1);
    });
});

/**
 * A temporary history: main with v0.1.0 released on its initial commit (the published anchor of this repository),
 * a work clone to merge pull requests in, and the bare "origin" standing in for GitHub.
 *
 * @return array{root: string, work: string, remote: string, base: string}
 */
function releaseHistory(bool $anchor = true): array
{
    $root = sys_get_temp_dir().'/release-test-'.bin2hex(random_bytes(4));
    mkdir("{$root}/work", recursive: true);
    $work = "{$root}/work";
    runGit($work, 'init', '-q', '-b', 'main');
    runGit($work, 'config', 'user.email', 'ci@example.test');
    runGit($work, 'config', 'user.name', 'CI');
    file_put_contents("{$work}/composer.lock", lockFor('initial'));
    runGit($work, 'add', '-f', '.');
    runGit($work, 'commit', '-q', '-m', 'initial');
    $base = runGit($work, 'rev-parse', 'HEAD');
    runGit($root, 'clone', '-q', '--bare', $work, "{$root}/origin.git");
    runGit($work, 'remote', 'add', 'origin', "{$root}/origin.git");
    $repo = ['root' => $root, 'work' => $work, 'remote' => "{$root}/origin.git", 'base' => $base];

    if ($anchor) {
        runGit($root, '--git-dir', $repo['remote'], 'update-ref', 'refs/tags/v0.1.0', $base);
        mkdir($repo['remote'].'.releases');
        file_put_contents($repo['remote'].'.releases/v0.1.0.json', json_encode(['tag' => 'v0.1.0', 'notes' => 'initial', 'assets' => ['manifest.json' => '{}']]));
    }

    return $repo;
}

function lockFor(string $marker): string
{
    return (string) json_encode(['packages' => [], 'packages-dev' => [
        ['name' => 'offline-agency/laravel-mongo-auto-sync', 'version' => 'dev-develop', 'source' => ['reference' => $marker]],
    ]]);
}

/**
 * A pull request: a branch with one commit, merged with a merge commit into $base (main by default) and pushed.
 * The pull request is registered with its merge commit, as GitHub reports it.
 *
 * @param  list<string>  $labels
 */
function mergePullRequest(array $repo, int $number, array $labels = [], string $base = 'main', bool $merge = true): ?string
{
    $work = $repo['work'];
    runGit($work, 'checkout', '-q', $base === 'main' ? 'main' : '-B', ...($base === 'main' ? [] : [$base, 'main']));
    runGit($work, 'checkout', '-q', '-b', "pr-{$number}");
    file_put_contents("{$work}/composer.lock", lockFor("pr-{$number}"));
    file_put_contents("{$work}/pr-{$number}.txt", (string) $number);
    runGit($work, 'add', '-f', '.');
    runGit($work, 'commit', '-q', '-m', "work of #{$number}");
    $head = runGit($work, 'rev-parse', 'HEAD');
    runGit($work, 'checkout', '-q', $base);

    $sha = null;
    if ($merge) {
        runGit($work, 'merge', '-q', '--no-ff', '-m', "Merge pull request #{$number}", "pr-{$number}");
        $sha = runGit($work, 'rev-parse', 'HEAD');
    }
    runGit($work, 'push', '-q', 'origin', $base, "pr-{$number}");

    $file = $repo['remote'].'.prs.json';
    $prs = is_file($file) ? json_decode(file_get_contents($file), true) : [];
    $prs[] = [
        'number' => $number, 'title' => "Change {$number}", 'body' => "Body of #{$number}",
        'labels' => array_map(fn (string $name) => ['name' => $name], $labels),
        'base' => ['ref' => $base], 'merged' => $merge, 'merge_commit_sha' => $sha, 'head' => ['sha' => $head],
    ];
    file_put_contents($file, json_encode($prs));

    return $sha;
}

function pushDirectly(array $repo, string $message): string
{
    file_put_contents($repo['work'].'/direct.txt', $message);
    runGit($repo['work'], 'checkout', '-q', 'main');
    runGit($repo['work'], 'add', '-f', '.');
    runGit($repo['work'], 'commit', '-q', '-m', $message);
    runGit($repo['work'], 'push', '-q', 'origin', 'main');

    return runGit($repo['work'], 'rev-parse', 'HEAD');
}

function recordCi(array $repo, string $sha, string $result = 'success'): array
{
    return runRelease(['record', '--sha', $sha, '--result', $result], ['RELEASE_GIT_REMOTE' => $repo['remote']]);
}

/**
 * @param  list<string>  $args
 * @param  array<string, string>  $env
 */
function reconcile(array $repo, array $args = [], array $env = []): array
{
    return runRelease(['reconcile', '--history', $repo['remote'], '--main', 'main', ...$args], ['RELEASE_GIT_REMOTE' => $repo['remote']] + $env);
}

function remoteTags(array $repo): array
{
    $out = runGit(dirname($repo['remote']), '--git-dir', $repo['remote'], 'for-each-ref', '--sort=version:refname', '--format=%(refname:strip=2)=%(objectname)', 'refs/tags');

    return $out === '' ? [] : array_column(array_map(fn ($l) => explode('=', $l), explode("\n", $out)), 1, 0);
}

/**
 * @return array<string, array{notes: string, assets: array<string, string>}>
 */
function remoteReleases(array $repo): array
{
    $releases = [];
    foreach (glob($repo['remote'].'.releases/*.json') ?: [] as $file) {
        $releases[basename($file, '.json')] = json_decode(file_get_contents($file), true);
    }
    uksort($releases, 'version_compare');

    return $releases;
}

function isAncestor(array $repo, string $ancestor, string $descendant): bool
{
    try {
        runGit(dirname($repo['remote']), '--git-dir', $repo['remote'], 'merge-base', '--is-ancestor', $ancestor, $descendant);

        return true;
    } catch (RuntimeException) {
        return false;
    }
}

describe('releases in merge order', function () {
    it('releases A, B, C in merge order although their CI finished C, B, A', function () {
        $repo = releaseHistory();
        $a = mergePullRequest($repo, 11, ['release:patch']);
        $b = mergePullRequest($repo, 12, ['release:patch']);
        $c = mergePullRequest($repo, 13, ['release:patch']);

        recordCi($repo, $c);
        [$code, $out, $err] = reconcile($repo);
        expect($code)->toBe(0)->and($out)->toBe("blocked=#11 {$a}: CI on the merge commit has not reported yet. This and every later merge wait: re-run the release workflow of that pull request (or run it with workflow_dispatch and this sha) once CI succeeds, or, if a later merge fixes it, run it with this sha and supersede.\n")
            ->and($err)->toContain('::warning::Release waiting: #11')
            ->and(remoteTags($repo))->toBe(['v0.1.0' => $repo['base']]);

        recordCi($repo, $b);
        expect(reconcile($repo)[1])->toStartWith("blocked=#11 {$a}")
            ->and(remoteTags($repo))->toHaveCount(1);

        recordCi($repo, $a);
        [$code, $out] = reconcile($repo);
        expect($code)->toBe(0)->and($out)->toBe("v0.1.1={$a} #11\nv0.1.2={$b} #12\nv0.1.3={$c} #13\n")
            ->and(remoteTags($repo))->toBe(['v0.1.0' => $repo['base'], 'v0.1.1' => $a, 'v0.1.2' => $b, 'v0.1.3' => $c])
            ->and(isAncestor($repo, $repo['base'], $a) && isAncestor($repo, $a, $b) && isAncestor($repo, $b, $c))->toBeTrue();

        $releases = remoteReleases($repo);
        expect(array_keys($releases))->toBe(['v0.1.0', 'v0.1.1', 'v0.1.2', 'v0.1.3']);
        foreach (['v0.1.1' => 11, 'v0.1.2' => 12, 'v0.1.3' => 13] as $tag => $number) {
            // one release per merge, its notes and the manifest of the lock at that exact merge commit
            expect($releases[$tag]['notes'])->toStartWith("## Change {$number} (#{$number})")
                ->and($releases[$tag]['notes'])->toContain("`dev-develop#pr-{$number}`")
                ->and(json_decode($releases[$tag]['assets']['manifest.json'], true)['auto_sync_ref'])->toBe("dev-develop#pr-{$number}");
        }
    });

    it('waits at a failed merge, says why, and resumes in order once its CI passes', function () {
        $repo = releaseHistory();
        $a = mergePullRequest($repo, 21);
        $b = mergePullRequest($repo, 22);
        $c = mergePullRequest($repo, 23);
        recordCi($repo, $a);
        recordCi($repo, $b, 'failure');
        recordCi($repo, $c);

        [, $out] = reconcile($repo);
        expect($out)->toBe("v0.1.1={$a} #21\nblocked=#22 {$b}: CI on the merge commit is failure. This and every later merge wait: re-run the release workflow of that pull request (or run it with workflow_dispatch and this sha) once CI succeeds, or, if a later merge fixes it, run it with this sha and supersede.\n")
            ->and(array_keys(remoteTags($repo)))->toBe(['v0.1.0', 'v0.1.1']);

        recordCi($repo, $b, 'cancelled');
        expect(reconcile($repo)[1])->toContain("blocked=#22 {$b}: CI on the merge commit is failure");

        recordCi($repo, $b); // the re-run passed
        expect(reconcile($repo)[1])->toBe("v0.1.2={$b} #22\nv0.1.3={$c} #23\n")
            ->and(remoteTags($repo))->toBe(['v0.1.0' => $repo['base'], 'v0.1.1' => $a, 'v0.1.2' => $b, 'v0.1.3' => $c]);
    });

    it('goes past a failed merge the maintainers supersede, without releasing it', function () {
        $repo = releaseHistory();
        $broken = mergePullRequest($repo, 81);
        $fix = mergePullRequest($repo, 82);
        recordCi($repo, $broken, 'failure');
        recordCi($repo, $fix);
        expect(reconcile($repo)[1])->toStartWith("blocked=#81 {$broken}");

        // workflow_dispatch with sha and supersede: no CI, the decision is recorded
        expect(recordCi($repo, $broken, 'superseded')[1])->toBe("recorded {$broken} error\n");
        [, $out, $err] = reconcile($repo);
        expect($out)->toBe("v0.1.1={$fix} #82\n")
            ->and($err)->toContain("#81 {$broken}: superseded by the maintainers, never released")
            ->and(remoteTags($repo))->not->toContain($broken);
    });

    it('derives the CI state from every recorded status, whatever order concurrent runs post in', function () {
        $repo = releaseHistory();
        [$a, $b, $c] = [mergePullRequest($repo, 91), mergePullRequest($repo, 92), mergePullRequest($repo, 93)];
        // a: the passing rerun posts first, the slow failed run after it
        recordCi($repo, $a);
        expect(recordCi($repo, $a, 'failure')[1])->toBe("recorded {$a} failure\n");
        // b: failure, then the passing rerun
        recordCi($repo, $b, 'failure');
        recordCi($repo, $b);
        // c: superseded, then an old run that passes: the maintainers' decision stands
        recordCi($repo, $c, 'superseded');
        recordCi($repo, $c);
        recordCi($repo, $c, 'failure');

        [, $out, $err] = reconcile($repo);
        expect($out)->toBe("v0.1.1={$a} #91\nv0.1.2={$b} #92\n")
            ->and($err)->toContain("#93 {$c}: superseded by the maintainers, never released");
    });

    it('applies each pull request label in turn and waits at conflicting labels', function () {
        $repo = releaseHistory();
        $a = mergePullRequest($repo, 31, ['release:minor']);
        $b = mergePullRequest($repo, 32);
        $c = mergePullRequest($repo, 33, ['release:major', 'docs']);
        $d = mergePullRequest($repo, 34, ['release:minor', 'release:patch']);
        foreach ([$a, $b, $c, $d] as $sha) {
            recordCi($repo, $sha);
        }

        [, $out] = reconcile($repo);
        expect($out)->toBe("v0.2.0={$a} #31\nv0.2.1={$b} #32\nv1.0.0={$c} #33\nblocked=#34 {$d}: Conflicting release labels (release:minor, release:patch): keep exactly one of release:major, release:minor, release:patch. Fix the labels, then re-run the release workflow.\n");
    });

    it('releases only merge commits of pull requests merged into main', function () {
        $repo = releaseHistory();
        $direct = pushDirectly($repo, 'direct push');
        $a = mergePullRequest($repo, 41);
        mergePullRequest($repo, 42, merge: false); // closed without merge
        $develop = mergePullRequest($repo, 43, base: 'develop');
        $b = mergePullRequest($repo, 44);
        foreach ([$direct, $a, $develop, $b] as $sha) {
            recordCi($repo, $sha);
        }

        [$code, $out, $err] = reconcile($repo);
        expect($code)->toBe(0)->and($out)->toBe("v0.1.1={$a} #41\nv0.1.2={$b} #44\n")
            ->and($err)->toContain("{$direct}: not the merge commit of a pull request merged into main, skipped")
            ->and(remoteTags($repo))->not->toContain($develop);
    });

    it('starts at v0.1.0 when nothing was released yet', function () {
        $repo = releaseHistory(anchor: false);
        runGit(dirname($repo['remote']), '--git-dir', $repo['remote'], 'tag', 'v9.9', $repo['base']); // not a version tag
        $a = mergePullRequest($repo, 51, ['release:major']);
        recordCi($repo, $a);

        expect(reconcile($repo)[1])->toBe("v0.1.0={$a} #51\n");
    });

    it('recovers a merge whose event was missed with a dispatch for its sha', function () {
        $repo = releaseHistory();
        $missed = mergePullRequest($repo, 71); // no CI recorded: the pull_request_target event never arrived
        $later = mergePullRequest($repo, 72);
        recordCi($repo, $later);

        [, $out] = reconcile($repo);
        expect($out)->toBe("blocked=#71 {$missed}: CI on the merge commit has not reported yet. This and every later merge wait: re-run the release workflow of that pull request (or run it with workflow_dispatch and this sha) once CI succeeds, or, if a later merge fixes it, run it with this sha and supersede.\n")
            ->and(remoteTags($repo))->toHaveCount(1);

        // workflow_dispatch with sha: CI runs on it, record, then reconcile
        recordCi($repo, $missed);
        expect(reconcile($repo)[1])->toBe("v0.1.1={$missed} #71\nv0.1.2={$later} #72\n");
    });

    it('lists what it would release without writing', function () {
        $repo = releaseHistory();
        $a = mergePullRequest($repo, 61);
        $b = mergePullRequest($repo, 62, ['release:minor']);
        recordCi($repo, $a);
        recordCi($repo, $b);

        expect(reconcile($repo, ['--dry-run'])[1])->toBe("v0.1.1={$a} #61 (dry run)\nv0.2.0={$b} #62 (dry run)\n")
            ->and(remoteTags($repo))->toHaveCount(1)
            ->and(remoteReleases($repo))->toHaveCount(1);

        reconcile($repo);
        expect(reconcile($repo, ['--dry-run'])[1])->toBe('');
    });
});

describe('reruns and duplicates', function () {
    it('treats a duplicate delivery as a no-op', function () {
        $repo = releaseHistory();
        $a = mergePullRequest($repo, 71);
        recordCi($repo, $a);
        recordCi($repo, $a);

        reconcile($repo);
        $before = remoteReleases($repo);
        [$code, $out, $err] = reconcile($repo);

        expect($code)->toBe(0)->and($out)->toBe('')->and($err)->toContain('last release in main: v0.1.1')
            ->and(remoteReleases($repo))->toBe($before)
            ->and(remoteTags($repo))->toHaveCount(2);
    });

    it('completes the same release after an interrupted publication', function () {
        $repo = releaseHistory();
        $a = mergePullRequest($repo, 81);
        $b = mergePullRequest($repo, 82);
        recordCi($repo, $a);
        recordCi($repo, $b);

        // the tag of A is created, its release is not
        [$code, , $err] = reconcile($repo, env: ['RELEASE_TEST_FAIL_RELEASE' => '1']);
        expect($code)->toBe(1)->and($err)->toContain('Simulated failure')
            ->and(remoteTags($repo))->toBe(['v0.1.0' => $repo['base'], 'v0.1.1' => $a])
            ->and(array_keys(remoteReleases($repo)))->toBe(['v0.1.0']);

        // the release of A is created, its manifest is not uploaded
        [$code, , $err] = reconcile($repo, ['--dry-run']);
        expect($err)->toContain('last release in main: v0.1.1');
        [$code, , $err] = runRelease(['reconcile', '--history', $repo['remote'], '--main', 'main'], ['RELEASE_GIT_REMOTE' => $repo['remote'], 'RELEASE_TEST_FAIL_ASSET' => '1']);
        expect($code)->toBe(1)->and(remoteReleases($repo)['v0.1.1']['assets'])->toBe([]);

        [$code, $out] = reconcile($repo);
        expect($code)->toBe(0)->and($out)->toBe("v0.1.2={$b} #82\n")
            ->and(remoteTags($repo))->toBe(['v0.1.0' => $repo['base'], 'v0.1.1' => $a, 'v0.1.2' => $b])
            ->and(remoteReleases($repo)['v0.1.1']['assets'])->toHaveKey('manifest.json')
            ->and(remoteReleases($repo)['v0.1.2']['assets'])->toHaveKey('manifest.json');
    });

    it('validates the record command', function () {
        $repo = releaseHistory();

        expect(recordCi($repo, 'main')[2])->toContain('Invalid commit sha')
            ->and(recordCi($repo, str_repeat('a', 40), 'maybe')[2])->toContain('Unknown CI result [maybe]')
            ->and(recordCi($repo, str_repeat('a', 40), 'skipped')[1])->toBe('recorded '.str_repeat('a', 40)." failure\n");
    });
});

describe('competing publishers', function () {
    it('gives each merge one version when two publishers run at the same moment', function () {
        $repo = releaseHistory();
        $shas = [];
        foreach ([91, 92, 93] as $number) {
            $shas[] = $sha = mergePullRequest($repo, $number);
            recordCi($repo, $sha);
        }

        $logs = [];
        $start = function () use ($repo, &$logs) {
            $logs[] = $log = tempnam(sys_get_temp_dir(), 'reconcile');

            return proc_open([PHP_BINARY, RELEASE_SCRIPT, 'reconcile', '--history', $repo['remote'], '--main', 'main'], [1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']], $pipes, null, ['RELEASE_GIT_REMOTE' => $repo['remote']] + getenv());
        };
        $first = $start();
        $second = $start();

        expect([proc_close($first), proc_close($second)])->toBe([0, 0], implode("\n", array_map('file_get_contents', $logs)))
            ->and(remoteTags($repo))->toBe(['v0.1.0' => $repo['base'], 'v0.1.1' => $shas[0], 'v0.1.2' => $shas[1], 'v0.1.3' => $shas[2]])
            ->and(array_keys(remoteReleases($repo)))->toBe(['v0.1.0', 'v0.1.1', 'v0.1.2', 'v0.1.3']);
    });

    it('reuses a tag a competing publisher created for the same merge', function () {
        $repo = releaseHistory();
        $a = mergePullRequest($repo, 101);
        recordCi($repo, $a);

        [$code, $out, $err] = reconcile($repo, env: ['RELEASE_TEST_BEFORE_CREATE' => "v0.1.1={$a}"]);

        expect($code)->toBe(0)->and($out)->toBe("v0.1.1={$a} #101\n")->and($err)->toContain('created concurrently')
            ->and(remoteTags($repo))->toHaveCount(2);
    });

    it('never gives a version to an ancestor of an already released commit', function () {
        $repo = releaseHistory();
        $a = mergePullRequest($repo, 111);
        $b = mergePullRequest($repo, 112);
        recordCi($repo, $a);
        recordCi($repo, $b);

        // between this run's read and its tag creation, another publisher released B as v0.1.1
        [$code, $out, $err] = reconcile($repo, env: ['RELEASE_TEST_BEFORE_CREATE' => "v0.1.1={$b}"]);

        expect($code)->toBe(0)->and($out)->toBe('')
            ->and($err)->toContain("tag v0.1.1 already taken by {$b}: a competing publisher advanced, walking again")
            ->and($err)->toContain('last release in main: v0.1.1')
            ->and(remoteTags($repo))->toBe(['v0.1.0' => $repo['base'], 'v0.1.1' => $b]);
    });

    it('fails on an ambiguous conflict instead of guessing', function () {
        $repo = releaseHistory();
        $a = mergePullRequest($repo, 121);
        recordCi($repo, $a);

        [$code, , $err] = reconcile($repo, env: ['RELEASE_TEST_AMBIGUOUS' => '1']);

        expect($code)->toBe(1)->and($err)->toContain('ambiguous state, nothing published')
            ->and(remoteTags($repo))->toHaveCount(1);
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
 * The fake API with the pull requests of a local history.
 */
function githubWithHistory(array $repo, array $env = []): array
{
    $pulls = tempnam(sys_get_temp_dir(), 'pulls');
    $prs = json_decode(file_get_contents($repo['remote'].'.prs.json'), true);
    file_put_contents($pulls, json_encode(array_map(fn ($pr) => $pr + ['merged_at' => $pr['merged'] ? '2026-11-30T10:00:00Z' : null, 'commits' => array_filter([$pr['merge_commit_sha'], $pr['head']['sha']])], $prs)));
    [$server, $state, $apiEnv] = fakeGitHub(env: ['FAKE_GITHUB_PULLS' => $pulls] + $env);

    return [$server, $state, $apiEnv];
}

/**
 * Appends commit statuses, oldest first, to the state of the fake API.
 *
 * @param  list<array<string, string>>  $statuses
 */
function seedStatuses(string $stateFile, string $sha, array $statuses): void
{
    $state = is_file($stateFile) ? json_decode(file_get_contents($stateFile), true) : [];
    $state['statuses'][$sha] = [...$state['statuses'][$sha] ?? [], ...$statuses];
    file_put_contents($stateFile, json_encode($state));
}

function ciStatus(string $state): array
{
    return ['state' => $state, 'context' => 'release/ci', 'description' => "seeded {$state}"];
}

/**
 * @return list<array<string, string>>
 */
function otherStatuses(int $count): array
{
    return array_map(fn (int $i) => ['state' => 'success', 'context' => "other/check-{$i}"], range(1, $count));
}

function reconcileWithApi(array $repo, array $env, array $args = []): array
{
    return runRelease(['reconcile', '--history', $repo['remote'], '--main', 'main', ...$args], $env);
}

describe('GitHub API adapter', function () {
    beforeEach(function () {
        $this->repo = releaseHistory(anchor: false);
        $this->a = mergePullRequest($this->repo, 7, ['release:minor']);
        $this->b = mergePullRequest($this->repo, 8);
        [$this->server, $this->state, $this->env] = githubWithHistory($this->repo);
    });

    afterEach(fn () => proc_terminate($this->server));

    it('records CI results as commit statuses and releases in merge order, then reruns as a no-op', function () {
        expect(runRelease(['record', '--sha', $this->b, '--result', 'success'], $this->env)[0])->toBe(0);
        expect(reconcileWithApi($this->repo, $this->env)[1])->toStartWith("blocked=#7 {$this->a}: CI on the merge commit has not reported yet");

        runRelease(['record', '--sha', $this->a, '--result', 'failure'], $this->env);
        expect(reconcileWithApi($this->repo, $this->env)[1])->toStartWith("blocked=#7 {$this->a}: CI on the merge commit is failure");

        runRelease(['record', '--sha', $this->a, '--result', 'success'], $this->env);
        [$code, $out] = reconcileWithApi($this->repo, $this->env);
        $state = json_decode(file_get_contents($this->state), true);

        expect($code)->toBe(0)->and($out)->toBe("v0.1.0={$this->a} #7\nv0.1.1={$this->b} #8\n")
            ->and($state['refs'])->toBe(['v0.1.0' => $this->a, 'v0.1.1' => $this->b])
            ->and($state['releases']['v0.1.0']['body'])->toStartWith('## Change 7 (#7)')
            ->and(json_decode($state['assets']['v0.1.1']['manifest.json'], true)['auto_sync_ref'])->toBe('dev-develop#pr-8')
            ->and(end($state['statuses'][$this->a]))->toBe(['state' => 'success', 'context' => 'release/ci', 'description' => 'CI on the merge commit: success']);

        [$code, $out, $err] = reconcileWithApi($this->repo, $this->env);
        expect($code)->toBe(0)->and($out)->toBe('')->and($err)->toContain('last release in main: v0.1.1');
    });

    it('stops at an unsuccessful PR lookup and releases both merges after recovery', function (int $failure) {
        seedStatuses($this->state, $this->a, [ciStatus('success')]);
        seedStatuses($this->state, $this->b, [ciStatus('success')]);
        $state = json_decode(file_get_contents($this->state), true);
        $state['failing_pull_pages'][$this->a][1] = $failure;
        file_put_contents($this->state, json_encode($state));

        [$code, , $error] = reconcileWithApi($this->repo, $this->env);
        $state = json_decode(file_get_contents($this->state), true);
        expect($code)->toBe(1)->and($error)->toContain("HTTP {$failure}")
            ->and($state['refs'])->toBe([])->and($state['releases'])->toBe([]);

        unset($state['failing_pull_pages']);
        file_put_contents($this->state, json_encode($state));
        expect(reconcileWithApi($this->repo, $this->env)[1])->toBe("v0.1.0={$this->a} #7\nv0.1.1={$this->b} #8\n")
            ->and(reconcileWithApi($this->repo, $this->env)[1])->toBe('');
    })->with([404, 422]);

    it('follows PR pagination before declaring an eligible commit to be a direct push', function () {
        runRelease(['record', '--sha', $this->a, '--result', 'success'], $this->env);
        $state = json_decode(file_get_contents($this->state), true);
        $unmerged = ['merge_commit_sha' => null, 'merged_at' => null, 'commits' => [$this->a]];
        $state['pulls'] = [...array_fill(0, 100, $unmerged), ...$state['pulls']];
        $state['failing_pull_pages'][$this->a][2] = 502;
        file_put_contents($this->state, json_encode($state));

        [$code, , $error] = reconcileWithApi($this->repo, $this->env);
        $state = json_decode(file_get_contents($this->state), true);
        expect($code)->toBe(1)->and($error)->toContain('(page 2) answered HTTP 502')->and($state['refs'])->toBe([]);
        unset($state['failing_pull_pages']);
        file_put_contents($this->state, json_encode($state));

        expect(reconcileWithApi($this->repo, $this->env)[1])->toStartWith("v0.1.0={$this->a} #7")
            ->and(json_decode(file_get_contents($this->state), true)['pull_pages_read'][$this->a])->toBe([1, 2, 1, 2]);
    });

    it('skips a direct push only after every page of its PR lookup answered 200 without its merge', function () {
        runRelease(['record', '--sha', $this->a, '--result', 'success'], $this->env);
        runRelease(['record', '--sha', $this->b, '--result', 'success'], $this->env);
        $state = json_decode(file_get_contents($this->state), true);
        // A is now a direct push: 101 pull requests contain it, none was merged as A
        $state['pulls'] = [
            ...array_fill(0, 101, ['merge_commit_sha' => null, 'merged_at' => null, 'commits' => [$this->a]]),
            ...array_values(array_filter($state['pulls'], fn (array $pr) => $pr['merge_commit_sha'] !== $this->a)),
        ];
        file_put_contents($this->state, json_encode($state));

        [$code, $out] = reconcileWithApi($this->repo, $this->env);
        $state = json_decode(file_get_contents($this->state), true);
        expect($code)->toBe(0)->and($out)->toBe("v0.1.0={$this->b} #8\n")
            ->and($state['pull_pages_read'][$this->a])->toBe([1, 2])
            ->and(array_keys($state['refs']))->toBe(['v0.1.0']);
    });

    it('only hands the current eligible PR to the action and resumes past its annotated tag', function () {
        seedStatuses($this->state, $this->b, [ciStatus('success')]);
        expect(reconcileWithApi($this->repo, $this->env, ['--handoff-sha', $this->b])[1])->toStartWith("blocked=#7 {$this->a}");

        seedStatuses($this->state, $this->a, [ciStatus('success')]);
        expect(reconcileWithApi($this->repo, $this->env, ['--handoff-sha', $this->b])[1])->toBe("v0.1.0={$this->a} #7\naction_tag=v0.1.1\n");
        $state = json_decode(file_get_contents($this->state), true);
        expect($state['refs'])->toBe(['v0.1.0' => $this->a]);

        $annotation = str_repeat('a', 40);
        $state['refs']['v0.1.1'] = $annotation;
        $state['annotations'][$annotation] = $this->b;
        $state['releases']['v0.1.1'] = ['id' => 17, 'body' => 'Generated release notes', 'upload_url' => $this->env['GITHUB_API_URL'].'/uploads/v0.1.1/assets{?name}'];
        file_put_contents($this->state, json_encode($state));

        expect(reconcileWithApi($this->repo, $this->env)[0])->toBe(0);
        $state = json_decode(file_get_contents($this->state), true);
        expect(array_keys($state['releases']))->toBe(['v0.1.0', 'v0.1.1'])
            ->and($state['releases']['v0.1.1']['body'])->toContain('## Change 8 (#8)', 'Generated release notes')
            ->and(json_decode($state['assets']['v0.1.1']['manifest.json'], true)['auto_sync_ref'])->toBe('dev-develop#pr-8');
        expect(reconcileWithApi($this->repo, $this->env)[1])->toBe('')
            ->and(json_decode(file_get_contents($this->state), true)['releases'])->toBe($state['releases']);
    });

    it('reads every release/ci status of a commit through the API, not only the newest', function () {
        // the passing run posted before the slow failed one; another context in between
        runRelease(['record', '--sha', $this->a, '--result', 'success'], $this->env);
        $state = json_decode(file_get_contents($this->state), true);
        $state['statuses'][$this->a][] = ['state' => 'failure', 'context' => 'other/check'];
        file_put_contents($this->state, json_encode($state));
        runRelease(['record', '--sha', $this->a, '--result', 'failure'], $this->env);

        expect(reconcileWithApi($this->repo, $this->env)[1])->toStartWith("v0.1.0={$this->a} #7\nblocked=#8");
    });

    it('reads an older supersede on the second page of statuses and releases the next merge in order', function () {
        // newest first: page 1 is the newer passing run and 99 other contexts, page 2 the maintainers' supersede
        seedStatuses($this->state, $this->a, [ciStatus('error'), ...otherStatuses(99), ciStatus('success')]);
        runRelease(['record', '--sha', $this->b, '--result', 'success'], $this->env);

        [$code, $out, $err] = reconcileWithApi($this->repo, $this->env);
        $state = json_decode(file_get_contents($this->state), true);

        expect($code)->toBe(0, $err)->and($out)->toBe("v0.1.0={$this->b} #8\n")
            ->and($err)->toContain("#7 {$this->a}: superseded by the maintainers, never released")
            ->and($state['refs'])->toBe(['v0.1.0' => $this->b])
            ->and(array_keys($state['releases']))->toBe(['v0.1.0'])
            ->and($state['status_pages_read'][$this->a])->toBe([1, 2]);

        // the rerun neither releases the superseded merge nor repeats the release of the next one
        [$code, $out] = reconcileWithApi($this->repo, $this->env);
        expect($code)->toBe(0)->and($out)->toBe('')
            ->and(json_decode(file_get_contents($this->state), true)['refs'])->toBe(['v0.1.0' => $this->b]);
    });

    it('finds a passing run that only a later page of statuses holds', function () {
        seedStatuses($this->state, $this->a, [ciStatus('success'), ...otherStatuses(150)]);

        [$code, $out, $err] = reconcileWithApi($this->repo, $this->env);

        expect($code)->toBe(0, $err)->and($out)->toStartWith("v0.1.0={$this->a} #7\nblocked=#8")
            ->and(json_decode(file_get_contents($this->state), true)['status_pages_read'][$this->a])->toBe([1, 2]);
    });

    it('waits at a merge whose statuses, over several pages, have no release/ci context', function () {
        seedStatuses($this->state, $this->a, otherStatuses(201));

        [$code, $out] = reconcileWithApi($this->repo, $this->env);

        expect($code)->toBe(0)->and($out)->toStartWith("blocked=#7 {$this->a}: CI on the merge commit has not reported yet")
            ->and(json_decode(file_get_contents($this->state), true)['refs'])->toBe([])
            ->and(json_decode(file_get_contents($this->state), true)['status_pages_read'][$this->a])->toBe([1, 2, 3]);
    });

    it('reads exactly 100 statuses in one page, the oldest included', function () {
        // the supersede is the 100th, the last status of the only page
        seedStatuses($this->state, $this->a, [ciStatus('error'), ...otherStatuses(98), ciStatus('success')]);
        runRelease(['record', '--sha', $this->b, '--result', 'success'], $this->env);

        [$code, $out, $err] = reconcileWithApi($this->repo, $this->env);

        expect($code)->toBe(0, $err)->and($out)->toBe("v0.1.0={$this->b} #8\n")
            ->and($err)->toContain("#7 {$this->a}: superseded by the maintainers")
            ->and(json_decode(file_get_contents($this->state), true)['status_pages_read'][$this->a])->toBe([1]);
    });

    it('publishes nothing at a merge whose later page of statuses fails, and completes on the retry', function () {
        seedStatuses($this->state, $this->a, [ciStatus('error'), ...otherStatuses(99), ciStatus('success')]);
        runRelease(['record', '--sha', $this->b, '--result', 'success'], $this->env);
        $state = json_decode(file_get_contents($this->state), true);
        file_put_contents($this->state, json_encode(['failing_status_pages' => [2]] + $state));

        [$code, $out, $err] = reconcileWithApi($this->repo, $this->env);
        $state = json_decode(file_get_contents($this->state), true);

        expect($code)->toBe(1)->and($out)->toBe('')
            ->and($err)->toContain("read the statuses of {$this->a} (page 2) answered HTTP 502")
            ->and($state['refs'] ?? [])->toBe([])
            ->and($state['releases'] ?? [])->toBe([]);

        unset($state['failing_status_pages']);
        file_put_contents($this->state, json_encode($state));

        [$code, $out, $err] = reconcileWithApi($this->repo, $this->env);
        expect($code)->toBe(0, $err)->and($out)->toBe("v0.1.0={$this->b} #8\n")
            ->and(json_decode(file_get_contents($this->state), true)['refs'])->toBe(['v0.1.0' => $this->b]);
    });

    it('skips a commit whose only pull request is not merged at that commit', function () {
        runRelease(['record', '--sha', $this->a, '--result', 'success'], $this->env);
        runRelease(['record', '--sha', $this->b, '--result', 'success'], $this->env);

        // the second parent of a merge commit is the head of #7: never released on its own
        [$code, $out, $err] = reconcileWithApi($this->repo, $this->env);
        expect($code)->toBe(0)->and($out)->toBe("v0.1.0={$this->a} #7\nv0.1.1={$this->b} #8\n")
            ->and($err)->toContain("{$this->repo['base']}: not the merge commit");
    });

    it('surfaces an API error', function () {
        [$code, , $err] = reconcileWithApi($this->repo, ['GITHUB_TOKEN' => 'wrong'] + $this->env);

        expect($code)->toBe(1)->and($err)->toContain('HTTP 401');
    });

    it('requires a repository and a token', function () {
        [$code, , $err] = runRelease(['record', '--sha', $this->a, '--result', 'success'], ['GITHUB_TOKEN' => '', 'RELEASE_GIT_REMOTE' => '']);

        expect($code)->toBe(1)->and($err)->toContain('is not set');
    });
});

describe('GitHub API adapter after a failed upload', function () {
    beforeEach(function () {
        $this->repo = releaseHistory();
        $this->a = mergePullRequest($this->repo, 9);
        [$this->server, $this->state, $this->env] = githubWithHistory($this->repo, ['FAKE_GITHUB_FAIL_UPLOAD' => '1']);
        // v0.1.0 is published, with its manifest
        file_put_contents($this->state, json_encode(['refs' => ['v0.1.0' => $this->repo['base']], 'releases' => ['v0.1.0' => ['tag_name' => 'v0.1.0', 'body' => 'initial']], 'assets' => ['v0.1.0' => ['manifest.json' => '{}']]]));
        runRelease(['record', '--sha', $this->a, '--result', 'success'], $this->env);
    });

    afterEach(fn () => proc_terminate($this->server));

    it('completes the same release on the rerun', function () {
        [$code, , $err] = reconcileWithApi($this->repo, $this->env);
        expect($code)->toBe(1)->and($err)->toContain('HTTP 502');

        $state = json_decode(file_get_contents($this->state), true);
        expect($state['refs'])->toBe(['v0.1.0' => $this->repo['base'], 'v0.1.1' => $this->a])
            ->and($state['assets'])->not->toHaveKey('v0.1.1');

        // the tag is now the last release: the rerun completes it from the tagged commit, without a new version
        [$code, $out, $err] = reconcileWithApi($this->repo, $this->env);
        $state = json_decode(file_get_contents($this->state), true);
        expect($code)->toBe(0, $err)->and($out)->toBe('')
            ->and($err)->toContain('asset manifest.json uploaded to v0.1.1')
            ->and(array_keys($state['refs']))->toBe(['v0.1.0', 'v0.1.1'])
            ->and(json_decode($state['assets']['v0.1.1']['manifest.json'], true)['auto_sync_ref'])->toBe('dev-develop#pr-9');
    });
});

describe('GitHub API adapter when a concurrent run uploads the asset first', function () {
    beforeEach(function () {
        $this->repo = releaseHistory(anchor: false);
        $this->a = mergePullRequest($this->repo, 10);
        [$this->server, $this->state, $this->env] = githubWithHistory($this->repo, ['FAKE_GITHUB_UPLOAD_RACE' => '1']);
        runRelease(['record', '--sha', $this->a, '--result', 'success'], $this->env);
    });

    afterEach(fn () => proc_terminate($this->server));

    it('accepts the asset the other run uploaded and never replaces it', function () {
        [$code, , $err] = reconcileWithApi($this->repo, $this->env);

        $state = json_decode(file_get_contents($this->state), true);
        expect($code)->toBe(0, $err)
            ->and($state['assets']['v0.1.0'])->toBe(['manifest.json' => 'uploaded by the other run']);
    });
});

describe('GitHub API adapter under a race', function () {
    beforeEach(function () {
        $this->repo = releaseHistory(anchor: false);
        $this->a = mergePullRequest($this->repo, 12);
        [$this->server, $this->state, $this->env] = githubWithHistory($this->repo);
        runRelease(['record', '--sha', $this->a, '--result', 'success'], $this->env);
        // a competing publisher creates the same tag for the same merge first
        $state = json_decode(file_get_contents($this->state), true);
        proc_terminate($this->server);
        [$this->server, $this->state, $this->env] = githubWithHistory($this->repo, ['FAKE_GITHUB_RACE' => "v0.1.0={$this->a}"]);
        file_put_contents($this->state, json_encode($state));
    });

    afterEach(fn () => proc_terminate($this->server));

    it('reuses the tag when the API refuses it for the same commit', function () {
        [$code, $out, $err] = reconcileWithApi($this->repo, $this->env);

        expect($code)->toBe(0, $err)->and($out)->toBe("v0.1.0={$this->a} #12\n")
            ->and(json_decode(file_get_contents($this->state), true)['refs'])->toBe(['v0.1.0' => $this->a]);
    });
});
