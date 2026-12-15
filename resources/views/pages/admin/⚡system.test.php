<?php

use App\Models\User;
use App\Services\SystemInfoService;
use Illuminate\Database\Connection as DatabaseConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Redis\Connections\Connection as RedisConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['picstome.admin_emails' => ['admin@example.com']]);

    $this->admin = User::factory()->withPersonalTeam()->create([
        'email' => 'admin@example.com',
    ]);
});

it('allows an admin to view the system info page', function () {
    $git = app(SystemInfoService::class)->git();

    $response = actingAs($this->admin)
        ->get('/admin/system')
        ->assertOk()
        ->assertSee(app()->version())
        ->assertSee('System info')
        ->assertSee('Deployment')
        ->assertSee('Framework')
        ->assertSee('Services')
        ->assertSee('Server')
        ->assertSeeInOrder([
            'aria-labelledby="server-heading"',
            'aria-labelledby="data-services-heading"',
            'aria-labelledby="deployment-heading"',
        ], false)
        ->assertSee('Database & Redis')
        ->assertSee('Not in use')
        ->assertSee('Tables size and connection pool')
        ->assertSee('Laravel')
        ->assertSee('Uptime')
        ->assertSee('Load average')
        ->assertSee('Memory')
        ->assertSee('Disk')
        ->assertSee('Auto-refresh (5 s)')
        ->assertSee('Refresh now')
        ->assertSeeHtml('data-test="auto-refresh-toggle"')
        ->assertSeeHtml('wire:poll.5s.visible')
        ->assertSeeHtml('data-test="branch-row"')
        ->assertSeeHtml('data-test="laravel-row"')
        ->assertSeeHtml('data-test="data-services-card"')
        ->assertDontSeeHtml('data-test="redis-status-row"')
        ->assertSeeHtml('data-test="redis-sessions-row"')
        ->assertSeeHtml('data-test="database-size-row"')
        ->assertSeeHtml('data-test="uptime-card"');

    if ($git['branch'] !== null) {
        $response->assertSee($git['branch']);
    }
});

it('renders live redis and database metrics', function () {
    $this->app->instance(SystemInfoService::class, new class extends SystemInfoService
    {
        public function server(): array
        {
            return [
                'os' => 'Debian GNU/Linux 12 (bookworm)',
                'uptime' => 90061,
                'load' => [0.5, 0.4, 0.3],
                'cpus' => 4,
                'memory' => ['total' => 12541304504, 'used' => 3296387400],
                'disk' => ['total' => 103079215104, 'used' => 35487167283, 'free' => 67592047821],
            ];
        }

        public function redisStats(): array
        {
            return [
                'in_use' => true,
                'connected' => true,
                'version' => '7.2.4',
                'memory_used' => 1572864,
                'memory_max' => 2147483648,
                'memory_policy' => 'noeviction',
                'aof_enabled' => true,
                'append_fsync' => 'everysec',
                'last_save_at' => now()->subMinutes(5)->timestamp,
                'cache_keys' => 42,
                'cache_database' => 1,
                'sessions' => 27,
                'session_database' => 0,
                'active_locks' => 3,
            ];
        }

        public function databaseStats(): array
        {
            return [
                'driver' => 'mysql',
                'size_bytes' => 5242880,
                'connections' => 12,
                'max_connections' => 151,
                'running' => 2,
                'deadlocks' => 0,
            ];
        }
    });

    actingAs($this->admin)
        ->get('/admin/system')
        ->assertOk()
        ->assertSee('3.07/11.68 GB')
        ->assertSee('33.05/96 GB')
        ->assertSee('Redis · 7.2.4')
        ->assertSee('AOF · everysec · Last save')
        ->assertDontSeeHtml('data-test="redis-status-row"')
        ->assertDontSeeHtml('data-test="redis-persistence-row"')
        ->assertSee('1.5 MB')
        ->assertSee('of 2 GB · noeviction')
        ->assertSee('AOF · everysec')
        ->assertSee('Last save')
        ->assertSee('42')
        ->assertSee('Redis DB 1')
        ->assertSee('Sessions')
        ->assertSee('27')
        ->assertSee('Redis DB 0')
        ->assertSeeHtml('data-test="redis-sessions-row"')
        ->assertSee('3')
        ->assertSee('5 MB')
        ->assertSee('Data + indexes')
        ->assertSee('12 / 151')
        ->assertSee('Active / limit')
        ->assertSee('Active queries')
        ->assertSee('Executing right now')
        ->assertSee('Deadlocks')
        ->assertSee('Since database start')
        ->assertSeeHtml('data-test="database-running-row"')
        ->assertSeeHtml('data-test="database-deadlocks-row"');
});

