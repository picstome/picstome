<?php

namespace App\Cache;

use Closure;
use Illuminate\Database\QueryException;
use Throwable;

/**
 * Retries cache statements that failed with a transient database lock error.
 *
 * The database cache store writes every rate-limit hit to the `cache` table.
 * Concurrent uploads hit the same throttle row, and InnoDB aborts one of the
 * statements with a deadlock (SQLSTATE 40001 / errno 1213) or a lock wait
 * timeout (errno 1205). Both are transient: the statement can simply run
 * again, so a burst of parallel uploads must not surface a 500.
 */
class DeadlockRetry
{
    public function __construct(private readonly int $attempts = 3) {}

    /**
     * Run the callback, retrying it while the database reports a lock error.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public function run(Closure $callback): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $callback();
            } catch (Throwable $exception) {
                if ($attempt >= $this->attempts || ! $this->isTransient($exception)) {
                    throw $exception;
                }

                usleep(random_int(5_000, 25_000) * $attempt);
            }
        }
    }

    /**
     * Only MySQL deadlocks and lock wait timeouts are worth retrying.
     */
    private function isTransient(Throwable $exception): bool
    {
        if (! $exception instanceof QueryException) {
            return false;
        }

        $errorInfo = $exception->errorInfo ?? [];
        $sqlState = $errorInfo[0] ?? $exception->getCode();
        $driverCode = isset($errorInfo[1]) ? (int) $errorInfo[1] : null;

        return $sqlState === '40001' || in_array($driverCode, [1205, 1213], true);
    }
}
