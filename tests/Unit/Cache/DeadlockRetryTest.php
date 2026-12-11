<?php

use App\Cache\DeadlockRetry;
use Illuminate\Database\QueryException;

function mysqlCacheLockException(int $driverCode, string $sqlState = '40001'): QueryException
{
    $previous = new PDOException('Lock error', $driverCode);
    $previous->errorInfo = [$sqlState, $driverCode, 'Lock error'];

    return new QueryException(
        'mysql',
        'insert ignore into `cache` (`key`, `value`, `expiration`) values (?, ?, ?)',
        [],
        $previous,
    );
}

it('retries a deadlocked statement until it succeeds', function () {
    $attempts = 0;

    $result = (new DeadlockRetry)->run(function () use (&$attempts) {
        $attempts++;

        if ($attempts < 3) {
            throw mysqlCacheLockException(1213);
        }

        return 'ok';
    });

    expect($result)->toBe('ok')
        ->and($attempts)->toBe(3);
});

it('retries a lock wait timeout', function () {
    $attempts = 0;

    (new DeadlockRetry)->run(function () use (&$attempts) {
        $attempts++;

        if ($attempts === 1) {
            throw mysqlCacheLockException(1205, 'HY000');
        }

        return true;
    });

    expect($attempts)->toBe(2);
});

it('does not retry other query errors', function () {
    $attempts = 0;

    expect(function () use (&$attempts) {
        (new DeadlockRetry)->run(function () use (&$attempts) {
            $attempts++;

            throw mysqlCacheLockException(1062, '23000');
        });
    })->toThrow(QueryException::class);

    expect($attempts)->toBe(1);
});

it('gives up after the configured attempts', function () {
    $attempts = 0;

    expect(function () use (&$attempts) {
        (new DeadlockRetry(attempts: 2))->run(function () use (&$attempts) {
            $attempts++;

            throw mysqlCacheLockException(1213);
        });
    })->toThrow(QueryException::class);

    expect($attempts)->toBe(2);
});
