<?php

/*
 * Release automation for merged pull requests (used by .github/workflows/release.yml).
 *
 *   php scripts/release/release.php plan      --event <event.json>                      -> key=value lines (GITHUB_OUTPUT)
 *   php scripts/release/release.php record    --sha <merge commit> --result <CI result|superseded> -> commit status release/ci
 *   php scripts/release/release.php reconcile [--history .git] [--main origin/main] [--dry-run]
 *   php scripts/release/release.php manifest  --lock composer.lock --out manifest.json
 *   php scripts/release/release.php notes     --event <event.json> --manifest manifest.json --out notes.md
 *
 * One SemVer tag and one GitHub release per eligible merged pull request, on its exact merge commit, after CI
 * succeeded on that commit, in the order of the merges into main:
 *
 * - record: the release workflow stores the CI result of a merge commit as its `release/ci` commit status (a
 *   rerun that passes overrides a failure; a failure never overrides a success, whatever the order of the posts). `superseded` (state error) is a
 *   maintainer's decision that a failed merge, fixed by a later one, is never released: the walk goes past it;
 * - reconcile: walks main's first-parent history after the last released commit (the highest version tag in that
 *   history; v0.1.0 for this repository). Each merge commit of a pull request merged into main is released in turn
 *   with the next version for its label; the walk stops at the first one whose CI has not succeeded, and reports
 *   why. Commits that are not the merge commit of such a pull request are skipped. Queue arrival order never
 *   decides: a run for a later merge releases the earlier ones first, or waits for them.
 *
 * Version rule: tags are vMAJOR.MINOR.PATCH, the first release is v0.1.0. Otherwise the highest version tag is
 * bumped by the single release:major / release:minor / release:patch label of the pull request (patch when there
 * is none). Two different release labels block the walk with an explicit reason.
 *
 * Safety: a tag is created once and never moved. Creation is atomic (the remote refuses an existing ref); after a
 * refusal the state is read again: same commit -> already done; another commit -> a competing publisher advanced,
 * the walk restarts from the new last release (bounded retries); missing -> ambiguous, the run fails. A commit
 * that is an ancestor of an already released commit is never released. A tagged commit whose release or asset is
 * missing is completed.
 *
 * Remote: GitHub REST API (GITHUB_REPOSITORY, GITHUB_TOKEN, GITHUB_API_URL), or a local bare repository for tests
 * (RELEASE_GIT_REMOTE=<path>; releases, pull requests and statuses kept as JSON files next to it).
 */

namespace OfflineAgency\FilamentMongoDB\Release;

use RuntimeException;

const MAX_ATTEMPTS = 5;

const MAX_API_PAGES = 100;
const LABELS = ['release:major' => 'major', 'release:minor' => 'minor', 'release:patch' => 'patch'];

final class ReleaseError extends RuntimeException {}

interface Remote
{
    /** @return array<string, string> tag name => commit sha */
    public function tags(): array;

    /** Atomic: true when created, false when the tag already exists. */
    public function createTag(string $tag, string $sha): bool;

    public function tagSha(string $tag): ?string;

    /** The names of the release's assets, or null when the release does not exist. */
    public function releaseAssets(string $tag): ?array;

    public function ensureRelease(string $tag, string $notes): void;

    public function uploadAsset(string $tag, string $path): void;

    /**
     * The pull request whose merge commit is $sha, if any.
     *
     * @return array<string, mixed>|null
     */
    public function pullRequestFor(string $sha): ?array;

    /** The effective release/ci state of a commit, from every status ever recorded for it (see effectiveState()). */
    public function ciState(string $sha): ?string;

    public function recordCi(string $sha, string $state, string $description): void;
}

const CI_CONTEXT = 'release/ci';

/**
 * Statuses are records, never updated in place, and two record jobs can post in any order. The effective state is
 * therefore derived from all of them, not from the newest: a maintainer's supersede (error) wins, then any success
 * (a passing run is final), then the newest state.
 *
 * @param  list<string>  $states  newest first
 */
