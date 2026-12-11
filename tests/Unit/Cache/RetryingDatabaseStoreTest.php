<?php

use App\Cache\DeadlockRetry;
use App\Cache\RetryingDatabaseStore;
use Illuminate\Database\ConnectionInterface;

function retryingCacheStore(DeadlockRetry $retry): RetryingDatabaseStore
{
    return new RetryingDatabaseStore(
        Mockery::mock(ConnectionInterface::class),
        'cache',
        '',
        'cache_locks',
        [2, 100],
        86400,
        null,
        $retry,
    );
}

it('routes cache adds through the deadlock retry', function () {
    $retry = Mockery::mock(DeadlockRetry::class);
    $retry->shouldReceive('run')->once()->andReturnTrue();

    expect(retryingCacheStore($retry)->add('key', 0, 60))->toBeTrue();
});

it('routes cache increments through the deadlock retry', function () {
    $retry = Mockery::mock(DeadlockRetry::class);
    $retry->shouldReceive('run')->once()->andReturn(7);

    expect(retryingCacheStore($retry)->increment('key'))->toBe(7);
});

it('routes multi-key writes through the deadlock retry', function () {
    $retry = Mockery::mock(DeadlockRetry::class);
    $retry->shouldReceive('run')->once()->andReturnTrue();

    expect(retryingCacheStore($retry)->putMany(['key' => 'value'], 60))->toBeTrue();
});