it('reads redis stats from the configured connections', function () {
    config([
        'cache.default' => 'redis',
        'session.driver' => 'redis',
        'queue.default' => 'sync',
        'cache.prefix' => '',
        'database.redis.options.prefix' => 'picstome_database_',
    ]);

    $client = Mockery::mock();
    $client->shouldReceive('rawCommand')
        ->once()
        ->with('SCAN', '0', 'MATCH', '*', 'COUNT', '1000')
        ->andReturn([
            '0',
            [
                'picstome_database_'.str_repeat('a', 40),
                'picstome_database_ftp-account:7:scan',
                'picstome_database_gallery:1:photo-identity:abc',
                'picstome_database_framework/schedule-abc',
                'picstome_database_laravel_unique_job:hash:1',
            ],
        ]);
    $client->shouldReceive('rawCommand')
        ->once()
        ->with('SCAN', '0', 'MATCH', 'picstome_database_*', 'COUNT', '1000')
        ->andReturn([
            '0',
            [
                'picstome_database_'.str_repeat('b', 40),
                'picstome_database_'.str_repeat('c', 40),
                'picstome_database_ftp-account:7:scan',
                'picstome_database_short',
            ],
        ]);

    $default = Mockery::mock(RedisConnection::class);
    $default->shouldReceive('command')
        ->with('info')
        ->once()
        ->andReturn([
            'redis_version' => '7.2.4',
            'used_memory' => 1572864,
            'maxmemory' => 0,
            'maxmemory_policy' => 'noeviction',
            'aof_enabled' => 1,
            'rdb_last_save_time' => 1700000000,
        ]);
    $default->shouldReceive('command')
        ->with('config', ['get', 'appendfsync'])
        ->once()
        ->andReturn(['appendfsync' => 'everysec']);
    $default->shouldReceive('client')->twice()->andReturn($client);

    $cache = Mockery::mock(RedisConnection::class);
    $cache->shouldReceive('command')->with('dbsize')->once()->andReturn(42);

    Redis::shouldReceive('connection')->with('default')->andReturn($default);
    Redis::shouldReceive('connection')->with('cache')->andReturn($cache);

    $stats = app(SystemInfoService::class)->redisStats();

    expect($stats)->toMatchArray([
        'in_use' => true,
        'connected' => true,
        'version' => '7.2.4',
        'memory_used' => 1572864,
        'memory_max' => 0,
        'memory_policy' => 'noeviction',
        'aof_enabled' => true,
        'append_fsync' => 'everysec',
        'last_save_at' => 1700000000,
        'cache_keys' => 42,
        'cache_database' => 1,
        'sessions' => 2,
        'session_database' => 0,
        'active_locks' => 4,
    ]);
});

it('reports redis as unavailable when the connection fails', function () {
    config([
        'cache.default' => 'redis',
        'session.driver' => 'array',
        'queue.default' => 'sync',
    ]);

    Redis::shouldReceive('connection')->andThrow(new RuntimeException('Redis down'));

    $stats = app(SystemInfoService::class)->redisStats();

    expect($stats['in_use'])->toBeTrue()
        ->and($stats['connected'])->toBeFalse()
        ->and($stats['version'])->toBeNull()
        ->and($stats['cache_keys'])->toBeNull();
});

it('reads mysql database stats', function () {
    $originalDefault = config('database.default');
    config(['database.default' => 'mysql']);

    $connection = Mockery::mock(DatabaseConnection::class);
    $connection->shouldReceive('getDriverName')->andReturn('mysql');
    $connection->shouldReceive('selectOne')->andReturnUsing(function (string $query): ?object {
        return match (true) {
            str_contains($query, 'information_schema') => (object) ['size' => '5242880'],
            str_contains($query, 'Threads_connected') => (object) ['Variable_name' => 'Threads_connected', 'Value' => '12'],
            str_contains($query, 'Threads_running') => (object) ['Variable_name' => 'Threads_running', 'Value' => '2'],
            str_contains($query, 'Innodb_deadlocks') => (object) ['Variable_name' => 'Innodb_deadlocks', 'Value' => '0'],
            str_contains($query, 'max_connections') => (object) ['Variable_name' => 'max_connections', 'Value' => '151'],
            default => null,
        };
    });

    DB::shouldReceive('connection')->andReturn($connection);

    $stats = app(SystemInfoService::class)->databaseStats();
    config(['database.default' => $originalDefault]);

    expect($stats)->toBe([
        'driver' => 'mysql',
        'size_bytes' => 5242880,
        'connections' => 12,
        'max_connections' => 151,
        'running' => 2,
        'deadlocks' => 0,
    ]);
});

