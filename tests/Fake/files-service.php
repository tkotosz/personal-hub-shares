<?php

/*
 * A stand-in for personal-hub's files service, for shares' tests: `HEAD`/`GET /ids/<id>` (one
 * `Range`) and the GraphQL `file(id) { name }`, with identity tokens checked as the contract
 * says (`<caller>.<HMAC>` with SERVICE_TOKEN_SECRET). Its files are fixed (FIXTURES below); a
 * service reads its own folder, `shares` every folder, the owner every folder.
 */

declare(strict_types=1);

const FIXTURES = [
    '0193c1a0-0000-7000-8000-000000000001' => ['wornways/videos/ride.mp4', 'video/mp4', 'not really a video, 0123456789'],
    '0193c1a0-0000-7000-8000-000000000002' => ['notes/private.txt', 'text/plain', 'a note'],
    '0193c1a0-0000-7000-8000-000000000003' => ['wornways/map.svg', 'image/svg+xml', '<svg xmlns="http://www.w3.org/2000/svg"/>'],
];

function token(string $caller): string
{
    $signature = hash_hmac('sha256', 'personal-hub:' . $caller, (string) getenv('SERVICE_TOKEN_SECRET'), true);
    return $caller . '.' . rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');
}

$header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
$caller = preg_match('/^Bearer (([a-z][a-z0-9_]*)\.[A-Za-z0-9_-]+)$/', $header, $m) === 1 && hash_equals(token($m[2]), $m[1]) ? $m[2] : null;
if ($caller === null) {
    http_response_code(401);
    exit;
}
$readable = static fn (string $path): bool => in_array($caller, ['owner', 'shares'], true) || explode('/', $path)[0] === $caller;
$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

if ($uri === '/graphql/admin') {
    $body = json_decode((string) file_get_contents('php://input'), true);
    $file = FIXTURES[$body['variables']['id'] ?? ''] ?? null;
    header('Content-Type: application/json');
    echo json_encode(['data' => ['file' => $file !== null && $readable($file[0]) ? ['name' => basename($file[0])] : null]]);
    exit;
}
if (preg_match('~^/ids/(.+)$~', $uri, $m) !== 1 || !isset(FIXTURES[rawurldecode($m[1])])) {
    http_response_code(404);
    exit;
}
[$path, $type, $bytes] = FIXTURES[rawurldecode($m[1])];
if (!$readable($path)) {
    http_response_code(403);
    exit;
}
$start = 0;
$end = strlen($bytes) - 1;
$status = 200;
if (preg_match('/^bytes=(\d+)-(\d*)$/', $_SERVER['HTTP_RANGE'] ?? '', $r) === 1) {
    $start = (int) $r[1];
    $end = $r[2] === '' ? $end : min((int) $r[2], $end);
    if ($start > $end) {
        http_response_code(416);
        header('Content-Range: bytes */' . strlen($bytes));
        exit;
    }
    $status = 206;
    header(sprintf('Content-Range: bytes %d-%d/%d', $start, $end, strlen($bytes)));
}
http_response_code($status);
header('Content-Type: ' . $type);
header('Content-Length: ' . ($end - $start + 1));
header('ETag: "' . hash('sha256', $bytes) . '"');
header('Accept-Ranges: bytes');
header('Last-Modified: Sat, 12 Dec 2026 10:00:00 GMT');
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    echo substr($bytes, $start, $end - $start + 1);
}
