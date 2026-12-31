# Development and Deploy Rules

These rules are mandatory for every change. `AGENTS.md` contains the short
version for coding agents; this document is the source of truth.

## Start of every development

Run this before touching any file for a new task:

1. **Update the repository.** `git fetch origin --prune`, switch to `main` and
   fast-forward it (`git pull --ff-only`). Never start work from a stale copy of
   `main`.
2. **Create one unique branch for that development**, from the updated `main`:
   `feat/<issue>-<short-slug>`, `fix/<issue>-<short-slug>` or
   `chore/<short-slug>`. One branch per task and one task per branch. Work in
   the main working copy (`/root/projects/picstome`); do **not** create a git
   worktree for it unless the maintainer asks for one.
3. **Point the test environment at `devel.picstome.com`.** Confirm `.env` has
   `APP_URL=https://devel.picstome.com` and
   `ASSET_URL=https://devel.picstome.com`, and that the local web server is
   serving this working copy (not a worktree or another branch), so the
   maintainer can test the current branch at <https://devel.picstome.com>.
   Rebuild assets (`npm run build` or `npm run dev`) when the change touches the
   frontend.
4. Keep the branch local until the maintainer authorizes a commit or push (see
   below).

## Branches and pull requests

- Work on a feature/fix branch. Never commit directly to `main`.
- Open a PR and link the related issue.
- Keep PRs reviewable; include screenshots or a short video for UI changes.
- `main` must require the `ci` and `quality` checks before merging.

## Ask before publishing

**Never commit, push, open a pull request, merge or deploy without asking
the maintainer first.** Working on a branch and running the checks locally is
always fine, but publishing to the remote is a decision of the maintainer.

- Ask for permission before the first `git commit` of a change.
- Ask for permission before every `git push`, including to a feature branch.
- Ask for permission before opening a pull request, and say which branch it
  targets and which issue it closes.
- Ask for permission before merging a pull request, even when `ci` and
  `quality` are green. Green checks are a requirement to merge, not a
  permission to merge.
- Ask for permission before deploying, running a destructive command against
  a production database or applying a migration outside the development
  environment.

The maintainer reviews the diff, decides when the work is published and
decides when it reaches `main`. Report the state of the work and wait.

## Definition of done

- Code follows Laravel, Livewire and TallStackUI conventions already used in the app.
- Inline documentation explains non-obvious domain rules, jobs, services,
  migrations and public component props.
- DRY has been reviewed: reuse existing services, traits and components before
  adding new logic.
- New behavior has tests, including a regression test for the bug/feature.
- `vendor/bin/pint --dirty` passes.
- `composer test` passes (full Pest suite, capped at 2 parallel workers).
- `npm run build` passes when frontend assets changed.
- Migrations have a working `down()` and have been tested with fresh + rollback.
- External services and storage are faked in tests. Never rely on a real S3
  bucket, FTP server or queue in CI.
- Destructive data operations require `--dry-run` plus an explicit `--force`
  (or equivalent) and are documented in the PR.
- Feature-specific technical docs are added under `docs/` when the feature has
  data migration, concurrency, rollback or operational requirements.
- User-facing changes have been checked against `docs.picstome.com`
  (`picstome/docs`). Update the English and Spanish pages, or add a new article.
  If no public docs change is needed, state it in the PR.

## Public documentation (docs.picstome.com)

