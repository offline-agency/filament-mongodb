<?php

/*
 * Release automation for merged pull requests (used by .github/workflows/release.yml).
 *
 *   php scripts/release/release.php plan       --event <event.json>                      -> key=value lines (GITHUB_OUTPUT)
 *   php scripts/release/release.php manifest   --lock composer.lock --out manifest.json
 *   php scripts/release/release.php notes      --event <event.json> --manifest manifest.json --out notes.md
 *   php scripts/release/release.php publish    --sha <commit> --bump patch|minor|major --notes notes.md --asset manifest.json
 *
 * Version rule: tags are vMAJOR.MINOR.PATCH. The first release is v0.1.0. Otherwise the highest existing tag is
 * bumped by the single release:major / release:minor / release:patch label of the pull request (patch when there
 * is none). Two different release labels are an error. Precedence: a tag that already points at the merge commit
 * wins over everything (a rerun reuses it), then the label, then the patch default.
 *
 * Safety: a tag is created once and never moved. Creation is atomic (the remote refuses an existing ref); after a
 * refusal the tag is read again: same commit -> already done, other commit -> another merge took the version, so
 * the next one is computed again (bounded retries), missing -> ambiguous, the run fails.
 *
 * Remote: GitHub REST API (GITHUB_REPOSITORY, GITHUB_TOKEN, GITHUB_API_URL), or a local bare repository for tests
 * (RELEASE_GIT_REMOTE=<path>, releases kept as JSON files next to it).
 */

namespace OfflineAgency\FilamentMongoDB\Release;

use RuntimeException;

const MAX_ATTEMPTS = 5;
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

    public function createRelease(string $tag, string $notes): void;

    public function uploadAsset(string $tag, string $path): void;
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

final class Publisher
{
    /** @var list<string> */
    public array $log = [];

    public function __construct(private readonly Remote $remote) {}

    /**
     * @param  list<string>  $assets
     */
    public function publish(string $sha, string $bump, string $notes, array $assets): string
    {
        if (! preg_match('/^[0-9a-f]{40}$/', $sha)) {
            throw new ReleaseError("Invalid commit sha [{$sha}].");
        }

        $tag = $this->allocate($sha, $bump);

        $present = $this->remote->releaseAssets($tag);
        $existed = $present !== null;
        if ($present === null) {
            $this->remote->createRelease($tag, $notes);
            $this->log[] = "release {$tag} created";
            // read again: a concurrent run may have created the release and uploaded its assets meanwhile
            $present = $this->remote->releaseAssets($tag) ?? [];
        }

        // a rerun completes a release whose asset upload failed; an existing asset is never replaced
        $missing = array_values(array_filter($assets, fn (string $asset) => ! in_array(basename($asset), $present, true)));
        foreach ($missing as $asset) {
            $this->remote->uploadAsset($tag, $asset);
            $this->log[] = 'asset '.basename($asset)." uploaded to {$tag}";
        }

        if ($existed && $missing === []) {
            $this->log[] = "release {$tag} already present: nothing to do";
        }

        return $tag;
    }

    private function allocate(string $sha, string $bump): string
    {
        for ($attempt = 1; $attempt <= MAX_ATTEMPTS; $attempt++) {
            $tags = $this->remote->tags();

            $existing = array_search($sha, array_filter($tags, Version::isVersion(...), ARRAY_FILTER_USE_KEY), true);
            if ($existing !== false) {
                $this->log[] = "tag {$existing} already points at {$sha}: reused";

                return $existing;
            }

            $tag = Version::next(array_keys($tags), $bump);

            if ($this->remote->createTag($tag, $sha)) {
                $this->log[] = "tag {$tag} created at {$sha} (attempt {$attempt})";

                return $tag;
            }

            $current = $this->remote->tagSha($tag);
            if ($current === $sha) {
                $this->log[] = "tag {$tag} created concurrently at {$sha}: reused";

                return $tag;
            }
            if ($current === null) {
                throw new ReleaseError("Creating {$tag} was refused but the tag cannot be read back: ambiguous state, nothing published.");
            }

            $this->log[] = "tag {$tag} already taken by {$current}: retrying (attempt {$attempt})";
        }

        throw new ReleaseError('No version could be allocated after '.MAX_ATTEMPTS.' attempts: too many concurrent releases.');
    }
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

