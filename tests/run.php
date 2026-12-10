<?php
// Minimal test runner without dependencies: php tests/run.php
declare(strict_types=1);

error_reporting(E_ALL);
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        return false; // silenced with @
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});

final class TestFailure extends Exception {}

function check(bool $condition, string $message = 'assertion failed'): void {
    if (!$condition) {
        throw new TestFailure($message);
    }
}

function same($expected, $actual, string $message = ''): void {
    if ($expected !== $actual) {
        throw new TestFailure(($message !== '' ? $message . ': ' : '')
            . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

/** Call a private or protected method. */
function invoke(object $object, string $method, ...$args) {
    $reflection = new ReflectionMethod($object, $method);
    if (PHP_VERSION_ID < 80100) {
        $reflection->setAccessible(true);
    }
    return $reflection->invoke($object, ...$args);
}

function mysqlShimRewrite(string $query): string {
    if (preg_match("/^SHOW TABLES LIKE '(\\w+)'$/", $query, $match)) {
        return "SELECT name FROM sqlite_master WHERE type = 'table' AND name = '{$match[1]}'";
    }
    return $query;
}

function tempDir(string $prefix): string {
    $dir = sys_get_temp_dir() . '/' . $prefix . bin2hex(random_bytes(6));
    mkdir($dir, 0700, true);
    return $dir;
}

function removeDir(string $dir): void {
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $dir . '/' . $entry;
        is_dir($path) ? removeDir($path) : unlink($path);
    }
    rmdir($dir);
}

$tests = [];
function test(string $name, callable $body): void {
    global $tests;
    $tests[$name] = $body;
}

$files = glob(__DIR__ . '/*Test.php');
sort($files);
foreach ($files as $file) {
    require $file;
}

$failed = 0;
foreach ($tests as $name => $body) {
    try {
        $body();
        echo "ok   {$name}\n";
    } catch (Throwable $e) {
        $failed++;
        echo "FAIL {$name}\n     " . get_class($e) . ': ' . $e->getMessage()
            . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ")\n";
    }
}

echo "\n" . (count($tests) - $failed) . ' passed, ' . $failed . " failed\n";
exit($failed === 0 ? 0 : 1);