The public help center is a separate repository, [`picstome/docs`](https://github.com/picstome/docs),
built with Astro Starlight.

- Every user-facing change must be checked against `src/content/docs` and its
  Spanish twin `src/content/docs/es`. Both languages are required.
- Update the existing article or add a new one, and keep the `HelpMeta`
  `section` and `appRoutes` in sync with the panel.
- Run `npm run build` in `picstome/docs` before opening the docs PR.
- Link the docs PR in the application PR, or explicitly state that no public
  docs change is needed.

## Migrations

### Always verify against MySQL, never only SQLite

CI and the test suite run on SQLite (`phpunit.xml` uses `:memory:`). SQLite
accepts DDL that MySQL rejects, so a migration can pass every check and still
fail on deploy. This actually happened: `#341` created `index(['disk','path'])`
on `varchar(2048)` columns, passed CI, and failed on the server with
`1071 Specified key was too long; max key length is 3072 bytes`.

- Any migration with a driver branch (`$driver === 'mysql'`) **must** be run
  against a real MySQL/MariaDB before merging. `migrate --pretend` and the Pest
  suite only exercise the SQLite branch and prove nothing about MySQL.
- InnoDB's index limit is 3072 bytes. In `utf8mb4` that is 768 characters, so
  `string(2048)` (8192 bytes) always needs a prefix index:
  `rawIndex("`path`(191)")`.
- **Composite indexes need a prefix on every long column**, not just the first.
- SQLite has no prefix syntax: `rawIndex('`path`(191)')` throws
  `no such function: path`. The two drivers genuinely need different DDL.
- Validate by running `up()` **and** `down()` against real column types, then
  check `SHOW INDEX` reports `sub_part = 191` and `EXPLAIN` reports
  `type: ref` instead of a full scan.

- Prefer one consolidated migration per feature before merge.
- All schema changes must be additive unless there is a reviewed data plan.
- Backfills must be idempotent and safe to run on existing data.
- Scope generic JSON/settings columns to their feature (for example
  `gallery_preferences`, not `preferences`).
- `down()` must reverse the schema without dropping unrelated feature data.
- Data migrations that delete or rewrite records must provide a dry-run path.
- Run the migration smoke check:

```bash
touch database/database.sqlite
php artisan migrate:fresh --force
php artisan migrate:rollback --step=1 --force
php artisan migrate --force
```

`--step=1` verifies the latest migration's `down()` without being blocked by
legacy migrations that are not fully reversible.

## Testing

- Run the full suite with `composer test` (Pest in parallel, 2 workers so the
  run fits in this machine's memory). While iterating, use
  `composer test:dirty` to run only the tests affected by uncommitted changes,
  or `./vendor/bin/pest --compact --filter=testName` for a single test.
- `composer test:profile` prints the ten slowest unit tests, which is the
  starting point before optimising a slow area.
- Enable OPcache for the PHP CLI (`opcache.enable_cli=1`,
  `opcache.jit=tracing`, `opcache.jit_buffer_size=128M` in `php.ini`). CI
  already does; locally it cuts the suite by about 30%, because every Livewire
  render includes hundreds of compiled Blade views. Passing `-d` to Pest does
  not reach the parallel workers.
- In Livewire tests, send form fields together with the action that submits
  them: `->submit(['form.name' => 'Ana', 'form.email' => '…'], 'save')`
  instead of one `->set()` per field followed by `->call('save')`. That is
  what the browser sends for plain `wire:model` fields, and every `->set()`
  is a full page render. Keep `->set()` when the test asserts something
  between two updates. The macro lives in `tests/Pest.php`.
- `composer analyse` runs Larastan/PHPStan. Existing findings live in
  `phpstan-baseline.neon`; new code must not add errors. Regenerate the
  baseline with
  `vendor/bin/phpstan analyse --generate-baseline=phpstan-baseline.neon --memory-limit=1G`
  only when deliberately accepting existing findings.
- `composer coverage` writes `coverage.xml` (requires PCOV or Xdebug). CI also
  runs a coverage job and uploads the report.
- `composer preflight` runs Pint, caches, the frontend build, migration status,
  PHPStan and the full suite in one command.
- Feature tests cover the happy path, permissions and failure cases.
- UI changes require a browser test where practical. Browser tests are tagged
  `->group('browser')` so `composer test:feature` can skip them while iterating
  and `composer test:browser` runs them before the PR.
- Queue jobs must be tested with a fake/sync queue.
- Storage/URL tests must call `Storage::fake()` for the relevant disk.
- Tests must not depend on production bucket names, credentials or cache state.

### When to run the browser tests

The browser suite (Pest + Playwright, `--testsuite=Components`) is slow: each
test boots a real page in headless Chromium, so it takes minutes and it is the
main reason local iteration feels sluggish.

- **While developing**, run only what you changed:
  `composer test:browser:file -- <path/to/file.test.php>` or
  `composer test:dirty:browser` for browser tests touched by uncommitted
  changes. Do not run the browser suite on every save.
- **Before opening a pull request**, run it once:
  `composer test:browser:groups` (or `composer test` for everything). That is
  the moment the browser tests earn their cost. The groups run in separate
  processes, which is how CI runs them and avoids the shared-browser
  degradation of a single 60-test process.
- `composer test:browser` still exists for debugging the whole browser group in
  one process, but it can be flaky after ~40 tests because the Playwright plugin
  reuses browser state. Use the groups or a single file instead.
- If a browser test fails only under a full run and passes alone, re-run it
  alone first: `Target page, context or browser has been closed` and geometry
  timeouts are environment flakiness (RAM / parallel workers), not a
  regression. Say so in the PR instead of chasing it.
- CI splits the unit suite into four shards and the browser suite into five
  isolated groups. A local full browser run can still hit the known Playwright
  hang; the CI retry loop exists for that reason.

### Testing payments locally

Two ways to exercise the payment flow without moving real money:

- **Stripe test mode**: enable it in *Branding → Payments*. The team then uses
  the test secret key and a test connected account, so the checkout only
  accepts test cards (`4242 4242 4242 4242`, any future expiry and any CVC).
  The test account still has to complete the Stripe hosted onboarding, which
  accepts fake data. The onboarding flag of the team is synced with Stripe
  every time the *Stripe Connect* screen is loaded, so finishing the onboarding
  in another tab is detected.
- **Fake payments**: set `PAYMENTS_FAKE=true` in the local `.env` (only
  honoured when `APP_ENV=local`). The payment is then created directly, with
  a `fake_` intent id, and the whole flow (payment → invoice) can be tested
  without Stripe. The flag is ignored in the test suite and in production.

## Admin translation overrides

The admin translations panel writes JSON overrides to
`storage/app/translations/{en,es}.json`. The translation loader reads this
folder after `lang/`, so edits win at runtime. The files are not tracked by
git and must be included in backups. If the app runs on multiple servers, the
folder must be shared or the overrides will diverge.

## Storage alerts

The storage warning email is sent once per plan when usage reaches 95%. The
dashboard banner can be dismissed until the plan changes. Both flags reset when
`custom_storage_limit` or `lifetime_at` changes. Deploy the storage-alert
migration before restarting queue workers.

## Deployment checklist

1. Merge only after CI and quality are green.
2. Back up the production database, media storage and
   `storage/app/translations`.
3. Review `php artisan migrate --pretend` output.
4. Confirm the production environment has `APP_ENV=production` and
   `APP_DEBUG=false`, so the local-only helpers (like the fake payments mode)
   stay disabled.
5. Deploy code and run `composer install --no-dev` as appropriate.
6. Run `php artisan migrate --force`.
7. When a release adds or changes CDN image variants, run
   `php artisan photos:warm-cdn` so existing galleries hit warm variants
   (see `docs/image-delivery.md`).
8. Run feature-specific reconciliation commands, for example:
   `php artisan storage:recalculate --dry-run` then the real command.
   When deploying global Picstome contract templates, run
   `php artisan db:seed --class=ContractTemplateSeeder --force` (idempotent:
   it never overwrites templates an admin has edited).
9. Run `npm ci && npm run build` when assets changed.
10. Clear/rebuild caches as appropriate. After framework or UI package upgrades,
   run `php artisan view:clear` too: compiled Blade views live in shared
   storage and can survive symlinked releases, serving stale markup. If a
   server runs the daily cleanup commands from its own cron instead of
   `schedule:run`, add `--force` to `galleries:delete-expired` and
   `subscriptions:cleanup` (see `docs/plan-limits.md`); without it they no
   longer delete anything.
11. Restart queue workers after job-code changes.
12. Run smoke tests for the changed flow.
13. Record the deployed commit/tag and rollback commit.

## Rollback

- Roll back code to the previous known-good tag/commit.
- Prefer disabling a feature flag before reverting schema.
- Roll back migrations only after confirming data retention needs.
- Version/history files are not automatically recoverable after deletion; use
  `photos:collapse-versions --force [--delete-files]` only as an explicit,
  reviewed operation.
- Keep `docs/file-versions.md` and this document updated with any change to the
  rollback procedure.
