# Pre-deploy checklist

Use this checklist before merging/deploying the `refactor/dry-clean-code` branch
(or any branch that includes its gallery, viewer, queue, archive and security
changes).

Context: the branch has 16 commits. The last two (`test:` and `ci:`) only touch
tests, CI and docs. The production changes are the 14 earlier commits: security
hardening, N+1/index work and the DRY refactors of the gallery page, photo
viewers, queue manager and archive service.

## 1. Automated preflight

Run locally or on devel:

```bash
composer preflight
```

That runs Pint, clears/caches config, routes and views, builds the frontend,
checks migration status, runs PHPStan and runs the full test suite.

If you prefer the individual commands:

```bash
vendor/bin/pint --dirty
composer analyse

php artisan optimize:clear
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan optimize:clear

npm run build

php artisan migrate:status
composer test
```

CI also runs a separate coverage job with PCOV and uploads `coverage.xml`.
Locally, `composer coverage` produces the same report if PCOV or Xdebug is
installed.

### Migration fresh + rollback on a throwaway database

Do not use the devel or production database for this:

```bash
rm -f /tmp/picstome-preflight.sqlite
touch /tmp/picstome-preflight.sqlite

DB_CONNECTION=sqlite DB_DATABASE=/tmp/picstome-preflight.sqlite \
    php artisan migrate --force

DB_CONNECTION=sqlite DB_DATABASE=/tmp/picstome-preflight.sqlite \
    php artisan migrate:rollback --step=1 --force

DB_CONNECTION=sqlite DB_DATABASE=/tmp/picstome-preflight.sqlite \
    php artisan migrate --force

rm -f /tmp/picstome-preflight.sqlite
```

The only new migration is
`2026_11_19_105940_add_indexes_to_signatures_and_contracts.php`. It adds
indexes to `signatures.contract_id` and `contracts.photoshoot_id`; it does not
rewrite data. Its `down()` drops both indexes.

On devel (already done when the migration was added):

```bash
php artisan migrate --no-interaction
```

On production, review the SQL before applying:

```bash
php artisan migrate --pretend
php artisan migrate --force
```

## 2. Minimum manual smoke (about 30 minutes)

Use <https://devel.picstome.com> with a photographer account, a client/guest
account and an admin account.

- [ ] Gallery with 60+ photos: tabs, rating/favorites filters, sorting, load more.
- [ ] Return from the viewer to a photo outside the first page: it is revealed and scrolled into view.
- [ ] Upload with the file picker and by dropping files anywhere on the page.
- [ ] Duplicate filename: replace and version flows.
- [ ] Share modal: all switches, share link, password, comments/annotations, stop sharing.
- [ ] Set/remove cover, favorite, rating, archive/restore, delete one photo and delete all archived.
- [ ] Download tab: create ZIP, download, regenerate, delete.
- [ ] Shared gallery: password unlock, comment, image pin, video timestamp comment, delete comment.
- [ ] Contract with signature: PDF includes the signature image.
- [ ] API upload with/without `abilities:sync`.
- [ ] Stripe and SFTPGo webhooks answer 200; a normal POST without CSRF still returns 419.
- [ ] Mobile 320/375 px: gallery, tabs, viewer and modals do not overflow.

## 3. Gallery owner page (largest refactor)

The page logic moved into `app/Traits/Gallery/*` and the Blade template into
`resources/views/pages/galleries/partials/*`. Verify:

- [ ] All, Favorites filter, Comments, Archived, Sync and Download tabs.
- [ ] Combined rating filter, favorites filter and sort; clear filters.
- [ ] “Load more” per tab.
- [ ] Viewer back link with `?photo=` reveals the photo and its anchor.
- [ ] Upload dock: minimise, reopen, close with pending files, final summary.
- [ ] Storage-quota warning and paused camera uploads.
- [ ] Bulk favorite list by filenames.
- [ ] Edit modal: name, photoshoot, expiration, keep original size.
- [ ] Public/private toggle and share/stop-sharing actions.
- [ ] Camera upload modal: FTP routing, password visibility, last upload.

