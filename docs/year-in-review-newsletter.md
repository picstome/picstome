# Year in Review newsletter

One-time announcement email for the Year in Review story. It is **not
scheduled**: it only runs when an operator invokes the Artisan command by hand.

## What it sends

`App\Notifications\YearInReviewNewsletter` is a queued notification. When the
worker renders it, it reads the user's photo count for the campaign year and
builds the email in the user's language:

- subject: *Your 2026 in photos is ready* / *Tu 2026 en fotos ya está listo*
- a large count line (`## Este año hiciste 1.234 fotos.`)
- a *See my story* button to `/year-in-review?year=2026`
- the thank-you line and the usual passwordless login fallback link

Recipients are verified accounts created on or before December 31 of the
campaign year that uploaded **at least one photo and created at least one
gallery** in that year. Unverified accounts, accounts created after the year
and accounts with 0 photos or 0 galleries in the year are skipped — the promo
banner and dashboard card use the same rule and stay hidden for them.

## One-time tracking

The additive migration `2026_12_18_073043_add_year_in_review_newsletter_to_users_table`
adds two columns to `users`:

- `year_in_review_newsletter_year`: the campaign year already queued for the
  account.
- `year_in_review_newsletter_sent_at`: when it was queued.

The command claims each user's row atomically before calling `notify()`, so a
second `--force` run skips every account that already received (or has queued)
that year's email. Next year's campaign uses a new value and is allowed again.
If a queue job fails, `failed_jobs` keeps it for inspection; reset the user's
year marker only if you deliberately want to queue the email again.

## Commands

Preview without queueing or writing anything:

```bash
php artisan year-in-review:newsletter --dry-run --year=2026
```

The dry run prints the eligible count, how many already received it, and a
sample table with each user's photo count and language. It refuses to run
without `--dry-run` or `--force`.

Queue the newsletter (requires running queue workers; the configured queue is
`database`):

```bash
php artisan year-in-review:newsletter --force --year=2026
```

Optional controls:

- `--limit=50`: process only the first 50 eligible users.
- `--user=email@example.com` or `--user=123`: only that account (for a
  controlled test). It still requires the same eligibility rules (verified,
  account created by the reviewed year, at least one photo and one gallery in
  that year), prints the localized subject and the reason when not eligible in
  `--dry-run`, and records the campaign year after queueing so the later mass
  run skips that address. If the account already received the year's email,
  reset its `year_in_review_newsletter_year` marker before testing again.
- `--year=2026`: defaults to the active campaign year (December 1 to January 7
  reviews the previous year, otherwise the current year).

## Deploy and rollback

1. Deploy code and run `php artisan migrate --force` before using the command.
2. Restart queue workers (`php artisan queue:restart`).
3. Run `--dry-run` first, then `--force` when approved. There is no scheduler
   entry.
4. To roll back before sending, roll back the migration (`down()` drops both
   columns). Do not roll back after sending if you want to keep the one-time
   record.