function effectiveState(array $states): ?string
{
    foreach (['error', 'success'] as $final) {
        if (in_array($final, $states, true)) {
            return $final;
        }
    }

    return $states[0] ?? null;
}

final class Version
{
    /**
     * @param  list<string>  $labels
     */
    public static function bump(array $labels): string
    {
        $bumps = array_values(array_unique(array_map(fn ($l) => LABELS[$l], array_values(array_intersect($labels, array_keys(LABELS))))));

        if (count($bumps) > 1) {
            $found = implode(', ', array_values(array_intersect(array_keys(LABELS), $labels)));
            throw new ReleaseError("Conflicting release labels ({$found}): keep exactly one of release:major, release:minor, release:patch.");
        }

        return $bumps[0] ?? 'patch';
    }

    public static function isVersion(string $tag): bool
    {
        return (bool) preg_match('/^v(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)$/', $tag);
    }

    /**
     * @return array{0: int, 1: int, 2: int}
     */
    public static function parse(string $tag): array
    {
        preg_match('/^v(\d+)\.(\d+)\.(\d+)$/', $tag, $m);

        return [(int) ($m[1] ?? 0), (int) ($m[2] ?? 0), (int) ($m[3] ?? 0)];
    }

    /**
     * @param  list<string>  $tags
     */
    public static function next(array $tags, string $bump): string
    {
        $versions = [];
        foreach ($tags as $tag) {
            if (self::isVersion($tag) && preg_match('/^v(\d+)\.(\d+)\.(\d+)$/', $tag, $m)) {
                $versions[] = [(int) $m[1], (int) $m[2], (int) $m[3]];
            }
        }

        if ($versions === []) {
            return 'v0.1.0';
        }

        usort($versions, fn ($a, $b) => $b <=> $a);
        [$major, $minor, $patch] = $versions[0];

        return match ($bump) {
            'major' => 'v'.($major + 1).'.0.0',
            'minor' => "v{$major}.".($minor + 1).'.0',
            'patch' => "v{$major}.{$minor}.".($patch + 1),
            default => throw new ReleaseError("Unknown bump [{$bump}]."),
        };
    }
}

/**
 * The local git history of main (full history: a shallow clone cannot prove ancestry).
 */
final class History
{
    public function __construct(private readonly string $gitDir, private readonly string $main) {}

    /**
     * main's first-parent commits after $after (all of them when null), oldest first.
     *
     * @return list<string>
     */
    public function mergesAfter(?string $after): array
    {
        $range = $after === null ? $this->main : "{$after}..{$this->main}";

        return array_values(array_filter(explode("\n", $this->git(['rev-list', '--first-parent', '--reverse', $range]))));
    }

    public function isAncestor(string $ancestor, string $descendant): bool
    {
        return $this->git(['merge-base', '--is-ancestor', $ancestor, $descendant], allowFailure: true) !== null;
    }

    public function contains(string $sha): bool
    {
        return $this->git(['cat-file', '-e', "{$sha}^{commit}"], allowFailure: true) !== null && $this->isAncestor($sha, $this->main);
    }

    public function show(string $sha, string $path): ?string
    {
        return $this->git(['show', "{$sha}:{$path}"], allowFailure: true);
    }

    /**
     * @param  list<string>  $args
     */
    private function git(array $args, bool $allowFailure = false): ?string
    {
        return run(array_merge(['git', '--git-dir', $this->gitDir], $args), $allowFailure);
    }
}

final class Releaser
{
    /** @var list<string> */
    public array $log = [];

    /** @var list<string> released or completed: "tag=sha #pr" */
    public array $released = [];

    public ?string $blocked = null;

    public ?string $actionTag = null;

    public function __construct(private readonly Remote $remote, private readonly History $history) {}

    public function reconcile(bool $dryRun = false, ?string $pushSha = null): void
    {
        for ($attempt = 1; $attempt <= MAX_ATTEMPTS; $attempt++) {
            if ($this->walk($dryRun, $pushSha)) {
                return;
            }
        }

        throw new ReleaseError('No version could be allocated after '.MAX_ATTEMPTS.' attempts: too many concurrent releases.');
    }