## 4. Photo viewer (owner and shared)

Traits: `app/Traits/Concerns/ManagesPhotoViewer.php`.

- [ ] Favorite, star rating, archive, delete.
- [ ] Comments list, add/delete comment.
- [ ] Image annotations/pins.
- [ ] Video timestamp comments and markers.
- [ ] Next/previous navigation and deep link to a comment.
- [ ] Guest comment triggers the owner notification.
- [ ] Password-protected shared gallery: wrong password throttled after five attempts, correct password works.

## 5. Admin queue

The page moved into `app/Traits/Queue/*` and
`resources/views/pages/admin/queue/partials/*`. Verify as an admin:

- [ ] Pending and failed tabs.
- [ ] Job details, failed job details, scheduled task details.
- [ ] Retry one/all failed, forget, flush failed.
- [ ] Release stuck job, delete queued job.
- [ ] Restart workers confirmation.
- [ ] Worker/scheduler heartbeat cards and “load more”.

## 6. Security checks

- [ ] Markdown XSS: put `<script>alert(1)</script>` and `<img onerror=...>` in a contract template body and a shared-gallery description. They must render escaped, never execute.
- [ ] Signature PDF: it must embed the signature and make no outbound request to internal URLs (review dompdf logs if needed).
- [ ] API upload: token without `abilities:sync` returns 403; with the ability returns 200.
- [ ] Stripe webhook and SFTPGo webhook return 200; normal POSTs without CSRF return 419.
- [ ] Portfolio: private galleries are hidden; another team’s gallery returns 404.
- [ ] `switchTeam` with another team’s id returns 403.
- [ ] SFTPGo path containing `..` is ignored; a normal upload works.
- [ ] Production: `SESSION_SECURE_COOKIE=true` and HTTPS. Log in successfully. If behind a proxy, `X-Forwarded-Proto` must be trusted.
- [ ] API clients that used old tokens without `abilities:sync` are identified before deploy.

## 7. Performance checks

- [ ] Gallery with 100+ photos: page, tabs, filters and viewer stay responsive.
- [ ] Customer list with many invoices/payments and the birthday filter.
- [ ] Contract list with signature counts.
- [ ] Large ZIP: bounded memory/disk and a successful download.
- [ ] Account deletion with many related records (dry-run where available).
- [ ] Queue manager with many pending/failed jobs.

## 8. Functional regressions

- [ ] Calculator: fixed expenses, session expenses, equipment, session tasks, monthly tasks, totals and persistence.
- [ ] Forms: customer, gallery, photoshoot, contract, contract template, bio links, payment, POS settings, appearance.
- [ ] Contracts/invoices: create, PDF, signature and plan limits.
- [ ] Stripe test mode: complete payment and verify payment/invoice records.

## 9. Deploy day

- [ ] Back up the production database and storage.
- [ ] Deploy the previous release tag/commit first if the deploy tool supports it (rollback anchor).
- [ ] `composer install --no-dev --optimize-autoloader`.
- [ ] `npm ci && npm run build`.
- [ ] `php artisan migrate --force` (only the index migration).
- [ ] `php artisan config:cache`.
- [ ] `php artisan route:cache`.
- [ ] `php artisan view:cache`.
- [ ] `php artisan queue:restart`.
- [ ] Smoke test: login, gallery, share, upload, download, contract PDF, Stripe and SFTPGo webhooks.
- [ ] Watch `storage/logs/laravel.log`, Honeybadger and Nightwatch for 30 minutes.

## 10. Rollback

- Redeploy the previous release/commit.
- `php artisan migrate:rollback --step=1 --force` (drops the two new indexes).
- Clear caches: `php artisan optimize:clear`.
- Restart queue workers.
- Restore the database backup only if data was corrupted; this migration is index-only.
