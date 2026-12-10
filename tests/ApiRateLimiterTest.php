<?php
require_once __DIR__ . '/../lib/ApiRateLimiter.php';

test('rate limiter: allows the limit, then refuses with retry-after', function () {
    $dir = tempDir('knmi-rate-');
    try {
        $limiter = new ApiRateLimiter($dir, 3, 60);
        for ($i = 0; $i < 3; $i++) {
            check($limiter->check('ip:203.0.113.5')['allowed'], 'request ' . ($i + 1));
        }
        $refused = $limiter->check('ip:203.0.113.5');
        check(!$refused['allowed']);
        same(0, $refused['remaining']);
        check($refused['retry_after'] >= 1 && $refused['retry_after'] <= 60);
        check($limiter->check('ip:203.0.113.6')['allowed'], 'other clients are not affected');
    } finally {
        removeDir($dir);
    }
});

test('rate limiter: corrupt state file is ignored', function () {
    $dir = tempDir('knmi-rate-');
    try {
        $limiter = new ApiRateLimiter($dir, 1, 60);
        check($limiter->check('ip:203.0.113.7')['allowed']);
        foreach (glob($dir . '/*.json') as $file) {
            file_put_contents($file, 'not json');
        }
        check($limiter->check('ip:203.0.113.7')['allowed']);
    } finally {
        removeDir($dir);
    }
});

test('rate limiter: forwarded headers only count behind a private proxy', function () {
    same('ip:198.51.100.9', ApiRateLimiter::clientIdentifierFromServer([
        'REMOTE_ADDR' => '198.51.100.9',
        'HTTP_X_FORWARDED_FOR' => '203.0.113.1'
    ]), 'a public client cannot pick its own address');
    same('ip:203.0.113.1', ApiRateLimiter::clientIdentifierFromServer([
        'REMOTE_ADDR' => '10.0.0.2',
        'HTTP_X_FORWARDED_FOR' => '203.0.113.1, 10.0.0.1'
    ]));
    same('ip:10.0.0.2', ApiRateLimiter::clientIdentifierFromServer([
        'REMOTE_ADDR' => '10.0.0.2',
        'HTTP_X_FORWARDED_FOR' => 'garbage'
    ]));
});
