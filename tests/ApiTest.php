<?php
// Runs api/weather.php on PHP's built-in server. Requests that pass validation
// go on to the database: 200 with one configured, 500 without (as in CI).

function apiServer(): string {
    static $base = null;
    if ($base !== null) {
        return $base;
    }

    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int)substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);

    $env = getenv();
    $env['KNMI_API_RATE_LIMIT_REQUESTS'] = '1000';
    // "exec" makes proc_terminate() stop PHP itself and not only the shell.
    $command = 'exec ' . escapeshellarg(PHP_BINARY) . ' -S 127.0.0.1:' . $port . ' -t ' . escapeshellarg(dirname(__DIR__));
    $process = proc_open(
        $command,
        [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        dirname(__DIR__),
        $env
    );
    register_shutdown_function(static function () use ($process) {
        proc_terminate($process);
    });

    $base = 'http://127.0.0.1:' . $port;
    for ($i = 0; $i < 50; $i++) {
        if (@fsockopen('127.0.0.1', $port)) {
            return $base;
        }
        usleep(100000);
    }
    throw new RuntimeException('PHP built-in server did not start');
}

function api(string $path, string $method = 'GET'): array {
    $context = stream_context_create(['http' => ['method' => $method, 'ignore_errors' => true, 'timeout' => 10]]);
    $body = file_get_contents(apiServer() . '/api/weather.php' . $path, false, $context);
    preg_match('/^HTTP\/\S+ (\d+)/', $http_response_header[0], $match);
    return ['status' => (int)$match[1], 'json' => json_decode((string)$body, true), 'headers' => $http_response_header];
}

function checkPassesValidation(array $response, string $message): void {
    check(in_array($response['status'], [200, 404, 500], true),
        $message . ': expected to pass validation, got ' . $response['status'] . ' ' . apiError($response));
}

function apiError(array $response): string {
    return (string)($response['json']['error']['message'] ?? '');
}

test('api: stations list needs no database', function () {
    $response = api('/stations');
    same(200, $response['status']);
    same(260, $response['json']['data']['default']);
    check(count($response['json']['data']['stations']) > 0);
    check((bool)preg_grep('/^X-RateLimit-Limit: 1000$/i', $response['headers']), 'rate limit header');
});

test('api: unknown endpoint, missing endpoint and wrong method', function () {
    same(404, api('/nope')['status']);
    same(400, api('')['status']);
    same(405, api('/stations', 'DELETE')['status']);
    same(200, api('/stations', 'OPTIONS')['status']);
});

test('api: day validation', function () {
    same(400, api('/day')['status']);
    same(400, api('/day?date=2026-02-30')['status']);
    same(400, api('/day?date=2026-03-04&station=abc')['status']);
    same(400, api('/day?date=2026-03-04&station=1')['status']);
    checkPassesValidation(api('/day?date=2026-03-04'), 'valid request reaches the database');
});

test('api: period must be ordered and at most 366 days', function () {
    $reversed = api('/period?start=2026-03-10&end=2026-03-01');
    same(400, $reversed['status']);
    check(stripos(apiError($reversed), 'before') !== false, apiError($reversed));

    $tooLong = api('/period?start=1901-01-01&end=2026-03-01');
    same(400, $tooLong['status']);
    check(stripos(apiError($tooLong), '366') !== false, apiError($tooLong));

    same(400, api('/period?start=2025-01-01&end=2026-01-02')['status'], '367 days');
    checkPassesValidation(api('/period?start=2025-01-01&end=2026-01-01'), '366 days is allowed');
    checkPassesValidation(api('/period?start=2026-03-04&end=2026-03-04'), 'single day is allowed');
});

test('api: stats needs a whole year and month', function () {
    same(400, api('/stats?year=2026')['status']);
    same(400, api('/stats?year=2026&month=13')['status']);
    same(400, api('/stats?year=2026&month=0')['status']);
    same(400, api('/stats?year=2026.5&month=3')['status']);
    same(400, api('/stats?year=1e3&month=3')['status']);
    same(400, api('/stats?year=2026&month=3.5')['status']);
    checkPassesValidation(api('/stats?year=2026&month=3'), 'valid request reaches the database');
});
