<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Team;
use Carbon\CarbonInterface;

/**
 * Revenue collected by a team in a period.
 *
 * A photographer gets paid through Stripe or settles the invoice by hand, so
 * the revenue adds up both sources:
 *
 * - the payments completed in the period (stored in cents), and
 * - the invoices marked as paid in the period that no payment settles, which
 *   is what the app records when the team marks an invoice as paid manually.
 *
 * An invoice settled by a payment is never counted twice: the payment is the
 * money that actually entered the account. A paid invoice that was rectified
 * counts with the corrected amount in force.
 *
 * Amounts are expressed in the currency of the team. Payments are always
 * stored in that currency. An invoice issued in another currency is converted
 * with its exchange rate when the team is billed in euros, and skipped
 * otherwise, since there is no rate to convert it with.
 */
class RevenueService
{
    /**
     * Revenue collected during the last N days.
     */
    public function lastDays(Team $team, int $days = 30): float
    {
        return $this->between($team, now()->subDays($days), now());
    }

    /**
     * Revenue collected between two moments, both included.
     */
    public function between(Team $team, CarbonInterface $start, CarbonInterface $end): float
    {
        $currency = strtoupper((string) ($team->stripe_currency ?: 'EUR'));

        $payments = (float) $team->payments()
            ->whereBetween('completed_at', [$start, $end])
            ->sum('amount') / 100;

        $invoices = $team->invoices()
            ->whereIn('status', [Invoice::STATUS_ISSUED, Invoice::STATUS_RECTIFIED])
            ->whereNull('rectifies_invoice_id')
            ->with(['rectification'])
            ->get()
            ->filter(fn (Invoice $invoice) => $this->countsAsRevenue($invoice, $start, $end))
            ->sum(fn (Invoice $invoice) => $this->inTeamCurrency($invoice->invoiceInForce(), $currency));

        return round($payments + $invoices, 2);
    }

    /**
     * Whether an invoice chain counts as revenue in the period.
     *
     * The payment status lives on the original invoice, so a paid invoice that
     * was rectified afterwards still counts, with the amount of the corrective
     * in force. A completed payment is revenue on its own and is already in the
     * payments total, so it wins over the invoice mark and avoids counting the
     * same money twice.
     */
    private function countsAsRevenue(Invoice $invoice, CarbonInterface $start, CarbonInterface $end): bool
    {
        $inForce = $invoice->invoiceInForce();
        $paidAt = $invoice->getAttribute('paid_at') ?? $inForce->getAttribute('paid_at');

        if (! $paidAt instanceof CarbonInterface || ! $paidAt->between($start, $end)) {
            return false;
        }

        return ! Payment::query()
            ->whereIn('invoice_id', array_values(array_unique([$invoice->id, $inForce->id])))
            ->whereNotNull('completed_at')
            ->exists();
    }

    /**
     * Amount of the invoice in the currency of the team, or zero when it
     * cannot be converted.
     */
    private function inTeamCurrency(Invoice $invoice, string $currency): float
    {
        $amount = (float) $invoice->total;
        $invoiceCurrency = strtoupper((string) $invoice->currency);

        if ($invoiceCurrency === $currency) {
            return $amount;
        }

        $rate = (float) $invoice->exchange_rate;

        if ($rate <= 0) {
            return 0.0;
        }

        // Invoices store the rate to euros, so it is only usable when the team
        // is billed in euros.
        if ($currency === 'EUR') {
            return round($amount * $rate, 2);
        }

        if ($invoiceCurrency === 'EUR') {
            return round($amount / $rate, 2);
        }

        return 0.0;
    }
}