    public function createRelease(string $tag, string $notes): void
    {
        if (getenv('RELEASE_TEST_FAIL_RELEASE') === '1') {
            throw new ReleaseError('Simulated failure while creating the release.');
        }

        @mkdir($this->releases, recursive: true);
        $handle = @fopen("{$this->releases}/{$tag}.json", 'x'); // atomic: fails when the release exists
        if ($handle === false) {
            return;
        }
        fwrite($handle, (string) json_encode(['tag' => $tag, 'notes' => $notes, 'assets' => new \stdClass], JSON_PRETTY_PRINT));
        fclose($handle);
    }

    public function uploadAsset(string $tag, string $path): void
    {
        if (getenv('RELEASE_TEST_FAIL_ASSET') === '1') {
            throw new ReleaseError('Simulated failure while uploading '.basename($path).'.');
        }

        $file = "{$this->releases}/{$tag}.json";
        $release = json_decode((string) file_get_contents($file), true);
        $release['assets'][basename($path)] = file_get_contents($path);
        file_put_contents($file, json_encode($release, JSON_PRETTY_PRINT));
    }

    /**
     * @param  list<string>  $args
     */
    private function git(array $args, bool $allowFailure = false): ?string
    {
        $command = array_merge(['git', '--git-dir', $this->repository], $args);
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        $code = proc_close($process);

        if ($code !== 0) {
            if ($allowFailure) {
                return null;
            }
            throw new ReleaseError('git '.implode(' ', $args).": {$err}");
        }

        return (string) $out;
    }
}

final class GitHubRemote implements Remote
{
    public function __construct(private readonly string $api, private readonly string $repository, private readonly string $token) {}

    public function tags(): array
    {
        [$status, $refs] = $this->request('GET', "/repos/{$this->repository}/git/matching-refs/tags/v");
        $this->expect($status, [200], 'list tags');
        $tags = [];
        foreach ($refs as $ref) {
            $tags[substr($ref['ref'], strlen('refs/tags/'))] = $ref['object']['sha'];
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

        return $ref['object']['sha'];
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

    public function createRelease(string $tag, string $notes): void
    {
        [$status] = $this->request('POST', "/repos/{$this->repository}/releases", ['tag_name' => $tag, 'name' => $tag, 'body' => $notes]);
        if ($status === 422 && $this->release($tag) !== null) {
            return; // created by a concurrent rerun
        }
        $this->expect($status, [201], "create release {$tag}");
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
     * @return array{0: int, 1: mixed}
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
        $status = isset($http_response_header[0]) && preg_match('/\s(\d{3})\s?/', $http_response_header[0], $m) ? (int) $m[1] : 0;
        if ($status === 0) {
            throw new ReleaseError("GitHub API: {$method} {$path} did not answer.");
        }

        return [$status, json_decode((string) $response, true)];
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
            $options[substr($argv[$i], 2)] = $argv[$i + 1] ?? '';
            $i++;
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
function manifest(string $lock): array
{
    $data = json_decode((string) @file_get_contents($lock), true);
    if (! is_array($data) || ! isset($data['packages'])) {
        throw new ReleaseError("Unreadable lock file: {$lock}");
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

        case 'manifest':
            file_put_contents($o['out'], json_encode(manifest($o['lock']), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

            return 0;

        case 'notes':
            $pr = event($o['event'])['pull_request'];
            $manifest = json_decode((string) file_get_contents($o['manifest']), true);
            // pull request fields are data: written to a file, never evaluated by a shell
            $notes = '## '.str_replace(["\r", "\n"], ' ', (string) $pr['title'])." (#{$pr['number']})\n\n"
                .trim((string) ($pr['body'] ?? ''))."\n\n"
                ."### Tested with\n\n"
                .'- offline-agency/laravel-mongo-auto-sync: `'.($manifest['auto_sync_ref'] ?? 'not installed')."`\n"
                ."- Full list of resolved versions: `manifest.json` attached to this release.\n";
            file_put_contents($o['out'], $notes);

            return 0;

        case 'publish':
            $publisher = new Publisher(remote());
            try {
                $tag = $publisher->publish($o['sha'] ?? '', $o['bump'] ?? 'patch', (string) file_get_contents($o['notes']), isset($o['asset']) ? [$o['asset']] : []);
            } finally {
                foreach ($publisher->log as $line) {
                    fwrite(STDERR, $line."\n");
                }
            }
            echo "tag={$tag}\n";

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
