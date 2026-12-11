# Bookings

Booking/reservation module for photographers: products, availability, public
booking pages, card and Bizum payments, invoices, reminders and agenda.

## Feature flags

Bookings are available to every photographer and appear on the public biolink
when the team has active products. The former admin-only and public-profile
rollout flags were removed once the feature was announced.

| Variable | Default | Purpose |
|---|---|---|
| `PICSTOME_BOOKINGS_FEATURE_ENABLED` | `true` | Kill switch. `false` hides bookings from everyone during an incident. |
| `PICSTOME_BOOKINGS_HOLD_MINUTES` | `15` | How long an unpaid card booking keeps its slot. |
| `PICSTOME_BOOKINGS_BIZUM_EXPIRY_HOURS` | `24` | How long a Bizum booking waits for the photographer. |

## Stripe webhooks

There are **two different endpoints**. Do not merge them:

| Endpoint | Secret | Stripe account | Handles |
|---|---|---|---|
| `POST /stripe/webhook` (Cashier) | `STRIPE_WEBHOOK_SECRET` | Platform | Subscriptions, lifetime purchases, invoices |
| `POST /stripe/connect/webhook` | `STRIPE_CONNECT_WEBHOOK_SECRET` | Connected accounts | Booking payments (`checkout.session.completed`) |

Booking payments are direct charges created with the `Stripe-Account` header,
so they arrive through a **Connect webhook**. Create it in the Stripe dashboard
under *Developers → Webhooks → Connected accounts* (Workbench: set **Events
from** to **Connected accounts**), subscribe it to
`checkout.session.completed` and copy its signing secret into
`STRIPE_CONNECT_WEBHOOK_SECRET`.

On devel, the Caddy basic-auth bypass must include `/stripe/connect/webhook`
as well as `/stripe/webhook`, or Stripe cannot reach the endpoint.

`STRIPE_WEBHOOK_SECRET` belongs to Cashier and already existed before bookings.
Reusing it for bookings would overwrite Cashier's route and silently stop
subscription billing updates. The regression test
`tests/Feature/StripeWebhookTest.php` asserts both routes stay separate.

The success page is only a safety net: it also confirms the booking if the
client closes the tab before Stripe calls the webhook.

## Scheduled tasks

`app/Console/ScheduledTasks.php` registers:

- `bookings:expire-pending` every five minutes: releases slots of unpaid
  bookings whose hold expired.
- `bookings:send-reminders` every 15 minutes: sends the 72 h and 24 h reminders
  toggled per photographer. Requires the scheduler to be running. Each reminder
  goes to the client and a matching copy goes to the photographer, both with
  the same money summary (total, paid now, pending) so the studio can see what
  is still owed without opening the agenda.

## Manual payments: Bizum and bank transfer

A client can confirm a booking by sending the money outside the app, either by
Bizum or by a bank transfer. Both work the same way and share one state, so the
calendar, the plan limit and the expiry job treat them identically:

- The booking goes to `BookingStatus::PendingManual` and keeps its slot until
  `hold_expires_at`, which is `bookings.bizum_expiry_hours` (24 h by default).
- `bookings.payment_method` records `bizum` or `transfer`, and that is what the
  emails, the agenda badge and the confirmation button use.
- `bookings.bizum_reference` holds the short reconciliation reference (first
  name plus the day of the session, `Bea-27`). The column keeps its historical
  name; the model exposes it as the payment reference.
- The photographer confirms from the agenda with **Confirm Bizum received** or
  **Confirm transfer received**. That records the payment with the method the
  client chose, creates the photoshoot and the draft invoice.

## Booking and photoshoot

A booking and a photoshoot are two sides of the same session, and the app now
links them instead of leaving the photographer to guess:

- The **booking** owns the time, the money and the status.
- The **photoshoot** is the working folder (galleries, contracts, payment
  links). It is created when the payment is confirmed, not when the client
  books, so cancelled and expired bookings never leave empty folders behind.
- The photoshoot is named `client - product` so the sessions list does not
  repeat the same product name for every client. Payment-link sessions use the
  same format with the payment description.
- `photoshoots.starts_at` / `ends_at` store the real time. Before, only the date
  was stored and the time was buried in the free-text `comment` as
  "Booked time: 16:00 - 17:30", which no screen could use. Manual photoshoots
  keep both columns null.
- `Photoshoot::booking()` resolves the booking that created it, so the session
  page can link to `Booking::agendaUrl()` and the agenda can link to
  `route('photoshoots.show')`.

The time is stored in UTC like the rest of the app; `Photoshoot::timeRange()`
renders it in the booking timezone.

The phone/IBAN and the instructions live on the team and are shared with
payment links. They can be edited from **Bookings → Settings → Payments** or
from **Payment settings**; both screens write the same fields. This keeps the
configuration working when the booking feature flags are disabled.

The account number is free text on purpose (accounts outside the EU are valid),
so it is shown and copied exactly as the photographer typed it.

- A payment link with a date creates a `Booking` with `source = payment_link`, so it appears in this agenda and blocks the slot.
- The shared "require phone" option is edited from this page or Payment settings.

## Calendar events

The confirmation email offers Google, Outlook and iCloud buttons plus an
attached `.ics`. All three use `Booking::calendarTitle()` as the event title
(`product - customer`), so a photographer with several bookings of the same
product does not have to rename each event by hand. When the customer name is
empty the title falls back to the product alone.

## Rescheduling

