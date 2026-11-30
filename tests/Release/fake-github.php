<?php

/*
 * Minimal GitHub REST API for the release tests (php -S router). State: the JSON file in FAKE_GITHUB_STATE.
 * Implements exactly the endpoints scripts/release/release.php calls; nothing is ever published.
 */

$stateFile = getenv('FAKE_GITHUB_STATE');
$state = (is_file($stateFile) ? json_decode(file_get_contents($stateFile), true) : []) + ['refs' => [], 'releases' => [], 'assets' => [], 'pulls' => [], 'statuses' => []];
// pull requests seeded by the test: [{number, merge_commit_sha, merged_at, base, labels, title, body}]
if (($state['pulls'] ?? []) === [] && is_file((string) getenv('FAKE_GITHUB_PULLS'))) {
    $state['pulls'] = json_decode(file_get_contents(getenv('FAKE_GITHUB_PULLS')), true);
}
$method = $_SERVER['REQUEST_METHOD'];
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$body = json_decode((string) file_get_contents('php://input'), true);

$respond = function (int $status, mixed $data = null) use (&$state, $stateFile): bool {
    file_put_contents($stateFile, json_encode($state));
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data);

    return true;
};

if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer test-token') {
    return $respond(401, ['message' => 'Bad credentials']);
}

if ($method === 'GET' && preg_match('#^/repos/acme/pkg/git/matching-refs/tags/v$#', $path)) {
    return $respond(200, array_values(array_map(fn ($tag, $sha) => ['ref' => "refs/tags/{$tag}", 'object' => ['sha' => $sha, 'type' => 'commit']], array_keys($state['refs']), $state['refs'])));
}
if ($method === 'POST' && $path === '/repos/acme/pkg/git/refs') {
    $tag = substr($body['ref'], strlen('refs/tags/'));
    if (getenv('FAKE_GITHUB_RACE') && ! isset($state['raced'])) {
        [$raceTag, $raceSha] = explode('=', getenv('FAKE_GITHUB_RACE'));
        $state['refs'][$raceTag] = $raceSha;
        $state['raced'] = true;
    }
    if (isset($state['refs'][$tag])) {
        return $respond(422, ['message' => 'Reference already exists']);
    }
    $state['refs'][$tag] = $body['sha'];

    return $respond(201, ['ref' => $body['ref'], 'object' => ['sha' => $body['sha']]]);
}
if ($method === 'GET' && preg_match('#^/repos/acme/pkg/git/ref/tags/(.+)$#', $path, $m)) {
    return isset($state['refs'][$m[1]]) ? $respond(200, ['object' => ['sha' => $state['refs'][$m[1]]]]) : $respond(404, ['message' => 'Not Found']);
}
if ($method === 'GET' && preg_match('#^/repos/acme/pkg/releases/tags/(.+)$#', $path, $m)) {
    if (! isset($state['releases'][$m[1]])) {
        return $respond(404, ['message' => 'Not Found']);
    }

    return $respond(200, $state['releases'][$m[1]] + ['assets' => array_map(fn ($name) => ['name' => $name], array_keys($state['assets'][$m[1]] ?? []))]);
}
if ($method === 'POST' && $path === '/repos/acme/pkg/releases') {
    if (isset($state['releases'][$body['tag_name']])) {
        return $respond(422, ['message' => 'Validation Failed', 'errors' => [['code' => 'already_exists']]]);
    }
    $host = $_SERVER['HTTP_HOST'];
    $state['releases'][$body['tag_name']] = ['tag_name' => $body['tag_name'], 'body' => $body['body'], 'upload_url' => "http://{$host}/uploads/{$body['tag_name']}/assets{?name,label}"];

    return $respond(201, $state['releases'][$body['tag_name']]);
}
if ($method === 'POST' && preg_match('#^/uploads/(.+)/assets$#', $path, $m)) {
    if (getenv('FAKE_GITHUB_FAIL_UPLOAD') && ! isset($state['upload_failed'])) {
        $state['upload_failed'] = true;

        return $respond(502, ['message' => 'Bad Gateway']);
    }
    if (getenv('FAKE_GITHUB_UPLOAD_RACE') && ! isset($state['upload_raced'])) {
        // a concurrent run uploads the same asset first
        $state['upload_raced'] = true;
        $state['assets'][$m[1]][$_GET['name']] = 'uploaded by the other run';
    }
    if (isset($state['assets'][$m[1]][$_GET['name']])) {
        return $respond(422, ['message' => 'Validation Failed', 'errors' => [['code' => 'already_exists', 'field' => 'name']]]);
    }
    $state['assets'][$m[1]][$_GET['name']] = file_get_contents('php://input');

    return $respond(201, ['name' => $_GET['name']]);
}

if ($method === 'GET' && preg_match('#^/repos/acme/pkg/commits/([0-9a-f]{40})/pulls$#', $path, $m)) {
    return $respond(200, array_values(array_filter($state['pulls'] ?? [], fn ($pr) => in_array($m[1], $pr['commits'] ?? [$pr['merge_commit_sha']], true))));
}
if ($method === 'GET' && preg_match('#^/repos/acme/pkg/commits/([0-9a-f]{40})/statuses$#', $path, $m)) {
    // paginated as GitHub does: newest first, per_page (default 30, at most 100), page from 1, Link rel="next"
    $all = array_reverse($state['statuses'][$m[1]] ?? []);
    $perPage = min(100, max(1, (int) ($_GET['per_page'] ?? 30)));
    $page = max(1, (int) ($_GET['page'] ?? 1));
    $state['status_pages_read'][$m[1]][] = $page;
    if (in_array($page, $state['failing_status_pages'] ?? [], true)) {
        return $respond(502, ['message' => 'Bad Gateway']);
    }
    $pages = max(1, (int) ceil(count($all) / $perPage));
    if ($page < $pages) {
        $url = fn (int $to) => "http://{$_SERVER['HTTP_HOST']}{$path}?per_page={$perPage}&page={$to}";
        header(sprintf('Link: <%s>; rel="next", <%s>; rel="last"', $url($page + 1), $url($pages)));
    }

    return $respond(200, array_slice($all, ($page - 1) * $perPage, $perPage));
}
if ($method === 'POST' && preg_match('#^/repos/acme/pkg/statuses/([0-9a-f]{40})$#', $path, $m)) {
    $state['statuses'][$m[1]][] = $body;

    return $respond(201, $body);
}

return $respond(404, ['message' => "No fake for {$method} {$path}"]);