    /**
     * @return bool false when a competing publisher changed the tags: walk again from the new state
     */
    private function walk(bool $dryRun, ?string $pushSha): bool
    {
        $this->released = [];
        $this->actionTag = null;
        $this->blocked = null;
        $tags = array_filter($this->remote->tags(), Version::isVersion(...), ARRAY_FILTER_USE_KEY);
        $anchor = $this->lastReleased($tags);
        $this->log[] = $anchor === null ? 'no release in main yet' : "last release in main: {$anchor} ({$tags[$anchor]})";

        if ($anchor !== null && ! $dryRun) {
            // a run that created this tag may have stopped before its release or asset
            $this->complete($anchor, $tags[$anchor], fn () => $this->remote->pullRequestFor($tags[$anchor]));
        }

        foreach ($this->history->mergesAfter($anchor === null ? null : $tags[$anchor]) as $sha) {
            $tag = array_search($sha, $tags, true);
            $pr = $this->remote->pullRequestFor($sha);

            if ($tag !== false) {
                // released by a run that stopped before its release or asset was complete
                $dryRun || $this->complete($tag, $sha, fn () => $pr);

                continue;
            }

            if ($pr === null || ($pr['merged'] ?? false) !== true || ($pr['base']['ref'] ?? null) !== 'main' || ($pr['merge_commit_sha'] ?? null) !== $sha) {
                $this->log[] = "{$sha}: not the merge commit of a pull request merged into main, skipped";

                continue;
            }

            $number = (int) ($pr['number'] ?? 0);
            $state = $this->remote->ciState($sha);
            if ($state === 'error') {
                $this->log[] = "#{$number} {$sha}: superseded by the maintainers, never released";

                continue;
            }
            if ($state !== 'success') {
                $this->blocked = "#{$number} {$sha}: CI on the merge commit ".($state === null ? 'has not reported yet' : "is {$state}")
                    .'. This and every later merge wait: re-run the release workflow of that pull request (or run it with workflow_dispatch and this sha) once CI succeeds, or, if a later merge fixes it, run it with this sha and supersede.';

                return true;
            }

            try {
                $bump = Version::bump(array_map(fn ($l) => (string) ($l['name'] ?? $l), $pr['labels'] ?? []));
            } catch (ReleaseError $error) {
                $this->blocked = "#{$number} {$sha}: ".$error->getMessage().' Fix the labels, then re-run the release workflow.';

                return true;
            }

            $tag = Version::next(array_keys($tags), $bump);

            if ($dryRun) {
                $this->released[] = "{$tag}={$sha} #{$number} (dry run)";
                $tags[$tag] = $sha;

                continue;
            }

            if ($sha === $pushSha) {
                // The public action can only publish github.sha on a push. Let it complete this
                // eligible merge before reconciling later SHAs, under the same publisher lock.
                $this->actionTag = $tag;

                return true;
            }

            if (! $this->remote->createTag($tag, $sha)) {
                $current = $this->remote->tagSha($tag);
                if ($current === null) {
                    throw new ReleaseError("Creating {$tag} was refused but the tag cannot be read back: ambiguous state, nothing published.");
                }
                if ($current !== $sha) {
                    $this->log[] = "tag {$tag} already taken by {$current}: a competing publisher advanced, walking again";

                    return false;
                }
                $this->log[] = "tag {$tag} created concurrently at {$sha}: reused";
            } else {
                $this->log[] = "tag {$tag} created at {$sha} for #{$number} ({$bump})";
            }

            $tags[$tag] = $sha;
            $this->complete($tag, $sha, fn () => $pr);
            $this->released[] = "{$tag}={$sha} #{$number}";
        }

        return true;
    }

    /**
     * The highest version tag whose commit is in main's history. A commit before it is never released.
     *
     * @param  array<string, string>  $tags
     */
    private function lastReleased(array $tags): ?string
    {
        uksort($tags, fn (string $a, string $b) => Version::parse($b) <=> Version::parse($a));

        foreach ($tags as $tag => $sha) {
            if ($this->history->contains($sha)) {
                return $tag;
            }
        }

        return null;
    }

