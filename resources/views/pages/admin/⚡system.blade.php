<?php

use App\Services\SystemInfoService;
use App\Traits\AutoRefreshes;
use App\Traits\FormatsFileSize;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Computed;
use Livewire\Component;
use TallStackUi\Traits\Interactions;

new class extends Component
{
    use AutoRefreshes;
    use FormatsFileSize;
    use Interactions;

    public function mount(): void
    {
        $this->ensureAdmin();
        $this->initializeAutoRefresh();
    }

    public function refresh(): void
    {
        $this->ensureAdmin();

        unset(
            $this->application,
            $this->runtime,
            $this->server,
            $this->git,
            $this->redisStats,
            $this->databaseStats,
        );

        $this->toast()->success(__('System info refreshed.'))->send();
    }

    /**
     * @return array{
     *     laravel: string,
     *     php: string,
     *     environment: string,
     *     debug: bool,
     *     timezone: string,
     *     locale: string,
     *     url: string
     * }
     */
    #[Computed]
    public function application(): array
    {
        return app(SystemInfoService::class)->application();
    }

    /**
     * @return array{
     *     database: array{driver: string, version: ?string},
     *     cache: string,
     *     queue: string,
     *     session: string,
     *     filesystem: string
     * }
     */
    #[Computed]
    public function runtime(): array
    {
        return app(SystemInfoService::class)->runtime();
    }

    /**
     * @return array{
     *     os: ?string,
     *     uptime: ?int,
     *     load: list<float>,
     *     cpus: ?int,
     *     memory: array{total: ?int, used: ?int},
     *     disk: array{total: ?float, used: ?float, free: ?float}
     * }
     */
    #[Computed]
    public function server(): array
    {
        return app(SystemInfoService::class)->server();
    }

    /**
     * @return array{branch: ?string, commit: ?string, root: ?string}
     */
    #[Computed]
    public function git(): array
    {
        return app(SystemInfoService::class)->git();
    }

    /**
     * @return array{
     *     in_use: bool,
     *     connected: bool,
     *     version: ?string,
     *     memory_used: ?int,
     *     memory_max: ?int,
     *     memory_policy: ?string,
     *     aof_enabled: ?bool,
     *     append_fsync: ?string,
     *     last_save_at: ?int,
     *     cache_keys: ?int,
     *     cache_database: ?int,
     *     sessions: ?int,
     *     session_database: ?int,
     *     active_locks: ?int
     * }
     */
    #[Computed]
    public function redisStats(): array
    {
        return app(SystemInfoService::class)->redisStats();
    }

    /**
     * @return array{
     *     driver: string,
     *     size_bytes: ?int,
     *     connections: ?int,
     *     max_connections: ?int,
     *     running: ?int,
     *     deadlocks: ?int
     * }
     */
    #[Computed]
    public function databaseStats(): array
    {
        return app(SystemInfoService::class)->databaseStats();
    }

    #[Computed]
    public function uptimeLabel(): string
    {
        $seconds = $this->server['uptime'];

        if ($seconds === null) {
            return __('Unknown');
        }

        $days = intdiv($seconds, 86400);
        $hours = intdiv($seconds % 86400, 3600);
        $minutes = intdiv($seconds % 3600, 60);

        if ($days > 0) {
            return __(':days d :hours h', ['days' => $days, 'hours' => $hours]);
        }

        if ($hours > 0) {
            return __(':hours h :minutes m', ['hours' => $hours, 'minutes' => $minutes]);
        }

        return __(':minutes m', ['minutes' => $minutes]);
    }

    #[Computed]
    public function loadLabel(): string
    {
        if ($this->server['load'] === []) {
            return __('Unavailable');
        }

        return implode(' / ', array_map(
            fn (float $value): string => number_format($value, 2),
            $this->server['load'],
        ));
    }

    #[Computed]
    public function cpuLabel(): string
    {
        return $this->server['cpus'] !== null
            ? (string) $this->server['cpus']
            : __('Unknown');
    }

    #[Computed]
    public function memoryLabel(): string
    {
        ['total' => $total, 'used' => $used] = $this->server['memory'];

        if ($total === null || $used === null) {
            return __('Unknown');
        }

        return $this->formatFileSizePair($used, $total);
    }

    #[Computed]
    public function memoryPercent(): ?int
    {
        ['total' => $total, 'used' => $used] = $this->server['memory'];

        if ($total === null || $used === null || $total <= 0) {
            return null;
        }

        return (int) round($used / $total * 100);
    }

    #[Computed]
    public function diskLabel(): string
    {
        ['total' => $total, 'used' => $used] = $this->server['disk'];

        if ($total === null || $used === null) {
            return __('Unknown');
        }

        return $this->formatFileSizePair((int) $used, (int) $total);
    }

    #[Computed]
    public function diskPercent(): ?int
    {
        ['total' => $total, 'used' => $used] = $this->server['disk'];

        if ($total === null || $used === null || $total <= 0) {
            return null;
        }

        return (int) round($used / $total * 100);
    }

    #[Computed]
    public function branchLabel(): string
    {
        return $this->git['branch'] ?? __('Detached or unknown');
    }

    #[Computed]
    public function environmentLabel(): string
    {
        return $this->application['environment'].($this->application['debug'] ? ' · '.__('debug') : '');
    }

    #[Computed]
    public function redisTitle(): string
    {
        $stats = $this->redisStats;

        if (! $stats['connected'] || $stats['version'] === null) {
            return __('Redis');
        }

        return __('Redis · :version', ['version' => $stats['version']]);
    }

    #[Computed]
    public function redisDescription(): ?string
    {
        $stats = $this->redisStats;

        if (! $stats['in_use']) {
            return __('Not in use');
        }

        if (! $stats['connected']) {
            return __('Disconnected');
        }

        $parts = [$this->redisPersistenceLabel];

        if ($this->redisPersistenceHint !== null) {
            $parts[] = $this->redisPersistenceHint;
        }

        return implode(' · ', $parts);
    }

    #[Computed]
    public function redisMemoryLabel(): string
    {
        $stats = $this->redisStats;

        if (! $stats['connected'] || $stats['memory_used'] === null) {
            return __('Unknown');
        }

        return $this->formatFileSize($stats['memory_used']);
    }

    #[Computed]
    public function redisMemoryHint(): ?string
    {
        $stats = $this->redisStats;

        if (! $stats['connected']) {
            return null;
        }

        $parts = [];

        if ($stats['memory_max'] !== null && $stats['memory_max'] > 0) {
            $parts[] = __('of :total', ['total' => $this->formatFileSize($stats['memory_max'])]);
        } else {
            $parts[] = __('No limit');
        }

        if ($stats['memory_policy'] !== null) {
            $parts[] = $stats['memory_policy'];
        }

        return implode(' · ', $parts);
    }

    #[Computed]
    public function redisPersistenceLabel(): string
    {
        $stats = $this->redisStats;

        if (! $stats['connected']) {
            return __('Unknown');
        }

        if ($stats['aof_enabled'] === true) {
            return $stats['append_fsync'] !== null
                ? __('AOF · :mode', ['mode' => $stats['append_fsync']])
                : 'AOF';
        }

        return ($stats['last_save_at'] ?? 0) > 0 ? 'RDB' : __('Off');
    }

    #[Computed]
    public function redisPersistenceHint(): ?string
    {
        $stats = $this->redisStats;

        if (! $stats['connected'] || $stats['last_save_at'] === null || $stats['last_save_at'] <= 0) {
            return null;
        }

        return __('Last save :time', [
            'time' => Carbon::createFromTimestamp($stats['last_save_at'])
                ->locale(app()->getLocale())
                ->diffForHumans(),
        ]);
    }

    #[Computed]
    public function redisCacheKeysLabel(): string
    {
        $stats = $this->redisStats;

        if (! $stats['connected'] || $stats['cache_keys'] === null) {
            return __('Unknown');
        }

        return number_format($stats['cache_keys']);
    }

    #[Computed]
    public function redisCacheKeysHint(): ?string
    {
        $stats = $this->redisStats;

        if (! $stats['connected'] || $stats['cache_keys'] === null || $stats['cache_database'] === null) {
            return null;
        }

        return __('Redis DB :database', ['database' => $stats['cache_database']]);
    }

    #[Computed]
    public function redisSessionsLabel(): string
    {
        $stats = $this->redisStats;

        if (! $stats['connected'] || $stats['sessions'] === null) {
            return __('Unknown');
        }

        return number_format($stats['sessions']);
    }

    #[Computed]
    public function redisSessionsHint(): ?string
    {
        $stats = $this->redisStats;

        if (! $stats['connected'] || $stats['sessions'] === null || $stats['session_database'] === null) {
            return null;
        }

        return __('Redis DB :database', ['database' => $stats['session_database']]);
    }

    #[Computed]
    public function redisLocksLabel(): string
    {
        $stats = $this->redisStats;

        if (! $stats['connected'] || $stats['active_locks'] === null) {
            return __('Unknown');
        }

        return number_format($stats['active_locks']);
    }

    #[Computed]
    public function databaseSizeLabel(): string
    {
        $stats = $this->databaseStats;

        if ($stats['size_bytes'] === null) {
            return __('Unknown');
        }

        return $this->formatFileSize($stats['size_bytes']);
    }

    #[Computed]
    public function databaseConnectionsLabel(): string
    {
        $stats = $this->databaseStats;

        if ($stats['connections'] === null) {
            return __('Unknown');
        }

        if ($stats['max_connections'] === null) {
            return number_format($stats['connections']);
        }

        return number_format($stats['connections']).' / '.number_format($stats['max_connections']);
    }

    #[Computed]
    public function databaseRunningLabel(): string
    {
        $stats = $this->databaseStats;

        return $stats['running'] !== null
            ? number_format($stats['running'])
            : __('Unknown');
    }

    #[Computed]
    public function databaseDeadlocksLabel(): string
    {
        $stats = $this->databaseStats;

        return $stats['deadlocks'] !== null
            ? number_format($stats['deadlocks'])
            : __('Unknown');
    }

    private function ensureAdmin(): void
    {
        abort_unless(auth()->user()?->is_admin, 403);
    }
}; ?>