Only the photographer can move a booking. There is no public reschedule link
and no per-client setting: the agenda already belongs to the studio, so keeping
the feature there avoids a second set of permissions, tokens and rules.

The booking detail shows **Reschedule booking** next to **Cancel booking** for
pending and confirmed bookings. The modal reuses the same availability engine as
the public calendar and the manual booking form, excluding the booking being
moved so its own range does not block the new time.

A reschedule keeps the same booking row: customer, amounts, payments and
invoice are untouched. Only `starts_at`/`ends_at` change, `rescheduled_at` is
recorded and the linked photoshoot is moved with it: its `starts_at`/`ends_at`
and its plain `date` (the local day, shown in the sessions list, the dashboard
and the customer page) follow the new range. Sent reminders are deleted
so the 72 h and 24 h emails are recalculated for the new date. The booking
freezes its duration, so rescheduling still works when the product has been
deleted.

Both sides receive `BookingRescheduled` emails with the previous and the new
range. The attached `.ics` keeps the booking `UID` and raises its `SEQUENCE`
from `bookings.rescheduled_at`, so an existing calendar event is updated
instead of duplicated.

## Reminder emails

The private (72 h / 24 h) reminders are built by `BookingReminder` (client) and
`BookingReminderForPhotographer` (studio). Both render the money summary through
`FormatsBookingAmounts`, which reads `Booking::paidAmount()` and
`Booking::pendingAmount()`:

- **paid** is the sum of `completed` payments. A Bizum transfer the
  photographer has not confirmed yet is *not* paid, even if the client says it
  was sent.
- **pending** is `total_amount - paid`, never negative.
- A booking nobody paid shows only `Total` and `Pending`; `Paid now` appears
  once money arrived. A booking with nothing to pay (free session) shows no
  amount rows at all.

`BookingConfirmed`, `BookingPaid` and the reminders all use the same trait, so
the numbers in an email can never drift from the invoice.

Reminder and confirmation emails report the money **of the booking**. The
invoice has its own numbers, because a deposit invoice covers the full booking
total and may be settled by a manual "paid" mark; see
[invoicing.md](invoicing.md#when-an-invoice-is-created-and-when-it-is-issued)
and [the paid/pending rules](invoicing.md#paid-pending-and-the-manual-paid-mark).

## Month navigation

The agenda (`/bookings`), the monthly availability editor in the settings and
the public booking calendar share the `x-month-switcher` component. It renders
the visible month with its two neighbours as small, clickable names and the
‹ › arrows right next to the month, instead of pinned to the far edge of the
screen (issue #403). The neighbouring names are hidden on phones; the arrows are
always available.

The visible month lives in the URL as `?month=YYYY-MM`, so reloading or sharing
a link reopens the same month:

- `/bookings?month=2027-01`
- `/bookings/settings?month=2027-01` (monthly availability editor)
- `/@handle/book?month=2027-01` (public calendar)

`App\Support\MonthGrid` validates the value (`isValidMonth`) and falls back to
the current month, so a hand-edited URL never throws. The public calendar is
additionally clamped to the booking horizon (`horizon_days`): it cannot page
before the current month or past the last bookable day.

## Booking without payment

A product can be marked as **request-only** with `products.requires_payment =
false`. The option is per product and defaults to payment required, so
existing products do not change.

- The public booking page skips the payment step and creates the booking as
  `pending_confirmation`.
- The slot stays held until the photographer confirms or cancels it. There is
  no automatic expiry.
- The client and the photographer receive a request email. When the
  photographer presses **Confirm booking**, the booking becomes confirmed, the
  photoshoot is created and the standard confirmation emails are sent.
- **Record payment** in the booking detail records money collected later
  (cash, transfer, Bizum or card) without creating an invoice.
- The product form hides and clears the deposit while payment is not required.

## Manual bookings

Photographers can add a booking from the agenda for clients who call or book in
person. Besides the session and customer details, the form can record money
already received:

- **Not paid yet**: the booking is confirmed, no `Payment` is created and the
  confirmation emails show the full amount as pending.
- **Deposit paid**: the photographer enters the amount received. The booking
  stores that amount as the deposit, creates a `Payment`, and the invoice covers
  the full booking with the balance pending.
- **Fully paid**: the total is recorded as a payment and the invoice is marked
  paid.

Recorded manual payments use cash as the payment method. They create the same
`Payment`, invoice and confirmation notifications as a paid public booking, so
the client and photographer emails show consistent "Paid now" and "Pending"
amounts.

## Plan limit

Free plans use `teams.monthly_payment_limit` as a monthly allowance for public
bookings, the same counter as payment links. Only `source = public` bookings
count; manual bookings created by the photographer do not. `NULL` means
unlimited (paid and lifetime plans).

When the monthly allowance is the only reason a team cannot take bookings,
`/@handle/book` renders an explanatory "Bookings paused" page with the monthly
limit instead of returning a 404. The 404 is kept for the other cases: feature
disabled, photographer without access, no active products or no payment method.

## Migrations

Booking tables are created by `2026_11_24_120000_create_booking_tables.php`;
the colour column of products by
`2026_11_25_100000_add_color_to_products_table.php`; `rescheduled_at` by
`2026_12_02_120000_add_rescheduled_at_to_bookings_table.php`; and the
request-only option by
`2026_12_02_130000_add_requires_payment_to_products_table.php`. All have a
working `down()`. Run `php artisan migrate --no-interaction` on devel after
changing them.