    /**
     * Creates the release of a tag and uploads its missing manifest; an existing release or asset is kept.
     *
     * @param  callable(): (array<string, mixed>|null)  $pr
     */
    private function complete(string $tag, string $sha, callable $pr): void
    {
        $present = $this->remote->releaseAssets($tag);
        if ($present !== null && in_array('manifest.json', $present, true)) {
            return;
        }

        $manifest = manifestFromLock($this->history->show($sha, 'composer.lock'), "composer.lock at {$sha}");
        $asset = sys_get_temp_dir().'/release-'.bin2hex(random_bytes(6)).'/manifest.json';
        @mkdir(dirname($asset), recursive: true);
        file_put_contents($asset, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        $this->remote->ensureRelease($tag, notes($pr() ?? ['title' => $tag, 'number' => '?', 'body' => ''], $manifest));

        // Another publisher may have uploaded the asset while the release was being completed.
        if (! in_array('manifest.json', $this->remote->releaseAssets($tag) ?? [], true)) {
            $this->remote->uploadAsset($tag, $asset);
            $this->log[] = "asset manifest.json uploaded to {$tag}";
        }
    }
}

/**
 * @param  list<string>  $command
 */
function run(array $command, bool $allowFailure = false): ?string
{
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    $code = proc_close($process);

    if ($code !== 0) {
        if ($allowFailure) {
            return null;
        }
        throw new ReleaseError(implode(' ', $command).": {$err}");
    }

    return (string) $out;
}

/**
 * A local bare repository standing in for GitHub in tests: tags are git refs, created atomically with
 * `git update-ref <ref> <sha> ""` (refused when the ref exists); releases are JSON files.
 */
final class GitRemote implements Remote
{
    public function __construct(private readonly string $repository, private readonly string $releases) {}

    public function tags(): array
    {
        $out = $this->git(['for-each-ref', '--format=%(refname:strip=2) %(objectname)', 'refs/tags']);
        $tags = [];
        foreach (array_filter(explode("\n", $out)) as $line) {
            [$name, $sha] = explode(' ', $line);
            $tags[$name] = $sha;
        }

        return $tags;
    }

    public function createTag(string $tag, string $sha): bool
    {
        if (($hook = getenv('RELEASE_TEST_BEFORE_CREATE')) !== false && $hook !== '') {
            // test hook: another run takes the tag between the read and the creation
            [$hookTag, $hookSha] = explode('=', $hook);
            putenv('RELEASE_TEST_BEFORE_CREATE');
            if ($hookTag === $tag) {
                $this->git(['update-ref', "refs/tags/{$hookTag}", $hookSha, '']);
            }
        }

        if (getenv('RELEASE_TEST_AMBIGUOUS') === '1') {
            return false; // the remote refuses but nothing is there
        }

        return $this->git(['update-ref', "refs/tags/{$tag}", $sha, ''], allowFailure: true) !== null;
    }

    public function tagSha(string $tag): ?string
    {
        $sha = $this->git(['rev-parse', '--verify', '--quiet', "refs/tags/{$tag}"], allowFailure: true);

        return $sha === null ? null : trim($sha);
    }

    public function releaseAssets(string $tag): ?array
    {
        $file = "{$this->releases}/{$tag}.json";

        return is_file($file) ? array_keys(json_decode((string) file_get_contents($file), true)['assets']) : null;
    }

    public function ensureRelease(string $tag, string $notes): void
    {
        if (getenv('RELEASE_TEST_FAIL_RELEASE') === '1') {
            throw new ReleaseError('Simulated failure while creating the release.');
        }

        @mkdir($this->releases, recursive: true);
        $temporary = $this->temporaryRelease($tag, ['tag' => $tag, 'notes' => $notes, 'assets' => new \stdClass]);
        // atomic and complete: link() fails when the release exists, and a reader never sees a partial file
        @link($temporary, "{$this->releases}/{$tag}.json");
        unlink($temporary);
    }