it('returns null database metrics when the driver is not mysql', function () {
    config(['database.default' => 'sqlite']);

    $stats = app(SystemInfoService::class)->databaseStats();

    expect($stats)->toBe([
        'driver' => 'sqlite',
        'size_bytes' => null,
        'connections' => null,
        'max_connections' => null,
        'running' => null,
        'deadlocks' => null,
    ]);
});

it('forbids access to the system info page for non-admins', function () {
    $user = User::factory()->withPersonalTeam()->create([
        'email' => 'user@example.com',
    ]);

    actingAs($user)->get('/admin/system')->assertForbidden();
});

it('reads the branch and commit of a git checkout', function () {
    $root = systemInfoFixtureRepo(fn () => [
        'HEAD' => "ref: refs/heads/main\n",
        'refs/heads/main' => "0123456789abcdef0123456789abcdef01234567\n",
    ]);

    $info = app(SystemInfoService::class)->git($root);

    expect($info['branch'])->toBe('main')
        ->and($info['commit'])->toBe('0123456789')
        ->and($info['root'])->toBe($root);
});

it('falls back to the detached commit when the checkout has no branch', function () {
    $root = systemInfoFixtureRepo(fn () => [
        'HEAD' => "abcdef0123456789abcdef0123456789abcdef01\n",
    ]);

    $info = app(SystemInfoService::class)->git($root);

    expect($info['branch'])->toBeNull()
        ->and($info['commit'])->toBe('abcdef0123');
});

it('returns nulls when the checkout has no HEAD', function () {
    $root = systemInfoFixtureRepo(fn () => []);

    $info = app(SystemInfoService::class)->git($root);

    expect($info['branch'])->toBeNull()
        ->and($info['commit'])->toBeNull()
        ->and($info['root'])->toBe($root);
});

it('returns nulls when there is no git checkout', function () {
    $root = systemInfoFixtureRepo(fn () => [], withGit: false);

    $info = app(SystemInfoService::class)->git($root);

    expect($info)->toBe(['branch' => null, 'commit' => null, 'root' => null]);
});

it('reports the framework, runtime and host metrics', function () {
    $service = app(SystemInfoService::class);

    expect($service->application())
        ->laravel->toBe(app()->version())
        ->php->toBe(PHP_VERSION)
        ->environment->toBe(app()->environment())
        ->and($service->runtime())->toHaveKeys(['database', 'cache', 'queue', 'session', 'filesystem'])
        ->and($service->server())->toHaveKeys(['os', 'uptime', 'load', 'cpus', 'memory', 'disk']);
});

it('refreshes the values when the refresh action runs', function () {
    $component = Livewire::actingAs($this->admin)
        ->test('pages::admin.system')
        ->assertSet('autoRefresh', true)
        ->assertSet('pollSeconds', 5)
        ->assertSeeHtml('wire:poll.5s.visible')
        ->call('refresh')
        ->assertHasNoErrors();

    $component->set('autoRefresh', false)
        ->assertDontSeeHtml('wire:poll.5s.visible');
});

it('keeps the system info link in the admin menu', function () {
    expect(route('admin.system'))->toContain('/admin/system');
});

/**
 * Build a throwaway directory, optionally holding a `.git` folder with the
 * given files.
 *
 * @param  callable(): array<string, string>  $files
 */
function systemInfoFixtureRepo(callable $files, bool $withGit = true): string
{
    $root = sys_get_temp_dir().'/picstome-system-info-'.bin2hex(random_bytes(6));
    mkdir($root, 0777, true);

    if ($withGit) {
        mkdir($root.'/.git/refs/heads', 0777, true);
    }

    foreach ($files() as $path => $contents) {
        $target = $root.'/.git/'.$path;

        if (! is_dir(dirname($target))) {
            mkdir(dirname($target), 0777, true);
        }

        file_put_contents($target, $contents);
    }

    $GLOBALS['systemInfoFixtureRoots'][] = $root;

    return $root;
}

function systemInfoFixtureCleanup(): void
{
    foreach ($GLOBALS['systemInfoFixtureRoots'] ?? [] as $root) {
        if (! is_dir($root)) {
            continue;
        }

        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        rmdir($root);
    }

    $GLOBALS['systemInfoFixtureRoots'] = [];
}

afterEach(fn () => systemInfoFixtureCleanup());
