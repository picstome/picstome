<?php

namespace App\Services;

use Illuminate\Redis\Connections\Connection as RedisConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use PDO;
use Throwable;

/**
 * Collects read-only runtime and server information for the admin dashboard.
 *
 * Everything here is best-effort: any value that cannot be read (non-Linux
 * hosts, missing git checkout, restricted PDO driver) falls back to null so
 * the page keeps rendering instead of failing.
 */
class SystemInfoService
{
    /**
     * Git branch, commit and the repository root that produced the checkout.
     *
     * Detached HEADs (a CI checkout) report a branch of null, so callers must
     * treat both values as optional. The root is injectable to keep the parsing
     * testable against a fixture directory.
     *
     * @return array{branch: ?string, commit: ?string, root: ?string}
     */
    public function git(?string $root = null): array
    {
        $root ??= base_path();
        $gitDir = $this->resolveGitDir($root);

        if ($gitDir === null) {
            return ['branch' => null, 'commit' => null, 'root' => null];
        }

        $head = $this->readFile($gitDir.'/HEAD');

        if ($head === null) {
            return ['branch' => null, 'commit' => null, 'root' => $root];
        }

        $head = trim($head);

        if (str_starts_with($head, 'ref:')) {
            $ref = trim(substr($head, 4));
            $branch = str_starts_with($ref, 'refs/heads/') ? substr($ref, 11) : $ref;

            return [
                'branch' => $branch,
                'commit' => $this->resolveRef($gitDir, $ref),
                'root' => $root,
            ];
        }

        return [
            'branch' => null,
            'commit' => substr($head, 0, 10) ?: null,
            'root' => $root,
        ];
    }

    /**
     * Framework and runtime versions.
     *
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
    public function application(): array
    {
        return [
            'laravel' => app()->version(),
            'php' => PHP_VERSION,
            'environment' => app()->environment(),
            'debug' => (bool) config('app.debug'),
            'timezone' => (string) config('app.timezone'),
            'locale' => app()->getLocale(),
            'url' => (string) config('app.url'),
        ];
    }

    /**
     * Storage, cache, queue and database configuration in use.
     *
     * @return array{
     *     database: array{driver: string, version: ?string},
     *     cache: string,
     *     queue: string,
     *     session: string,
     *     filesystem: string
     * }
     */
    public function runtime(): array
    {
        return [
            'database' => [
                'driver' => (string) config('database.default'),
                'version' => $this->databaseVersion(),
            ],
            'cache' => (string) config('cache.default'),
            'queue' => (string) config('queue.default'),
            'session' => (string) config('session.driver'),
            'filesystem' => (string) config('filesystems.default'),
        ];
    }