    public function uploadAsset(string $tag, string $path): void
    {
        if (getenv('RELEASE_TEST_FAIL_ASSET') === '1') {
            throw new ReleaseError('Simulated failure while uploading '.basename($path).'.');
        }

        $file = "{$this->releases}/{$tag}.json";
        $release = json_decode((string) file_get_contents($file), true);
        $release['assets'][basename($path)] = file_get_contents($path);
        // replaced atomically: a concurrent reader sees the release before or after the upload
        rename($this->temporaryRelease($tag, $release), $file);
    }

    /** @param array<string, mixed> $release */
    private function temporaryRelease(string $tag, array $release): string
    {
        $temporary = "{$this->releases}/.{$tag}.".bin2hex(random_bytes(6)).'.json';
        file_put_contents($temporary, (string) json_encode($release, JSON_PRETTY_PRINT));

        return $temporary;
    }

    public function pullRequestFor(string $sha): ?array
    {
        foreach ($this->json('prs') as $pr) {
            if (($pr['merge_commit_sha'] ?? null) === $sha) {
                return $pr;
            }
        }

        return null;
    }

    public function ciState(string $sha): ?string
    {
        return effectiveState(array_reverse((array) ($this->json('statuses')[$sha] ?? [])));
    }

    public function recordCi(string $sha, string $state, string $description): void
    {
        // appended, as GitHub keeps every status
        $statuses = $this->json('statuses');
        $statuses[$sha] = [...(array) ($statuses[$sha] ?? []), $state];
        file_put_contents("{$this->repository}.statuses.json", json_encode($statuses, JSON_PRETTY_PRINT));
    }

    /**
     * @return array<mixed>
     */
    private function json(string $name): array
    {
        $file = "{$this->repository}.{$name}.json";

        return is_file($file) ? (array) json_decode((string) file_get_contents($file), true) : [];
    }

    /**
     * @param  list<string>  $args
     */
    private function git(array $args, bool $allowFailure = false): ?string
    {
        return run(array_merge(['git', '--git-dir', $this->repository], $args), $allowFailure);
    }
}

final class GitHubRemote implements Remote
{
    public function __construct(private readonly string $api, private readonly string $repository, private readonly string $token) {}

    public function tags(): array
    {
        // The tags endpoint returns the peeled commit SHA for both annotated and lightweight tags.
        $tags = [];
        foreach ($this->pages("/repos/{$this->repository}/tags?per_page=100", 'tags') as $tag) {
            $tags[$tag['name']] = $tag['commit']['sha'];
        }

        return $tags;
    }

    public function createTag(string $tag, string $sha): bool
    {
        [$status] = $this->request('POST', "/repos/{$this->repository}/git/refs", ['ref' => "refs/tags/{$tag}", 'sha' => $sha]);
        if ($status === 201) {
            return true;
        }
        $this->expect($status, [422], "create tag {$tag}");

        return false;
    }

    public function tagSha(string $tag): ?string
    {
        [$status, $ref] = $this->request('GET', "/repos/{$this->repository}/git/ref/tags/{$tag}");
        if ($status === 404) {
            return null;
        }
        $this->expect($status, [200], "read tag {$tag}");

        $object = $ref['object'];
        while ($object['type'] === 'tag') {
            [$status, $annotation] = $this->request('GET', "/repos/{$this->repository}/git/tags/{$object['sha']}");
            $this->expect($status, [200], "peel tag {$tag}");
            $object = $annotation['object'];
        }
        if ($object['type'] !== 'commit') {
            throw new ReleaseError("Tag {$tag} does not identify a commit.");
        }

        return $object['sha'];
    }

    /** @return array<string, mixed>|null */
    private function release(string $tag): ?array
    {
        [$status, $release] = $this->request('GET', "/repos/{$this->repository}/releases/tags/{$tag}");
        $this->expect($status, [200, 404], "read release {$tag}");

        return $status === 200 ? $release : null;
    }

