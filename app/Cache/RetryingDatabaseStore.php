<?php

namespace App\Cache;

use Closure;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Database\ConnectionInterface;

/**
 * Database cache store that survives transient InnoDB lock errors.
 *
 * Laravel throttling calls `add()` (INSERT IGNORE) and `increment()` (a
 * transaction with SELECT ... FOR UPDATE) on the same cache row for every
 * request. Parallel requests for one user can deadlock those statements, so
 * each write goes through {@see DeadlockRetry} instead of failing the request.
 * `putMany()` is included because `RateLimiter` falls back to it when two
 * requests race to create the counter.
 */
class RetryingDatabaseStore extends DatabaseStore
{
    public function __construct(
        ConnectionInterface $connection,
        $table,
        $prefix = '',
        $lockTable = 'cache_locks',
        $lockLottery = [2, 100],
        $defaultLockTimeoutInSeconds = 86400,
        $serializableClasses = null,
        private ?DeadlockRetry $retry = null,
    ) {
        parent::__construct(
            $connection,
            $table,
            $prefix,
            $lockTable,
            $lockLottery,
            $defaultLockTimeoutInSeconds,
            $serializableClasses,
        );
    }

    /**
     * Store an item in the cache if the key does not exist.
     */
    public function add($key, $value, $seconds): bool
    {
        return $this->retry()->run(fn (): bool => parent::add($key, $value, $seconds));
    }

    /**
     * Increment or decrement an item in the cache.
     */
    protected function incrementOrDecrement($key, $value, Closure $callback): mixed
    {
        return $this->retry()->run(fn (): mixed => parent::incrementOrDecrement($key, $value, $callback));
    }

    /**
     * Store multiple items in the cache for a given number of seconds.
     */
    public function putMany(array $values, $seconds): bool
    {
        return $this->retry()->run(fn (): bool => parent::putMany($values, $seconds));
    }

    private function retry(): DeadlockRetry
    {
        return $this->retry ??= new DeadlockRetry;
    }
}