    /**
     * Redis health, memory, persistence and key counts.
     *
     * Redis is only probed when one of the app drivers uses it, so local and
     * test setups that stay on database/array drivers do not open a connection.
     * Every metric is best-effort: an outage leaves the page rendering with the
     * unavailable state instead of failing the request.
     *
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
    public function redisStats(): array
    {
        $cacheConnection = (string) config('cache.stores.redis.connection', 'cache');
        $sessionConnection = (string) (config('session.connection') ?: 'default');
        $inUse = in_array('redis', [
            config('cache.default'),
            config('session.driver'),
            config('queue.default'),
        ], true);

        $stats = [
            'in_use' => $inUse,
            'connected' => false,
            'version' => null,
            'memory_used' => null,
            'memory_max' => null,
            'memory_policy' => null,
            'aof_enabled' => null,
            'append_fsync' => null,
            'last_save_at' => null,
            'cache_keys' => null,
            'cache_database' => $this->redisDatabase($cacheConnection),
            'sessions' => null,
            'session_database' => config('session.driver') === 'redis'
                ? $this->redisDatabase($sessionConnection)
                : null,
            'active_locks' => null,
        ];

        if (! $inUse) {
            return $stats;
        }

        try {
            $connection = Redis::connection('default');
            $info = $this->parseRedisInfo($connection->command('info'));

            $stats['connected'] = true;
            $stats['version'] = $this->stringOrNull($info['redis_version'] ?? null);
            $stats['memory_used'] = $this->intOrNull($info['used_memory'] ?? null);
            $stats['memory_max'] = $this->intOrNull($info['maxmemory'] ?? null);
            $stats['memory_policy'] = $this->stringOrNull($info['maxmemory_policy'] ?? null);
            $stats['aof_enabled'] = isset($info['aof_enabled'])
                ? (bool) (int) $info['aof_enabled']
                : null;
            $stats['last_save_at'] = $this->intOrNull($info['rdb_last_save_time'] ?? null);

            try {
                $stats['append_fsync'] = $this->redisConfigValue($connection, 'appendfsync');
            } catch (Throwable) {
                // A restricted Redis user may not allow CONFIG GET.
            }

            try {
                $stats['active_locks'] = $this->countRedisLocks($connection);
            } catch (Throwable) {
                // Leave the lock counter unknown rather than hide the rest.
            }
        } catch (Throwable) {
            return $stats;
        }

        if (config('cache.default') === 'redis') {
            try {
                $stats['cache_keys'] = (int) Redis::connection($cacheConnection)->command('dbsize');
            } catch (Throwable) {
                // Leave cache key count unknown.
            }
        }

        if (config('session.driver') === 'redis') {
            try {
                $stats['sessions'] = $this->countRedisSessions(Redis::connection($sessionConnection));
            } catch (Throwable) {
                // Leave session count unknown.
            }
        }

        return $stats;
    }

    /**
     * MySQL/MariaDB table size and connection-pool usage.
     *
     * The size is data + index bytes reported by information_schema; it does
     * not include redo logs or binlogs. Other drivers return null metrics.
     *
     * @return array{
     *     driver: string,
     *     size_bytes: ?int,
     *     connections: ?int,
     *     max_connections: ?int,
     *     running: ?int,
     *     deadlocks: ?int
     * }
     */
    public function databaseStats(): array
    {
        $stats = [
            'driver' => (string) config('database.default'),
            'size_bytes' => null,
            'connections' => null,
            'max_connections' => null,
            'running' => null,
            'deadlocks' => null,
        ];

        try {
            $connection = DB::connection();

            if ($connection->getDriverName() !== 'mysql') {
                return $stats;
            }

            $size = $connection->selectOne(
                'select sum(data_length + index_length) as size from information_schema.tables where table_schema = database()'
            );

            if ($size !== null) {
                $row = (array) $size;
                $stats['size_bytes'] = $this->intOrNull($row['size'] ?? null) ?? 0;
            }

            $statuses = [
                'Threads_connected' => 'connections',
                'Threads_running' => 'running',
                'Innodb_deadlocks' => 'deadlocks',
            ];

            foreach ($statuses as $variable => $key) {
                $status = $connection->selectOne("show global status like '{$variable}'");

                if ($status !== null) {
                    $row = (array) $status;
                    $stats[$key] = $this->intOrNull($row['Value'] ?? $row['value'] ?? null);
                }
            }

            $variables = $connection->selectOne("show global variables like 'max_connections'");

            if ($variables !== null) {
                $row = (array) $variables;
                $stats['max_connections'] = $this->intOrNull($row['Value'] ?? $row['value'] ?? null);
            }
        } catch (Throwable) {
            // Keep null metrics when the database restricts these queries.
        }

        return $stats;
    }

    /**
     * Host metrics read from the Linux proc filesystem.
     *
     * @return array{
     *     os: ?string,
     *     uptime: ?int,
     *     load: list<float>,
     *     cpus: ?int,
     *     memory: array{total: ?int, used: ?int},
     *     disk: array{total: ?float, used: ?float, free: ?float}
     * }
     */
    public function server(): array
    {
        return [
            'os' => $this->osName(),
            'uptime' => $this->uptime(),
            'load' => $this->loadAverage(),
            'cpus' => $this->cpuCount(),
            'memory' => $this->memory(),
            'disk' => $this->disk(),
        ];
    }