    public function releaseAssets(string $tag): ?array
    {
        $release = $this->release($tag);

        return $release === null ? null : array_column($release['assets'] ?? [], 'name');
    }

    public function ensureRelease(string $tag, string $notes): void
    {
        $release = $this->release($tag);
        if ($release === null) {
            [$status] = $this->request('POST', "/repos/{$this->repository}/releases", ['tag_name' => $tag, 'name' => $tag, 'body' => $notes]);
            if ($status === 201) {
                return;
            }
            if ($status !== 422 || ($release = $this->release($tag)) === null) {
                throw new ReleaseError("GitHub API: create release {$tag} answered HTTP {$status}.");
            }
        }

        // Preserve the shared action's generated notes. A retry between this write and the asset
        // upload keeps the body and adds the lock and PR details exactly once.
        $body = (string) ($release['body'] ?? '');
        if (! str_contains($body, $notes)) {
            [$status] = $this->request('PATCH', "/repos/{$this->repository}/releases/{$release['id']}", [
                'body' => $notes."\n\n".$body,
            ]);
            $this->expect($status, [200], "complete the notes of {$tag}");
        }
    }

    public function uploadAsset(string $tag, string $path): void
    {
        $release = $this->release($tag) ?? throw new ReleaseError("Release {$tag} disappeared before its assets were uploaded.");
        $url = preg_replace('/\{.*\}$/', '', $release['upload_url']).'?name='.rawurlencode(basename($path));
        [$status] = $this->request('POST', $url, file_get_contents($path), 'application/json');
        if ($status === 422 && in_array(basename($path), $this->releaseAssets($tag) ?? [], true)) {
            return; // uploaded by a concurrent run: an existing asset is never replaced
        }
        $this->expect($status, [201], 'upload '.basename($path));
    }

    public function pullRequestFor(string $sha): ?array
    {
        foreach ($this->pages("/repos/{$this->repository}/commits/{$sha}/pulls?per_page=100", "pull requests of {$sha}") as $pr) {
            if (($pr['merge_commit_sha'] ?? null) === $sha && ($pr['merged_at'] ?? null) !== null && ($pr['base']['ref'] ?? null) === 'main') {
                return $pr + ['merged' => true];
            }
        }

        return null;
    }

    public function ciState(string $sha): ?string
    {
        $states = [];
        foreach ($this->pages("/repos/{$this->repository}/commits/{$sha}/statuses?per_page=100", "statuses of {$sha}") as $status) {
            if (($status['context'] ?? null) === CI_CONTEXT) {
                $states[] = (string) $status['state'];
            }
        }

        return effectiveState($states);
    }

    /** @return \Generator<int, array<string, mixed>> */
    private function pages(string $url, string $what): \Generator
    {
        for ($page = 1; $url !== null; $page++) {
            if ($page > MAX_API_PAGES) {
                throw new ReleaseError("GitHub API: {$what} span more than ".MAX_API_PAGES.' pages: not all read, nothing published.');
            }
            [$status, $items, $headers] = $this->request('GET', $url);
            $this->expect($status, [200], "read the {$what} (page {$page})");
            if (! is_array($items) || ! array_is_list($items)) {
                throw new ReleaseError("GitHub API: read the {$what} (page {$page}) returned no list.");
            }
            yield from $items;

            $url = self::nextPage($headers);
        }
    }

    /**
     * The rel="next" URL of a paginated answer (RFC 8288 Link header), or null on its last page.
     *
     * @param  list<string>  $headers
     */
    private static function nextPage(array $headers): ?string
    {
        foreach ($headers as $header) {
            if (preg_match('/^link:(.*)$/i', $header, $link) && preg_match('/<([^>]+)>\s*;\s*rel="?next"?/i', $link[1], $next)) {
                return $next[1];
            }
        }

        return null;
    }

    public function recordCi(string $sha, string $state, string $description): void
    {
        [$status] = $this->request('POST', "/repos/{$this->repository}/statuses/{$sha}", ['state' => $state, 'context' => CI_CONTEXT, 'description' => $description]);
        $this->expect($status, [201], "record the CI result of {$sha}");
    }

