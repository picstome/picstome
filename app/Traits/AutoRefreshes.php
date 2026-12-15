<?php

namespace App\Traits;

/**
 * Auto-refresh state shared by live admin screens.
 *
 * Polling only runs while the browser tab is visible. The interval reuses the
 * queue manager setting so every admin screen refreshes at the same cadence.
 */
trait AutoRefreshes
{
    public bool $autoRefresh = true;

    public int $pollSeconds = 5;

    protected function initializeAutoRefresh(): void
    {
        $this->pollSeconds = max(2, (int) config('picstome.queue_manager.poll_seconds', 5));
    }
}
