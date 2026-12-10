# Plan limits and gallery retention

Free and lifetime plans keep every feature unlocked. The plan only changes
**capacity**, **retention** and **branding**.

## Plan matrix

| | Free | Lifetime | Subscription |
| --- | --- | --- | --- |
| Storage | 1 GB | Purchased amount | 100 GB – 1 TB |
| Invoices per month | 1 | Unlimited | Unlimited |
| Contracts per month | 1 | Unlimited | Unlimited |
| Payments per month | 1 | Unlimited | Unlimited |
| Private gallery expiration | 1 year from creation | 1 year from creation | None |
| Public gallery (portfolio) | Never expires | Never expires | Never expires |
| Sharing, versions, selection limit, Stripe, camera upload | Yes | Yes | Yes |
| White label (`Powered by Picstome`) | No | Yes | Yes |

Platform administrators (`PICSTOME_ADMIN_EMAILS`) are exempt on every plan:
their teams keep galleries forever, even on lifetime.

Limits live on the team row (`monthly_contract_limit`,
`monthly_invoice_limit`, `monthly_payment_limit`). A `null` limit means
unlimited; the defaults come from `config/picstome.php` at registration and
are reset/cleared by the Stripe webhook when a subscription starts or ends.

## Plan changes and storage

A team cannot move to a plan with less storage than it is already using.
Downgrades are allowed only when the current usage fits the target plan.

- `PlanEligibilityService` compares fresh billable bytes (photos, retained
  versions and invoice PDFs) with the target tier's `storage_limit`.
- The pricing page disables the plan and shows the used amount plus the target
  limit, so the reason is visible before clicking.
- `checkout()`, `checkoutLifetime()` and `ScheduledPlanChangeService::schedule()`
  repeat the check server-side; a stale page or a forged Livewire call cannot
  bypass it.
- Upgrades are subject to the same rule: if a team is over its current quota,
  it cannot move to a plan that is still smaller than what it stores.

## Retention

Free and lifetime galleries expire `created_at + 1 year`. The cap is anchored
to the gallery creation, not to "now", so editing the date cannot push it
forward indefinitely: teams may move the date both ways while it stays inside
the cap. Administrators are exempt and keep their galleries forever.

- `Team::hasUnlimitedRetention()` is the single source of truth and is
  deliberately **not** `subscribed()`: lifetime returns true from
  `subscribed()` because it keeps unlimited invoices, contracts and payments,
  but its galleries still expire. An administrator owner always returns true,
  even on lifetime.
- `GalleryForm::maxExpirationDate()` enforces the cap.
- Galleries created before this rule may already expire later than the cap.
  Their current date becomes the ceiling, so opening the edit modal and
  saving the name never forces a destructive change.
- `Gallery::makePrivate()` clamps the one-month default to the cap and leaves
  unlimited-retention teams without a date, so toggling public → private cannot
  reset the clock every month nor schedule an administrator gallery.
- `makePublic()` clears the date: public galleries are portfolio, not client
  delivery, and they still count against the storage quota.

When a subscription ends, `StripeEventListener::handleSubscriptionDeleted()`
gives every private gallery without a date a year from its creation, or one
month from now if that already passed, so nothing is deleted overnight.

## External API (v1)

`POST /api/v1/galleries` creates a private gallery for the token owner's current
team. The retention rules are exposed without making clients guess the plan:

- If `expiration_date` is omitted, the gallery expires **one month** from now,
  on every plan, including active subscriptions.
- An explicit date must be between today and one year from now. A later or past
  date returns `422` and includes `max_expiration_date` in the JSON.
- An explicit `null` keeps the gallery forever, but only when
  `Team::hasUnlimitedRetention()` is true. Free and lifetime teams get `422`.
- `keep_original_size` defaults to the owner's saved preference; the endpoint
  does not change that preference.

`GET /api/v1/me` returns the current team, its plan and the raw limits:
storage bytes, retention, and contracts/invoices/payments with `limit`, `used`,
`remaining` and `unlimited` for the current month. The monthly counters are
resolved through `ContractPlanLimitService`, `InvoicePlanLimitService` and
`PaymentPlanLimitService`, so subscribed and lifetime teams report `null`/`true`
even when the team row still stores the free-plan limit.

`GET /api/v1/galleries` exposes `photoshoot_id`, `expiration_date` and
`is_public`, and accepts `photoshoot_id` as a filter scoped to the current team.

The user-facing contract lives in the documentation site
(`developers/api-v1`), in English and Spanish.


## Reminders and deletion

### November 2026 backfill correction

The retention backfill (`2026_11_12_100200_backfill_gallery_expiration_dates`)
originally gave a date to **every** private gallery without one, including the
galleries of teams with an active subscription and of platform administrators.
Those galleries should never expire, so they received a false "your gallery
expires on 2026-12-13" email and `galleries:delete-expired` would have deleted
them from 2026-12-15.

The migration now skips subscribed and administrator teams. On installations
that already ran it, repair the data before the grace date:

```shell
php artisan galleries:repair-backfilled-expirations --dry-run
php artisan galleries:repair-backfilled-expirations --force
```

The command only clears the exact dates the backfill produced (creation plus one
year, or the shared `2026-12-13` grace date), only for teams that still have
unlimited retention, and never touches dates set by a billing downgrade or
chosen by the owner.

- `galleries:send-expiration-reminders` runs daily at 09:00 and emails the
  owner three days before the date.
- `reminder_sent_at` is reset whenever `expiration_date` changes, so moving
  the date re-arms the reminder. Without it the owner was warned once and
  never again.
