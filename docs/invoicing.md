# Invoicing

This document describes how invoices work inside Picstome: the data model, the
numbering, the fingerprint chain, the PDF, the public verification page, the
rectification flow and the retention rules.

The feature is the first phase of the roadmap described in #165 and replaces
the external `picstome.com/invoice-generator/` tool (#238).

## Legal notice

Picstome is **not** a certified invoicing system. Until the software is
homologated:

- The invoices never print «VERIFACTU» nor «Factura verificable en la sede
  electrónica de la AEAT».
- The PDF prints the Picstome verification link so the client can open the
  public page. It does not print a QR code yet.
- The verification offered by Picstome is its own: a fingerprint chain plus a
  public page. The link is prepared to be replaced by the official one when the
  homologation arrives.

References used by this feature:

- **RD 1619/2012** — Reglamento por el que se regulan las obligaciones de
  facturación. Article 4 (simplified invoices, up to 400 € and up to 3.000 € for
  photography studios), article 15 (corrective invoices, issued as soon as the
  error is known and never more than four years after the tax accrual) and
  article 12 (the VAT amount must be expressed in euros).
- **RD 1007/2023** and **Orden HAC/1177/2024** — requirements of the invoicing
  systems (SIF) and the official QR. Not implemented yet.

## Data model

| Table | Purpose |
|---|---|
| `invoice_settings` | One row per team: issuer fiscal data, tax defaults, currency, series and the numbering state. |
| `invoices` | The invoices, with their full number, amounts, issuer and client snapshots, fingerprint, stored PDF and manual paid flag. |
| `invoice_events` | Append only audit trail of every relevant operation. |

`customers` gains the fiscal fields used to issue a complete invoice:
`legal_name`, `tax_id`, `address`, `city`, `state`, `postal_code` and
`country`. The `tax_id` is unique per team.

### Snapshot

Every invoice stores a copy of the issuer and the client data in
`invoice_data`, together with the line items, the payment terms, the notes and
the locale. Editing the client or the settings later never changes an invoice
that has already been issued.

## Numbering

Invoices are numbered by **series + exercise + consecutive number**, for
example `F-2026-0001`.

The number printed to the client is stored in `invoices.full_number` and is
unique per team. It can be edited when the invoice is issued (`INV-0042`,
`2026/0042`, `F-2026-0001`). The internal `series/year/number` and the
fingerprint chain are not affected, and drafts still consume no number.

The form suggests the next number from the last invoice of the same series:
the trailing number is incremented preserving its padding, and when the last
invoice belongs to another exercise the year is replaced too
(`F-2026-0042` → `F-2027-0043`). Gaps and lower numbers are allowed with a
non-blocking warning; only duplicates are rejected. The last generated invoice
(number, client and date) is shown as a reference next to the field.

Corrective invoices use their own series. When a corrective invoice is reviewed
before issuing, its full number is editable; when it is issued directly, the
suggestion is used automatically. Duplicated invoices always get a new number
when they are issued.

- The internal number is assigned when the invoice is **issued**. Drafts never
  consume a number, so there are no gaps.
- The state of the numbering lives in `invoice_settings.invoice_sequence_state`,
  with one entry per series and exercise:

```json
{
    "F": { "2026": { "last_number": 12, "last_fingerprint": "…" } },
    "R": { "2026": { "last_number": 3, "last_fingerprint": "…" } }
}
```

- The row of `invoice_settings` is locked with `lockForUpdate()` while the
  invoice is issued, so two simultaneous emissions never get the same number.
  The unique index `(team_id, series, year, number)` is the second barrier.
- The state is only a cache: the highest number already stored for the series
  is always taken into account, so a lost or corrupted state can never reuse a
  number.
- Numbers are never reused. A rectified invoice keeps its own number.
- The corrective invoices use their own series (`R` by default), so they have
  their own sequence and their own chain.

## Fingerprint chain

Each issued invoice stores a SHA-256 fingerprint of its canonical content,
chained with the fingerprint of the previous invoice of the same series and
exercise:

```
fingerprint = sha256(canonical_json + previous_fingerprint)
```

The canonical payload only contains immutable data: team, series, exercise,
number, invoice type, issue date, currency, exchange rate, the issuer and
client snapshots, the line items, the amounts and the reference to the
rectified invoice. The status, the public token and the PDF path are never part
of it.

The public page recomputes the whole chain of the series, which detects any
modification of a stored invoice. The last fingerprint kept in the numbering
state also detects a truncated chain, when the last invoice of a series is
removed from the database.

## Inalterability

The `Invoice` model is the first barrier:

- An issued or rectified invoice cannot be modified. Only the rectification
  status, the revocation of the public link, the manual paid flag and the
  stored PDF metadata can be written. The full number is frozen once issued.
- Only draft invoices can be deleted.

The fingerprint chain and the stored PDF hash are the second barrier, at the
data level.

## Amounts

The discount is applied **before** the taxes:

```
subtotal   = Σ (quantity × price)
discount   = percentage | fixed, limited to the subtotal
base       = subtotal − discount
VAT        = base × vat%
total      = base + VAT
IRPF       = base × irpf%   (only when the withholding is applied)
amount due = total − IRPF
```

Amounts are calculated in cents and rounded half up to two decimals. The
invoice shows the amount the client pays. The net amount before VAT
(`base − IRPF`) is only shown on screen.

## VAT rates and exemptions

An invoice uses one VAT rate. The 0% rate is shown as **not subject to VAT** in
the interface, and the Spanish invoicing rules require the document to state
the legal reason, so the reason is mandatory and is printed on the PDF. For
example: «Operación exenta por el artículo 20 de la LIVA».

## Complete and simplified invoices

- A **complete invoice** requires the legal name, the tax ID and the address
  of the client, and the fiscal data of the issuer.
- A **simplified invoice** does not identify the recipient and is limited by
  amount: 400 € in general and up to 3.000 € for photography studios (article
  4 of RD 1619/2012). The limit is configured in the invoice settings and is
  checked in euros, converting the amount with the exchange rate when the
  invoice is not in euros.

## Currency

The currency is configured in the invoice settings and copied to the invoice
when it is issued. The fiscal logic of this phase is the Spanish one, so when
the issuer is Spanish and the invoice is not in euros:

- The exchange rate and its date are required.
- `vat_amount_eur` and `irpf_amount_eur` store the taxes in euros, as required
  by article 12 of RD 1619/2012.

## Invoices created from payments

`InvoiceFromPaymentService` creates a draft from a `Payment`. Payment-link and
manual payments are invoiced for the amount received.

A booking deposit is different: the draft invoice covers the **full booking
total** and keeps the remaining balance in `amount_due`, so the client sees the
deposit paid and the pending amount on the same document. When the balance is
paid, it is linked to the same invoice and `amount_due`/`paid_at` are
recalculated. A full booking payment produces an invoice marked as paid from
the start.

## When an invoice is created, and when it is issued

Payments no longer create a draft invoice by default. A booking never produces
two invoices: the deposit and the balance are the same document.

`auto_create_invoices` (default **off**) decides whether a draft is created
automatically. Even when it is on, the client must have complete billing data:
otherwise the invoice would be simplified and the photographer can generate it
manually if needed.

| `auto_create_invoices` | Client billing data | Result |
|---|---|---|
| Off | any | **No draft**. Use **Generate invoice** in the booking detail |
| On | complete | **Draft** created automatically |
| On | incomplete or absent | **No draft**. Use **Generate invoice** manually |

`auto_issue_invoices` is a second step and only applies to drafts created
automatically: with complete issuer data the draft is issued immediately,
otherwise it stays a draft. Manually generated invoices **never** issue on
their own; the photographer reviews and issues them from the invoice screen.

Payment links follow the same auto-create rules. A payment recorded with
**Record payment** in the agenda never creates an invoice.

The **Generate invoice** action in the booking detail uses the first completed
payment:

- a deposit creates the full-booking invoice and keeps the balance pending;
- a balance payment links to the existing invoice or creates one from the
  payment;
- a full payment creates a paid invoice.

There must be a recorded payment first. Existing drafts are left untouched:
only future payments and bookings change.

## Paid, pending and the manual "paid" mark

Three different concepts share the same screen, so they need names:

- **Amount covered by payments** (`amountCoveredByPayments()`) is what the
  linked `Payment` rows prove. It never changes when the team edits the
  invoice by hand.
- **Paid amount** (`paidAmount()`) is what the invoice counts as paid:
  the payments, or the **full total in force** when the team marked it as paid.
- **Pending** (`pendingAmount()`) is `total in force − paidAmount`, never
  negative. The total in force is the latest issued corrective when the invoice
  was rectified, so a correction that changes the amount also changes how much
  is pending.

Marking an invoice as paid (`paid_at`) is the team's statement that it is
settled. This is the normal case for a deposit collected in the app and the
rest collected in cash or by transfer outside it: the payment trail shows 60 €
on a 300 € invoice, and the manual mark is what says the other 240 € arrived.

Because of that, a marked invoice shows a **"Collected outside the app"** row
with the difference, so "Paid: 300 €" above a single 60 € payment does not look
like a bug:

```
Paid amount                                   300,00 EUR
Pending                                         0,00 EUR
Session exteriores · 1 feb 2027 · Deposit       60,00 EUR  2026-12-01
Collected outside the app                      240,00 EUR
Marked as paid on 1 December 2026
```

`isSettledByPayments()` deliberately ignores the manual mark and compares the
payments against the total in force. That keeps the "Mark as pending" action
available: a manual mark can always be undone unless the payments genuinely
cover the whole invoice.

## Preview

Before issuing, the create flow can render the invoice document as HTML from
the saved draft (`invoices.preview`). The preview shows the same document as
the PDF, including the number that will be assigned, but never stores a file
and never consumes a number.

## PDF

The PDF is rendered once, when the invoice is issued, and stored on the team
disk (`teams/{team}/invoices/{ulid}/{full_number}.pdf`). It is never
regenerated, so the document a client received always matches the data of the
invoice. Slashes in the full number are replaced by hyphens in the file name,
so `2026/0042` is stored and downloaded as `2026-0042.pdf`.

- `pdf_path`, `pdf_size` and `pdf_hash` are stored with the invoice.
- The size of the PDF counts in the storage usage of the team
  (`StorageUsageService`). When the team has no space left, the invoice is not
  issued.
- The PDF contains the logo of the team as a data URI, the accent color of the
  branding, and the public verification link at the footer. The document does
  not print a QR code. The fingerprint is not printed on the document either;
  it is available on the public verification page.

## Public verification

Every issued invoice gets a public link `/i/{token}` with a random token of 40
characters. The link can be deactivated, and the page and the public PDF return
a 404 afterwards; a new link can be generated later from the invoice detail.
The link printed in the PDF is never changed, so the already delivered
documents keep the previous one. The public pages are not indexed
(`X-Robots-Tag`) and do not leak the link through the referrer
(`Referrer-Policy: no-referrer`).

The public page shows the data of the invoice, the breakdown of the VAT and
the IRPF, the fingerprint, the position in the chain, the state and the
corrective invoice when there is one.

## Email invoice

The invoice detail and the invoices list offer an **Email invoice** action. It
opens the email client of the photographer through a `mailto:` link: Picstome
never sends the email from the server and does not attach the PDF. The
recipient is the client email stored in the invoice snapshot, and the subject
and body are prefilled with the full number, total, due date, public invoice
link, public PDF link, payment terms and footer. The action is only offered
while the public link is active.

## Rectification

An issued invoice is never voided: it is **rectified** (article 15 of RD
1619/2012).

- The rectification creates a new invoice that references the original, with
  the same client and line items and a mandatory reason.
- The corrective invoice opens on the **line items** step of the guided form,
  never on the review step, so the amounts are editable before issuing it. The
  screen shows the total of the original and the difference, and warns while
  the corrective total still matches the original one: a rectification that
  keeps the amount is valid for data corrections, but it is never what the
  user wants when the reason is a wrong amount.
- The modal also offers **Issue with the same amounts** for corrections that do
  not touch the amount, such as a wrong client name, so those can be issued
  without going through the form.
- **Cancel invoice** issues a corrective invoice with every amount at zero and
  the same reason field. The original becomes rectified and its amount in force
  is zero, so it has nothing left to pay and leaves the unpaid lists. Use it
  when the work was not done; do not mark a corrective as paid to cancel an
  invoice. If the corrective itself was issued with a wrong amount, it can be
  cancelled the same way with another zero corrective, which becomes the
  invoice in force.
- The corrective invoice is issued in the rectification series and continues
  its own chain. The original keeps its number, its PDF and its chain, and
  moves to the `rectified` state.
- The original and the corrective invoice are linked in both the app and the
  public page.
- Corrective invoices never consume the monthly plan limit, so a team can
  always correct an invoice it already issued. The issue button of the guided
  form is enabled for a corrective draft even when the team reached the limit.
- The full number of the corrective invoice can be edited while it is reviewed
  before issuing.
- The deadline is four years since the tax accrual. The app warns when the
  original invoice belongs to a previous exercise.

## Duplicating invoices

An issued invoice can be duplicated from its detail or from the invoices list.
The copy is a **new draft** with the same client, line items, discount, taxes,
payment terms and notes, opened on the line-items step of the guided creation
so the amounts can be adjusted before issuing it.

The copy never inherits the number, the full number, the fingerprint, the PDF,
the public link or the status of the original, and it is never a corrective
invoice, even when the original one is. When the copy is issued it receives a
new number suggested from the last invoice of its series. The issue date is the
current date and the due date is left empty. The currency is the one configured
in the invoicing settings, and the exchange rate is only reused when the
currency has not changed.

The audit trail records the `created` event of the draft with the invoice it
comes from in its context, so a recurring invoice can always be traced back to
the document it was copied from.

## Deleting an invoice (maintenance)

Issued invoices must be kept, so the app never deletes one from the UI. When a
document never reached the client (a first invoice issued by mistake with a
wrong amount, plus an equally wrong corrective invoice), the maintainer can
remove it with the `invoices:delete` command.

```bash
# Inspect the scope, nothing is removed.
php artisan invoices:delete F-2026-0001 --dry-run

# Delete the invoices, the audit trail, the PDFs and rewind the numbering.
php artisan invoices:delete F-2026-0001 --force
```

- The reference is the full number or the ULID. Pass `--team=<id>` when the
  same full number exists in more than one team.
- It deletes the invoice, the original it corrects and every corrective
  invoice of the same original, so a rectification is never left orphaned.
- The audit trail and the stored PDFs are removed too, and the numbering and
  fingerprint state of the series is rebuilt from the invoices that are left,
  so the next invoice can reuse the number with an empty chain.
- It refuses to delete an invoice that is not the last one of its series and
  exercise, because that would leave a gap in the fingerprint chain.
- It refuses to delete an invoice linked to payments unless `--force` is
  passed; the payments stay and lose their `invoice_id`.
- Without `--dry-run` or `--force` the command only explains the options.

This is not a substitute for rectifying: once a document has been delivered to
the client it must be corrected with a corrective invoice, never deleted.

## Cancelling from the console

When a corrective invoice itself was issued with a wrong amount, cancel it with
a zero corrective from the console. The command works on an original invoice or
on a corrective and keeps the audit trail:

```bash
# Inspect what would be issued, nothing is created.
php artisan invoices:cancel R-2026-0001 --reason="Work not done" --dry-run

# Issue the zero corrective.
php artisan invoices:cancel R-2026-0001 --reason="Work not done" --force
```

Pass `--team=<id>` when the same full number exists in more than one team. The
`--reason` is stored in the new corrective and its audit trail, so the
cancellation explains itself.

## Invoicing a payment

A payment received through Stripe does not create an invoice: the invoice is
issued by the photographer to the client, no matter how the client pays. The
app makes it easy with the **Create invoice** action, available in the
payments list, in the session detail and in the client record.

The action creates a **draft** with the amount of the payment as its total
(taxes included, so the line holds the net amount the VAT is calculated from),
the description of the payment and the client that paid it. The type of
invoice is chosen automatically: a **complete invoice** when the client has
its fiscal data and a **simplified invoice** when it only has a name and an
email, which needs no tax ID or address and is limited by the configured
amount (3.000 € by default for photography studios).

The invoice is linked to the payment (`payments.invoice_id`), so a payment is
never invoiced twice, and the invoice detail shows the payments that settle
it, the amount paid and the amount pending. A payment does not replace the
invoice: it is issued by the photographer.

## Payment status

The team can mark an issued invoice as paid for its internal record. The flag
is stored in `invoices.paid_at`; it does not change the amounts, the PDF or the
fingerprint and is never shown on the public page. An invoice is displayed as
paid when the flag is set or when the linked payments fully settle the amount.
Otherwise it is displayed as payment pending. The manual flag can be undone,
and every change is recorded in the audit trail as `marked_paid` or
`marked_unpaid`.

The payment status belongs to the original invoice. A corrective invoice only
carries the corrected amounts: it never shows a payment status and cannot be
marked as paid, so a payment is never recorded twice. When an invoice is
rectified, the original keeps the paid or pending state it had and its amounts
are taken from the latest issued corrective in the chain. A corrective is never
listed as unpaid; while money is pending, the rectified invoice stays in the
unpaid lists with the corrected amount.

A paid flag set before the rectification stays in the database and in the audit
trail. It is still the statement that the money was collected, so the invoice
stays paid with the corrected amount.

## Invoicing a client

The client record has its own **Invoices** block, below the payments, with the
invoices already issued to that client and a **Create invoice** action that
opens the guided creation with the client and the type of invoice already
chosen. Nothing is stored until the invoice is saved, so no empty drafts are
left behind.

## Audit trail

`invoice_events` is append only: the model forbids updating and deleting the
rows. The recorded events are `created`, `updated`, `issued`, `rectified`,
`pdf_downloaded`, `public_viewed`, `public_pdf_downloaded`, `link_revoked`,
`link_regenerated`, `marked_paid` and `marked_unpaid`.

## Retention

The invoices and their PDFs are kept as long as the team account is active.
Deleting the account is a destructive operation: it removes the invoices, the
audit trail and the stored PDFs, so the app warns before doing it. The
confirmation modal reports how many invoices are issued and shows the fiscal
retention warning; the purge itself is described in
[`account-deletion.md`](account-deletion.md).

Spanish law requires keeping the invoices for at least four years, and the
VeriFactu and SII deadlines reach six years. Teams that need to keep their
invoices for longer must keep the account open or export them before closing
it.

## Roadmap

- **Phase 2** — SII, Facturae 3.2+, XAdES, FACe and the official verification
  on the AEAT website.
- **Phase 3** — Compliance panel, retries, alerts and certificate management.

## Revenue on the dashboard

The **Revenue (30d)** card of the dashboard is the money the team collected
during the last 30 days, from both ways a photographer gets paid:

- the **payments** completed in the period (Stripe, or a payment recorded by
  hand), stored in cents, and
- the **invoices marked as paid** in the period that no payment settles, which
  is what the app records when the team marks an invoice as paid manually.

An invoice settled by a linked payment is never counted twice: the payment is
the money that actually entered the account. A paid invoice that was rectified
counts once with the amount of the corrective in force, in the period the
original was marked as paid. The corrective is not counted on its own and can
never be marked as paid. A draft is never counted.

Amounts are expressed in the currency of the team (`teams.stripe_currency`).
Payments always use that currency. An invoice issued in another currency is
converted with its exchange rate when the team is billed in euros, and skipped
when there is no usable rate, so the card never adds apples to oranges.