    /**
     * Resolve the real git directory, following the `gitdir:` pointer used by
     * worktrees and submodules.
     */
    protected function resolveGitDir(string $root): ?string
    {
        $path = $root.'/.git';

        if (! is_readable($path)) {
            return null;
        }

        if (is_dir($path)) {
            return $path;
        }

        $contents = $this->readFile($path);

        if ($contents === null || ! preg_match('/^gitdir:\s*(.+)$/m', trim($contents), $matches)) {
            return null;
        }

        $gitDir = trim($matches[1]);

        if (! str_starts_with($gitDir, '/')) {
            $gitDir = $root.'/'.$gitDir;
        }

        return is_dir($gitDir) ? $gitDir : null;
    }

    /**
     * Read a ref from the loose refs, the worktree base or packed-refs.
     */
    protected function resolveRef(string $gitDir, string $ref): ?string
    {
        $base = $this->commonDir($gitDir);

        foreach ([$gitDir.'/'.$ref, $base.'/'.$ref] as $file) {
            $value = $this->readFile($file);

            if ($value !== null && trim($value) !== '') {
                return substr(trim($value), 0, 10);
            }
        }

        $packed = $this->readFile($base.'/packed-refs');

        if ($packed !== null && preg_match('/^([0-9a-f]{40})\s+'.preg_quote($ref, '/').'/m', $packed, $matches)) {
            return substr($matches[1], 0, 10);
        }

        return null;
    }

    /**
     * Shared git directory for worktrees (`commondir` file), if present.
     */
    protected function commonDir(string $gitDir): string
    {
        $common = $this->readFile($gitDir.'/commondir');

        if ($common === null || trim($common) === '') {
            return $gitDir;
        }

        $path = trim($common);

        return str_starts_with($path, '/') ? $path : $gitDir.'/'.$path;
    }

    protected function databaseVersion(): ?string
    {
        try {
            $version = (string) app('db')->connection()->getPdo()
                ->getAttribute(PDO::ATTR_SERVER_VERSION);

            return $version !== '' ? $version : null;
        } catch (Throwable) {
            return null;
        }
    }

    protected function osName(): ?string
    {
        $release = $this->readFile('/etc/os-release');

        if ($release === null) {
            return PHP_OS_FAMILY;
        }

        if (preg_match('/^PRETTY_NAME="?([^"\n]+)"?/m', $release, $matches)) {
            return trim($matches[1]);
        }

        return PHP_OS_FAMILY;
    }

    protected function uptime(): ?int
    {
        $contents = $this->readFile('/proc/uptime');

        if ($contents === null) {
            return null;
        }

        return (int) floor((float) explode(' ', trim($contents))[0]);
    }

    /**
     * @return list<float>
     */
    protected function loadAverage(): array
    {
        if (! function_exists('sys_getloadavg')) {
            return [];
        }

        $load = sys_getloadavg();

        if (! is_array($load)) {
            return [];
        }

        return array_map(fn ($value): float => round((float) $value, 2), array_values($load));
    }

    protected function cpuCount(): ?int
    {
        $cpuinfo = $this->readFile('/proc/cpuinfo');

        if ($cpuinfo === null) {
            return null;
        }

        $count = preg_match_all('/^processor\s*:/m', $cpuinfo);

        return $count > 0 ? $count : null;
    }

    /**
     * @return array{total: ?int, used: ?int}
     */
    protected function memory(): array
    {
        $meminfo = $this->readFile('/proc/meminfo');

        if ($meminfo === null) {
            return ['total' => null, 'used' => null];
        }

        preg_match('/^MemTotal:\s+(\d+)\s+kB/m', $meminfo, $total);
        preg_match('/^MemAvailable:\s+(\d+)\s+kB/m', $meminfo, $available);

        if (! isset($total[1])) {
            return ['total' => null, 'used' => null];
        }

        $totalBytes = (int) $total[1] * 1024;
        $availableBytes = isset($available[1]) ? (int) $available[1] * 1024 : null;

        return [
            'total' => $totalBytes,
            'used' => $availableBytes !== null ? $totalBytes - $availableBytes : null,
        ];
    }

    /**
     * @return array{total: ?float, used: ?float, free: ?float}
     */
    protected function disk(): array
    {
        $path = storage_path();

        try {
            $total = disk_total_space($path);
            $free = disk_free_space($path);
        } catch (Throwable) {
            return ['total' => null, 'used' => null, 'free' => null];
        }

        if ($total === false || $free === false) {
            return ['total' => null, 'used' => null, 'free' => null];
        }

        return [
            'total' => (float) $total,
            'used' => (float) ($total - $free),
            'free' => (float) $free,
        ];
    }

