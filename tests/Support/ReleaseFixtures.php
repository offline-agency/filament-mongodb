<?php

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
    $server = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", __DIR__.'/../Release/fake-github.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, ['FAKE_GITHUB_STATE' => $state, 'FAKE_GITHUB_RACE' => $race] + $env + getenv());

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