- `galleries:delete-expired` runs daily at 00:00 and deletes galleries whose
  date is more than one day in the past.
- `subscriptions:cleanup` runs daily at 00:10. It emails teams whose
  subscription ends soon or has ended, downgrades teams Stripe has stopped
  collecting from, and deletes the private galleries of canceled subscriptions
  once the warning and grace period are over.

## Failed payments

Stripe keeps retrying a failed renewal on its own schedule (Smart Retries), but
the plan is cut immediately: the team drops to the free plan on the first
failure. They can still sign in, see their data and update the card, and a
later successful charge restores the paid plan automatically.

- `invoice.payment_failed` and `invoice.payment_action_required` send
  `SubscriptionPaymentFailed` with a link to the Stripe billing portal.
- The email is sent **once per invoice**: `teams.payment_failed_invoice_id`
  dedupes Stripe's retries. The `customer.subscription.updated` fallback is
  rate-limited to one email every six hours.
- The downgrade is local and non-destructive: limits go back to 1 GB / 1
  invoice / 1 contract / 1 payment, and private galleries without a date get
  the free retention (a year from creation, or a month from now if older).
- `invoice.paid` clears the failure state, restores the paid limits and removes
  the expiration dates the downgrade had introduced. Galleries carry
  `expiration_set_by_billing`, so a date the photographer chose is never
  touched.
- The deletion clock does **not** start on the first failure. It starts when
  Stripe gives up (`unpaid`) or cancels, because a retry can still succeed.
  A `past_due` older than `subscription_payment_failure_max_days` (30) is the
  safety net for a missing final webhook.
- `subscriptions:cleanup` backfills teams that were already `past_due` before
  this flow existed: it starts their failure clock, sends the payment email
  once and drops them to the free plan. Nobody is left on Pro because the
  webhook arrived during a deploy.

Cancelling or a definitive failure keeps a grace period before deleting:
emails 15, 7 and 1 days before `ends_at` for a scheduled cancellation, one
warning once the subscription has ended for good, and the real deletion
`subscription_grace_period_days` (7) later. The deletion is skipped when no
warning was stored in `deletion_warning_sent_at`. **All galleries are deleted,
including public portfolio galleries**: they also occupy storage and the owner
was warned after Stripe stopped retrying. The gallery rows and their photos,
versions and files are removed.

Both commands are destructive, so they refuse to delete without an explicit
flag. The scheduler (`App\Console\ScheduledTasks`) already passes `--force`;
any cron entry or manual run outside it must pass it too:

| Command | No flag | `--dry-run` | `--force` |
| --- | --- | --- | --- |
| `galleries:delete-expired` | Refuses (exit 1), deletes nothing | Counts the expired galleries | Deletes them |
| `subscriptions:cleanup` | Sends the expiration emails, changes and deletes nothing | Reports only: no emails, no plan changes, no deletion | Sends the emails, downgrades overdue teams and deletes expired data |

## Payments

`App\Services\PaymentPlanLimitService` counts only **completed** payments
(`payments.completed_at` inside the current month). An abandoned Stripe
checkout does not consume the quota.

The limit is enforced in four places:

- `PaymentLinkForm::generatePaymentLink()` throws a validation error.
- `pages::pay.show::mount()` renders the "cannot be processed" notice with the
  monthly payment limit instead of redirecting to Stripe.
- `pages::handle.show` hides the pay button and `checkout()` refuses to run.
- `pages::payments` disables the generate button and shows the counter.
- `pages::handle.book::mount()` shows the "Bookings paused" page when the
  monthly booking allowance is the only blocker.

When the quota is exhausted, the payment link explains that the photographer
has reached the monthly payment limit included in their plan. The public
booking page does the same for the monthly booking allowance (see
`docs/bookings.md`). Neither page exposes storage, revenue or subscription
details.

## Camera uploads and the storage wall

Camera upload is available on every plan. The real wall is storage, and the
camera upload path makes it explicit instead of silent.

- `IngestFtpUpload` deletes the rejected file from the inbox. It used to stay
  on S3 forever, unbilled and invisible.
- The account is paused (`ftp_accounts.quota_paused_at`) and the inbox is
  purged, so a burst does not leave unbilled files behind.
- `FtpInboxIngestor` skips paused accounts, and the SFTPGo webhook deletes
  incoming objects while the account is paused.
- `CameraUploadsPaused` emails the owner once per pause with the number of
  discarded shots. Some tethering setups delete the card after upload, so the
  count matters.
- Uploads resume automatically when `StorageUsageService::forTeamFresh()`
  drops below the limit.
- The open photographer gallery gets the pause through
  `gallery-live-watcher` (5 s poll): it dispatches `ftp-quota-paused` and the
  gallery shows the banner. The shared client page removes the live indicator
  instead of revealing the photographer's storage state.
- `ftp:cleanup-inbox --force` runs daily at 00:35 and removes stale inbox
  files (interrupted transfers, deactivated accounts, pre-pause leftovers).
  It uses the same stability window as the ingestor so it never deletes a
  transfer in progress. Manual runs require `--dry-run` or `--force`.

## Testing locally

- `PaymentPlanLimitTest` covers the monthly quota and the client-facing
  message.
- `GalleryRetentionTest` covers the cap, the lifetime exception, the
  public → private clamp and the reminder re-arm.
- `FtpQuotaPauseTest` covers the delete-on-reject, pause, single email,
  resume, webhook and cleanup paths.