    protected function redisDatabase(string $connection): ?int
    {
        return $this->intOrNull(config("database.redis.{$connection}.database"));
    }

    /**
     * @return array<string, mixed>
     */
    protected function parseRedisInfo(mixed $info): array
    {
        if (is_array($info)) {
            return $info;
        }

        if (! is_string($info)) {
            return [];
        }

        $parsed = [];

        foreach (preg_split('/\r\n|\n|\r/', $info) ?: [] as $line) {
            if ($line === '' || str_starts_with($line, '#') || ! str_contains($line, ':')) {
                continue;
            }

            [$key, $value] = explode(':', $line, 2);
            $parsed[trim($key)] = trim($value);
        }

        return $parsed;
    }

    protected function redisConfigValue(RedisConnection $connection, string $key): ?string
    {
        $result = $connection->command('config', ['get', $key]);

        if (is_array($result)) {
            $value = $result[$key] ?? reset($result);

            return $this->stringOrNull($value);
        }

        return $this->stringOrNull($result);
    }

    /**
     * Scan Redis keys without blocking the server with KEYS.
     *
     * @return array<string, true>|null
     */
    protected function scanRedisKeys(RedisConnection $connection, string $match): ?array
    {
        $client = $connection->client();

        if (! is_object($client) || ! is_callable([$client, 'rawCommand'])) {
            return null;
        }

        $found = [];
        $cursor = '0';

        do {
            $reply = $client->rawCommand('SCAN', $cursor, 'MATCH', $match, 'COUNT', '1000');

            if (! is_array($reply) || count($reply) < 2) {
                break;
            }

            $cursor = (string) $reply[0];

            foreach ((array) $reply[1] as $key) {
                $found[(string) $key] = true;
            }
        } while ($cursor !== '0');

        return $found;
    }

    /**
     * Count active lock keys in the default Redis connection.
     *
     * Laravel stores locks as regular Redis keys, so there is no native
     * "locks" metric. The recognised prefixes mirror the app's Cache::lock()
     * names, unique jobs, withoutOverlapping schedules and Laravel's unique
     * job lock.
     */
    protected function countRedisLocks(RedisConnection $connection): ?int
    {
        $keys = $this->scanRedisKeys($connection, '*');

        if ($keys === null) {
            return null;
        }

        $count = 0;

        foreach (array_keys($keys) as $key) {
            if ($this->isLockKey($key)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Count live session keys in the Redis connection used by sessions.
     *
     * Session IDs are 40 alphanumeric characters generated by
     * Illuminate\Session\Store. Counting them by that shape distinguishes
     * sessions from lock and queue keys that share the same Redis database.
     */
    protected function countRedisSessions(RedisConnection $connection): ?int
    {
        $prefix = (string) config('database.redis.options.prefix', '')
            .(string) (config('session.prefix') ?: config('cache.prefix', ''));

        $keys = $this->scanRedisKeys($connection, $prefix.'*');

        if ($keys === null) {
            return null;
        }

        $pattern = '/^'.preg_quote($prefix, '/').'[A-Za-z0-9]{40}$/';
        $count = 0;

        foreach (array_keys($keys) as $key) {
            if (preg_match($pattern, $key) === 1) {
                $count++;
            }
        }

        return $count;
    }

    protected function isLockKey(string $key): bool
    {
        return str_contains($key, 'framework/schedule-')
            || str_contains($key, 'laravel_unique_job:')
            || (str_contains($key, 'ftp-account:') && (str_ends_with($key, ':scan') || str_ends_with($key, ':active-gallery')))
            || (str_contains($key, 'gallery:') && str_contains($key, ':photo-identity:'));
    }

    protected function intOrNull(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        return is_numeric($value) ? (int) $value : null;
    }

    protected function stringOrNull(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $string = (string) $value;

        return $string !== '' ? $string : null;
    }

    protected function readFile(string $path): ?string
    {
        if (! is_file($path) || ! is_readable($path)) {
            return null;
        }

        $contents = @file_get_contents($path);

        return $contents === false ? null : $contents;
    }
}
