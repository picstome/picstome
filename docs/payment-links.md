# Payment links

Payment links let a photographer request a one-off payment from a client. The
flow supports card (Stripe Connect) and manual payments: Bizum (issue #394) and
bank transfer (issue #410).

## Manual payments on payment links

Both manual methods work the same way: the client sends the money outside the
app and the photographer confirms it by hand from **Payments**. They share the
`pending_manual` status and the reference; `payments.payment_method` tells them
apart (`bizum` or `transfer`).

Configure them per team and shared with bookings. Edit them from
**Payment settings** or **Bookings → Settings → Payments**; both screens write
the same team fields and the text explains that it applies to both. They are
independent from the `PICSTOME_BOOKINGS_*` flags:

- `teams.bizum_enabled`, `teams.bizum_phone`, `teams.bizum_instructions`
- `teams.bank_transfer_enabled`, `teams.bank_account_holder`,
  `teams.bank_iban`, `teams.bank_instructions`

The account number is **free text on purpose**: photographers outside the EU
need to type a local account, not a European IBAN, so no checksum is applied.
`Team::canAcceptBankTransfers()` only requires the toggle plus a holder and an
account; enabling it without them is treated as not configured.

When at least one manual method is enabled, `/@handle/pay` stops redirecting
straight to Stripe and shows every available method. A team can use Bizum or a
bank transfer without Stripe onboarding; the card button is hidden when the
connected account is not ready.

When Bizum is enabled, `/@handle/pay` stops redirecting straight to Stripe and
shows both payment methods. A team can use Bizum without Stripe onboarding;
the card button is hidden when the connected account is not ready.

The client fills in name, email and optional phone. The app creates a pending
payment with a `PAY-XXXXXXXX` reference and shows the details of the chosen
method: the Bizum phone, or the account holder, the account number and the
instructions for a transfer. The request is public at:

```
/@handle/pay/request/{reference}
```

The photographer confirms or cancels it from **Payments**. Confirming creates
the completed payment, the customer, the optional photoshoot and a draft
invoice through `InvoiceFromPaymentService`. Card payments also create their
draft invoice automatically on the success page.

Pending requests expire after `PICSTOME_PAYMENTS_BIZUM_EXPIRY_HOURS` (48 by
default). The scheduler task `payments:expire-pending-bizum` marks them as
expired every five minutes. The variable and the task keep their name for
backwards compatibility, but they cover both manual methods.


## Invoice details

Before choosing card or Bizum, the client can tick **Do you need an invoice?**
and fill in the legal name, tax ID and fiscal address. The fields are validated
and stored in the payment metadata (`invoice_*`). When the card payment is
confirmed on the success page, or when the photographer confirms a Bizum
transfer, `PaymentLinkService` copies them to the customer and the draft invoice
uses them.

Card-only teams no longer redirect straight to Stripe on page load: the payment
page renders first so the client can decide whether they need an invoice before
leaving for checkout. The public-profile payment modal only collects the amount
and the note, then redirects to this page, so both entry points share the same
invoice and payment-method flow.

## Dated payment links

When a payment link carries a session date and time, completing the payment
also creates a `Booking` with `source = payment_link`. It appears in the agenda
for that day, blocks the slot and stays linked to the `Photoshoot`. Payments
without a date only record the payment and its invoice.

For links paid before this behaviour existed, run:

```bash
php artisan payments:backfill-link-bookings --dry-run
php artisan payments:backfill-link-bookings --force
```

## Bizum reference and phone

The reference sent with the transfer is the client first name plus the day of
the session: `Bea-27`. If that reference is already used, a suffix is added
(`Bea-27-2`). The same format is used by bookings.

The Bizum phone and reference are rendered as large values on the payment page
so the client can copy them without reading a paragraph. The public page also
shows the session date and time when the link carries them.

The "require phone" option lives on the team and is shared with bookings; it is
edited from either settings screen.

## Data

The payment row keeps the checkout state in `payments`:

- `status`: `pending_bizum`, `completed`, `cancelled` or `expired`
- `payment_method`: `card` or `bizum`
- `reference`: public Bizum reference
- `expires_at`, `metadata`, `customer_name`, `customer_phone`

Existing payments are migrated as `completed`, so revenue, plan limits and the
completed-payments table are unaffected. Pending Bizum requests do not count
as received payments until the photographer confirms them, but they do use the
monthly payment allowance while pending.

## Migrations

- `2026_11_26_120000_add_bizum_to_teams_table.php`
- `2026_11_26_120100_add_payment_link_fields_to_payments_table.php`
- `2026_11_26_120200_move_bizum_settings_from_booking_settings.php`
- `2026_11_26_120300_add_bizum_reference_to_bookings_table.php`
- `2026_11_26_120400_move_phone_required_to_teams.php`

All five are additive (the move migrations copy data and remove the duplicate
booking columns) and have a working `down()`.

## Deployment

No new Stripe configuration is needed for Bizum. Card payment links keep using
the existing Stripe Connect setup and the platform webhook only handles
subscriptions.

Run `php artisan migrate --force`, then `php artisan config:clear` if the
configuration was cached. The scheduler must be running for the expiry task.