    /**
     * @param  list<int>  $expected
     */
    private function expect(int $status, array $expected, string $what): void
    {
        if (! in_array($status, $expected, true)) {
            throw new ReleaseError("GitHub API: {$what} answered HTTP {$status}.");
        }
    }

    /**
     * @return array{0: int, 1: mixed, 2: list<string>} the HTTP status, the decoded body and the response headers
     */
    private function request(string $method, string $path, mixed $body = null, string $type = 'application/json'): array
    {
        $url = str_starts_with($path, 'http') ? $path : rtrim($this->api, '/').$path;
        $context = stream_context_create(['http' => [
            'method' => $method,
            'ignore_errors' => true,
            'header' => implode("\r\n", [
                'Accept: application/vnd.github+json',
                "Authorization: Bearer {$this->token}",
                'User-Agent: filament-mongodb-release',
                'X-GitHub-Api-Version: 2022-11-28',
                "Content-Type: {$type}",
            ]),
            'content' => $body === null ? null : (is_string($body) ? $body : json_encode($body)),
        ]]);
        $response = @file_get_contents($url, false, $context);
        // the status line, then the headers (PHP 8.4+; the release workflow runs PHP 8.5)
        $headers = http_get_last_response_headers() ?? [];
        $status = isset($headers[0]) && preg_match('/\s(\d{3})\s?/', $headers[0], $m) ? (int) $m[1] : 0;
        if ($status === 0) {
            throw new ReleaseError("GitHub API: {$method} {$path} did not answer.");
        }

        return [$status, json_decode((string) $response, true), array_slice($headers, 1)];
    }
}

/**
 * @return array<string, string>
 */
function options(array $argv): array
{
    $options = [];
    for ($i = 2; $i < count($argv); $i++) {
        if (str_starts_with($argv[$i], '--')) {
            $next = $argv[$i + 1] ?? null;
            // a flag (--dry-run) has no value
            $options[substr($argv[$i], 2)] = $next === null || str_starts_with($next, '--') ? '' : $next;
            $i += $next === null || str_starts_with($next, '--') ? 0 : 1;
        }
    }

    return $options;
}

function remote(): Remote
{
    if (($git = getenv('RELEASE_GIT_REMOTE')) !== false && $git !== '') {
        return new GitRemote($git, $git.'.releases');
    }

    foreach (['GITHUB_REPOSITORY', 'GITHUB_TOKEN'] as $variable) {
        if ((string) getenv($variable) === '') {
            throw new ReleaseError("{$variable} is not set.");
        }
    }

    return new GitHubRemote(getenv('GITHUB_API_URL') ?: 'https://api.github.com', (string) getenv('GITHUB_REPOSITORY'), (string) getenv('GITHUB_TOKEN'));
}

/**
 * @return array<string, mixed>
 */
function event(string $file): array
{
    $event = json_decode((string) @file_get_contents($file), true);
    if (! is_array($event) || ! isset($event['pull_request'])) {
        throw new ReleaseError("Not a pull_request event: {$file}");
    }

    return $event;
}

/**
 * @return array{packages: array<string, array{version: string, reference: string|null}>, auto_sync_ref: string|null}
 */
function manifestFromLock(?string $contents, string $what): array
{
    $data = json_decode((string) $contents, true);
    if (! is_array($data) || ! isset($data['packages'])) {
        throw new ReleaseError("Unreadable lock file: {$what}");
    }

    $packages = [];
    foreach (array_merge($data['packages'], $data['packages-dev'] ?? []) as $package) {
        $packages[$package['name']] = ['version' => $package['version'], 'reference' => $package['source']['reference'] ?? $package['dist']['reference'] ?? null];
    }
    ksort($packages);

    $autoSync = $packages['offline-agency/laravel-mongo-auto-sync'] ?? null;

    return [
        'packages' => $packages,
        // the exact Composer reference to reproduce the tested Auto Sync, independent of where develop is now
        'auto_sync_ref' => $autoSync === null ? null : $autoSync['version'].'#'.$autoSync['reference'],
    ];
}

/**
 * Pull request fields are data: written to a file or sent to the API, never evaluated by a shell.
 *
 * @param  array<string, mixed>  $pr
 * @param  array<string, mixed>  $manifest
 */
function notes(array $pr, array $manifest): string
{
    return '## '.str_replace(["\r", "\n"], ' ', (string) ($pr['title'] ?? ''))." (#{$pr['number']})\n\n"
        .trim((string) ($pr['body'] ?? ''))."\n\n"
        ."### Tested with\n\n"
        .'- offline-agency/laravel-mongo-auto-sync: `'.($manifest['auto_sync_ref'] ?? 'not installed')."`\n"
        ."- Full list of resolved versions: `manifest.json` attached to this release.\n";
}

/**
 * The commit status of a CI result of the release workflow (needs.ci.result).
 */
function ciStatus(string $result): string
{
    return match ($result) {
        'success' => 'success',
        'failure', 'cancelled', 'skipped' => 'failure',
        // a maintainer's decision: this merge is never released, the walk continues after it
        'superseded' => 'error',
        default => throw new ReleaseError("Unknown CI result [{$result}]."),
    };
}

function main(array $argv): int
{
    $command = $argv[1] ?? '';
    $o = options($argv);

    switch ($command) {
        case 'plan':
            $event = event($o['event']);
            $pr = $event['pull_request'];
            $merged = ($pr['merged'] ?? false) === true;
            $base = $pr['base']['ref'] ?? '';
            $release = $event['action'] === 'closed' && $merged && $base === 'main';
            $labels = array_map(fn ($l) => (string) $l['name'], $pr['labels'] ?? []);
            echo 'release='.($release ? 'true' : 'false')."\n";
            if (! $release) {
                echo 'reason='.(! $merged ? 'not merged' : "base branch is {$base}, not main")."\n";

                return 0;
            }
            echo 'bump='.Version::bump($labels)."\n";
            echo 'sha='.$pr['merge_commit_sha']."\n";

            return 0;

        case 'record':
            $sha = $o['sha'] ?? '';
            if (! preg_match('/^[0-9a-f]{40}$/', $sha)) {
                throw new ReleaseError("Invalid commit sha [{$sha}].");
            }
            $result = $o['result'] ?? '';
            $state = ciStatus($result);
            // no read before the write: the effective state is derived from every recorded status (effectiveState())
            remote()->recordCi($sha, $state, $result === 'superseded' ? 'Superseded: never released' : "CI on the merge commit: {$result}");
            echo "recorded {$sha} {$state}\n";

            return 0;

        case 'reconcile':
            $releaser = new Releaser(remote(), new History($o['history'] ?? '.git', $o['main'] ?? 'origin/main'));
            try {
                $releaser->reconcile(array_key_exists('dry-run', $o), $o['handoff-sha'] ?? null);
            } finally {
                foreach ($releaser->log as $line) {
                    fwrite(STDERR, $line."\n");
                }
            }
            foreach ($releaser->released as $line) {
                echo $line."\n";
            }
            if ($releaser->actionTag !== null) {
                echo "action_tag={$releaser->actionTag}\n";
            }
            if ($releaser->blocked !== null) {
                echo "blocked={$releaser->blocked}\n";
                fwrite(STDERR, "::warning::Release waiting: {$releaser->blocked}\n");
            }

            return 0;

        case 'manifest':
            file_put_contents($o['out'], json_encode(manifestFromLock((string) @file_get_contents($o['lock']), $o['lock']), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

            return 0;

        case 'notes':
            $pr = event($o['event'])['pull_request'];
            file_put_contents($o['out'], notes($pr, (array) json_decode((string) file_get_contents($o['manifest']), true)));

            return 0;
    }

    throw new ReleaseError("Unknown command [{$command}].");
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        exit(main($argv));
    } catch (ReleaseError $error) {
        fwrite(STDERR, '::error::'.$error->getMessage()."\n");
        exit(1);
    }
}
