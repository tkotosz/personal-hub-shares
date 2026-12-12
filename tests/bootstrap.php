<?php

require dirname(__DIR__) . '/vendor/autoload.php';

// The stand-in files service (tests/Fake/files-service.php) at FILES_URL, for the whole run.
$address = (string) parse_url((string) getenv('FILES_URL'), PHP_URL_HOST) . ':' . (string) parse_url((string) getenv('FILES_URL'), PHP_URL_PORT);
$server = proc_open(
    ['php', '-S', $address, __DIR__ . '/Fake/files-service.php'],
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $pipes,
    null,
    ['SERVICE_TOKEN_SECRET' => (string) getenv('SERVICE_TOKEN_SECRET'), 'PHP_CLI_SERVER_WORKERS' => '2'],
);
register_shutdown_function(static fn () => is_resource($server) && proc_terminate($server));
for ($try = 0; $try < 50 && @fsockopen(...explode(':', $address)) === false; $try++) {
    usleep(100_000);
}