<div @if ($autoRefresh) wire:poll.{{ $pollSeconds }}s.visible @endif>
    <x-page-header
        accent="green"
        :title="__('System info')"
        :subtitle="__('Deployed code, application versions and server health.')"
        :meta="__('Auto-refresh updates the data every :seconds seconds. Refresh now reloads immediately.', ['seconds' => $pollSeconds])"
    >
        <x-admin-auto-refresh-controls :poll-seconds="$pollSeconds" />
    </x-page-header>

    <section class="mt-8" aria-labelledby="server-heading">
        <div class="mb-4 flex items-center gap-2">
            <x-icon name="server" class="text-brand-coral size-5" />

            <x-ts-heading
                id="server-heading"
                size="lg"
                class="text-brand-green dark:text-brand-cream font-semibold"
            >
                {{ __('Server') }}
            </x-ts-heading>
        </div>

        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <x-stat-card
                :label="__('Uptime')"
                :value="$this->uptimeLabel"
                :hint="$this->server['os']"
                data-test="uptime-card"
            />

            <x-stat-card
                :label="__('Load average')"
                :value="$this->loadLabel"
                :hint="__(':count CPUs', ['count' => $this->cpuLabel])"
                data-test="load-card"
            />

            <x-stat-card
                :label="__('Memory')"
                :value="$this->memoryLabel"
                :hint="$this->memoryPercent !== null
                    ? __(':percent% used', ['percent' => $this->memoryPercent])
                    : __('Unknown')"
                data-test="memory-card"
            />

            <x-stat-card
                :label="__('Disk')"
                :value="$this->diskLabel"
                :hint="$this->diskPercent !== null
                    ? __(':percent% used · storage disk', ['percent' => $this->diskPercent])
                    : __('Unknown')"
                data-test="disk-card"
            />
        </div>
    </section>

    <section class="mt-8" aria-labelledby="data-services-heading">
        <div class="mb-4 flex items-center gap-2">
            <x-icon name="circle-stack" class="text-brand-coral size-5" />

            <x-ts-heading
                id="data-services-heading"
                size="lg"
                class="text-brand-green dark:text-brand-cream font-semibold"
            >
                {{ __('Database & Redis') }}
            </x-ts-heading>
        </div>

        <x-ts-card class="overflow-hidden p-0!" data-test="data-services-card">
            <div class="divide-brand-green/10 dark:divide-white/10 grid divide-y lg:grid-cols-2 lg:divide-x lg:divide-y-0">
                <x-stat-group
                    :title="$this->redisTitle"
                    :description="$this->redisDescription"
                    icon="server-stack"
                    tone="coral"
                >
                    <x-stat-row
                        :label="__('Memory')"
                        :value="$this->redisMemoryLabel"
                        :hint="$this->redisMemoryHint"
                        data-test="redis-memory-row"
                    />

                    <x-stat-row
                        :label="__('Cache keys')"
                        :value="$this->redisCacheKeysLabel"
                        :hint="$this->redisCacheKeysHint"
                        data-test="redis-cache-keys-row"
                    />

                    <x-stat-row
                        :label="__('Sessions')"
                        :value="$this->redisSessionsLabel"
                        :hint="$this->redisSessionsHint"
                        data-test="redis-sessions-row"
                    />

                    <x-stat-row
                        :label="__('Active locks')"
                        :value="$this->redisLocksLabel"
                        :hint="__('FTP, galleries, jobs and scheduler')"
                        data-test="redis-locks-row"
                    />
                </x-stat-group>

                <x-stat-group
                    :title="__('Database')"
                    :description="__('Tables size and connection pool')"
                    icon="circle-stack"
                    tone="sage"
                >
                    <x-stat-row
                        :label="__('Database size')"
                        :value="$this->databaseSizeLabel"
                        :hint="$this->databaseStats['size_bytes'] !== null ? __('Data + indexes') : null"
                        data-test="database-size-row"
                    />

                    <x-stat-row
                        :label="__('Connections')"
                        :value="$this->databaseConnectionsLabel"
                        :hint="$this->databaseStats['connections'] !== null ? __('Active / limit') : null"
                        data-test="database-connections-row"
                    />

                    <x-stat-row
                        :label="__('Active queries')"
                        :value="$this->databaseRunningLabel"
                        :hint="$this->databaseStats['running'] !== null ? __('Executing right now') : null"
                        data-test="database-running-row"
                    />

                    <x-stat-row
                        :label="__('Deadlocks')"
                        :value="$this->databaseDeadlocksLabel"
                        :hint="$this->databaseStats['deadlocks'] !== null ? __('Since database start') : null"
                        data-test="database-deadlocks-row"
                    />
                </x-stat-group>
            </div>
        </x-ts-card>
    </section>

    <section class="mt-8" aria-labelledby="deployment-heading">
        <div class="mb-4 flex items-center gap-2">
            <x-icon name="code-bracket" class="text-brand-coral size-5" />

            <x-ts-heading
                id="deployment-heading"
                size="lg"
                class="text-brand-green dark:text-brand-cream font-semibold"
            >
                {{ __('Deployment') }}
            </x-ts-heading>
        </div>

        <x-ts-card class="overflow-hidden p-0!" data-test="deployment-card">
            <div class="divide-brand-green/10 dark:divide-white/10 grid divide-y lg:grid-cols-3 lg:divide-x lg:divide-y-0">
                <x-stat-group :title="__('Code')" :description="__('Checked out git revision')" icon="code-bracket" tone="green">
                    <x-stat-row
                        :label="__('Branch')"
                        :value="$this->branchLabel"
                        data-test="branch-row"
                    />

                    <x-stat-row
                        :label="__('Commit')"
                        :value="$this->git['commit'] ?? __('Unknown')"
                        :hint="$this->git['root']"
                    />
                </x-stat-group>

                <x-stat-group :title="__('Framework')" :description="__('Application stack')" icon="cube" tone="coral">
                    <x-stat-row
                        :label="__('Laravel')"
                        :value="$this->application['laravel']"
                        data-test="laravel-row"
                    />

                    <x-stat-row
                        :label="__('PHP')"
                        :value="$this->application['php']"
                    />

                    <x-stat-row
                        :label="__('Environment')"
                        :value="$this->environmentLabel"
                        :hint="__('Locale :locale · :timezone', [
                            'locale' => $this->application['locale'],
                            'timezone' => $this->application['timezone'],
                        ])"
                    />
                </x-stat-group>

                <x-stat-group :title="__('Services')" :description="__('Backing services')" icon="server-stack" tone="sage">
                    <x-stat-row
                        :label="__('Database')"
                        :value="$this->runtime['database']['driver']"
                        :hint="$this->runtime['database']['version']"
                        data-test="database-row"
                    />

                    <x-stat-row
                        :label="__('Cache')"
                        :value="$this->runtime['cache']"
                    />

                    <x-stat-row
                        :label="__('Queue')"
                        :value="$this->runtime['queue']"
                    />

                    <x-stat-row
                        :label="__('Session')"
                        :value="$this->runtime['session']"
                    />

                    <x-stat-row
                        :label="__('Filesystem')"
                        :value="$this->runtime['filesystem']"
                    />
                </x-stat-group>
            </div>
        </x-ts-card>
    </section>
</div>
