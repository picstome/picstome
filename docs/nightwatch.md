# Nightwatch

[Laravel Nightwatch](https://nightwatch.laravel.com) is the production monitoring
service (requests, jobs, scheduled tasks, exceptions and logs). It is only
active in production; tests and local development run with it disabled.

## How it is wired

The `laravel/nightwatch` package is always installed, and its service provider
registers a `nightwatch` log channel automatically. Nothing was added to
`config/logging.php`: the package injects the channel in
`NightwatchServiceProvider::registerLogger()`.

Whether Nightwatch actually does anything is controlled by a single flag:

| Environment | `NIGHTWATCH_ENABLED` | Where it is set |
| - | - | - |
| Production | `true` | server `.env` |
| Local | `false` | `.env` |
| Tests | `false` | `phpunit.xml` |

With `NIGHTWATCH_ENABLED=false` the provider returns early, `shouldCaptureLogs()`
returns `false`, and the log handler is inert: no data is buffered and no
connection is attempted. This is why tests do not need an agent and why adding
the channel to the log stack locally is harmless.

## Enabling it in production

```env
NIGHTWATCH_ENABLED=true
NIGHTWATCH_TOKEN=<environment token from the Nightwatch dashboard>
```

The **agent** must also be running, otherwise no data reaches Nightwatch:

```bash
php artisan nightwatch:agent
```

Run it under a process monitor (Forge, Supervisor, Docker) so it survives
deploys. The agent listens on `127.0.0.1:2407` by default; if you host several
applications on one server, give each one its own port via
`NIGHTWATCH_INGEST_URI` and `--listen-on`.

Check it with:

```bash
php artisan nightwatch:status
```

The command exits non-zero when the agent cannot accept connections.

## Deploy tracking

Nightwatch tags every request, job and exception with the current deploy ID so
issues show `first_seen_deploy` / `last_seen_deploy`. Set `NIGHTWATCH_DEPLOY` in
the production `.env` on every deploy (a short git SHA is ideal) and notify the
dashboard:

```bash
$PHP_BINARY artisan nightwatch:deploy "$NIGHTWATCH_DEPLOY" --ref="$NIGHTWATCH_DEPLOY"
```

Because the deployment builds the config cache before switching the current
version, pass the SHA directly to `config:cache`. This avoids editing `.env`
in place:

```bash
DEPLOY_SHA="$(git rev-parse --short HEAD)"
NIGHTWATCH_DEPLOY="$DEPLOY_SHA" $PHP_BINARY artisan config:cache
```

The cached config then carries the deploy ID for PHP-FPM and queue workers.
If config caching is not enabled, set `NIGHTWATCH_DEPLOY` in `.env` instead
(atomically, without printing the file).

Then send the deployment marker in the **after setting the current version**
hook alongside the other service restarts:

```bash
DEPLOY_SHA="$(git rev-parse --short HEAD)"
$PHP_BINARY artisan nightwatch:deploy "$DEPLOY_SHA" --ref="$DEPLOY_SHA"
sudo -S service php8.5-fpm restart
$PHP_BINARY artisan queue:restart
$PHP_BINARY artisan honeybadger:deploy
```

## Capturing logs

Log capture is separate from request/job monitoring: logs only reach Nightwatch
if the `nightwatch` channel is part of the configured stack. The recommended
setup keeps the local file channel and appends Nightwatch:

```env
LOG_CHANNEL=stack
LOG_STACK=single,nightwatch
```

Using `LOG_CHANNEL=nightwatch` instead sends logs **only** to Nightwatch. Do not
do that here: it drops `storage/logs/laravel.log`, which is our fallback when
the remote service is unreachable, and it silently loses logs from executions
that Nightwatch does not sample.

## Log level

Nightwatch resolves its level in this order:

1. `NIGHTWATCH_LOG_LEVEL`
2. Laravel's `LOG_LEVEL`
3. `debug`

Set `NIGHTWATCH_LOG_LEVEL=warning` to keep `debug`/`info` noise out of the
dashboard while the local file still records everything.

## Quota and filtering

The free plan has a fixed monthly event budget. Database-cache reads/writes and
session/queue queries used to consume most of it, especially because the
database cache emits a query for every operation.

The application therefore:

- sets `NIGHTWATCH_IGNORE_CACHE_EVENTS=true` and
  `NIGHTWATCH_LOG_LEVEL=warning` in production (see `.env.example`);
- rejects queries touching `cache`, `cache_locks`, `sessions` and `jobs` in
  `AppServiceProvider` via `Nightwatch::rejectQueries()`;
- samples `GET /galleries/{gallery}/uploads/status` at 1 % (it is polled while
  uploading);
- samples Livewire update requests at 5 % via
  `SampleNoisyNightwatchRequests`.

Exceptions keep the configured `NIGHTWATCH_EXCEPTION_SAMPLE_RATE=1.0`, so they
are still captured even when the parent request was not sampled.

## Redaction

Nightwatch stores the request URL and headers for 90 days. Bearer-style tokens
in path segments are masked as `[redacted]` by `Nightwatch::redactRequests()`
for:

- `/i/{token}` and `/i/{token}/pdf` (public invoice links)
- `/auth/magic/{token}` (magic login)
- `/reset-password/{token}` (password reset)

A `Referer` header pointing at one of those URLs is redacted the same way.

## Performance thresholds

Thresholds are dashboard settings (Nightwatch → **Settings → Thresholds**),
not application config. The current Free plan allows **one route threshold per
application**; it is configured as:

| Type | Route / job | Threshold | Status |
| - | - | - | - |
| Route | `GET /galleries/{gallery}` | 1000 ms | Active |
| Route | `POST /galleries/{gallery}/uploads/complete` | 2000 ms | Requires paid plan |
| Route | `POST /api/v1/photos/complete` | 1500 ms | Requires paid plan |
| Route | `POST /galleries/{gallery}/uploads/sign` | 1000 ms | Requires paid plan |
| Job | `ProcessPhoto` | 5000 ms | PRO+ |
| Job | `WarmPhotoCdn` | 8000 ms | PRO+ |
| Job | `DeletePhotoFiles` | 10000 ms | PRO+ |

## Sampling

Sampling is applied **per execution context**, not per event. A request,
command or scheduled task is either sampled in — and then every query, job, log
and exception inside it is captured — or sampled out, and nothing from it is
captured. It is not "10% of the events".

Recommended starting point:

```env
NIGHTWATCH_REQUEST_SAMPLE_RATE=0.1
NIGHTWATCH_EXCEPTION_SAMPLE_RATE=1.0
NIGHTWATCH_COMMAND_SAMPLE_RATE=1.0
NIGHTWATCH_SCHEDULED_TASK_SAMPLE_RATE=1.0
```

Why those values in this application:

- **Requests at 0.1**: this is the traffic that burns the monthly quota. 10% is
  enough to profile performance, and the remaining 90% still shows up in
  aggregate counts.
- **Exceptions at 1.0**: this is the important one. Exception capture is
  independent of request sampling — with the default `1.0`, a request that
  throws is captured **even if it was sampled out**. Setting
  `NIGHTWATCH_EXCEPTION_SAMPLE_RATE=0` would tie errors to the 10% and you would
  silently miss 90% of them. Do not do that.
- **Commands and scheduled tasks at 1.0**: their volume is tiny (a handful of
  `dailyAt` tasks plus a `everyMinute` heartbeat) and they are exactly where
  silent failures hurt — a broken archive or FTP ingest job that never runs is
  invisible otherwise.
- **Jobs are not sampled by this setting.** Queued jobs are captured through
  their parent execution context (the request, command or scheduled task that
  dispatched them), so `WarmPhotoCdn`, `ProcessPhoto` and friends follow the
  rate of whatever triggered them.

Sampling only affects data sent to Nightwatch: `storage/logs/laravel.log` keeps
recording everything, which is another reason to keep the stack channel.

Do not enable Nightwatch in tests: every test would attempt to buffer and flush
events to an agent that is not there.

## Failure behaviour

When the agent is not running but Nightwatch is enabled, writing a log emits a
`stream_socket_client(): Unable to connect to tcp://127.0.0.1:2407` PHP warning;
the request itself still succeeds. The ingest timeouts are short (0.5s), so a
down agent does not stall responses for long.
