<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\InvoiceEvent;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Builds the corrective invoice of an original invoice.
 *
 * A rectification can keep the amounts (wrong client name), change them
 * (wrong price) or cancel the invoice completely. The cancellation is a
 * corrective invoice with every amount at zero, so the invoice in force no
 * longer has money pending.
 */
class InvoiceRectificationService
{
    public function __construct(private readonly InvoiceIssuanceService $issuance) {}

    /**
     * Copy the original into a corrective draft with the same amounts.
     */
    public function createDraft(Invoice $original, string $reason, ?User $user = null): Invoice
    {
        $this->guard($original);

        $draft = Invoice::query()->create([
            'team_id' => $original->getAttribute('team_id'),
            'customer_id' => $original->customer_id,
            'invoice_type' => $original->invoice_type,
            'issue_date' => now()->toDateString(),
            'currency' => $original->currency,
            'exchange_rate' => $original->exchange_rate,
            'exchange_rate_date' => $original->exchange_rate_date,
            'vat_percent' => $original->vat_percent ?? 0,
            'vat_exemption_reason' => $original->vat_exemption_reason,
            'irpf_percent' => $original->irpf_percent ?? 0,
            'discount_type' => $original->discount_type,
            'discount_amount' => $original->discount_amount ?? 0,
            'discount_total' => $original->discount_total ?? 0,
            'subtotal' => $original->subtotal ?? 0,
            'base_amount' => $original->base_amount ?? 0,
            'vat_amount' => $original->vat_amount ?? 0,
            'vat_amount_eur' => $original->vat_amount_eur,
            'irpf_amount' => $original->irpf_amount ?? 0,
            'irpf_amount_eur' => $original->irpf_amount_eur,
            'total' => $original->total ?? 0,
            'amount_due' => $original->amount_due ?? 0,
            'rectifies_invoice_id' => $original->id,
            'rectification_type' => Invoice::RECTIFICATION_SUBSTITUTION,
            'rectification_reason' => $reason,
            'invoice_data' => $original->invoice_data,
        ]);

        $draft->recordEvent(InvoiceEvent::CREATED, $user, [
            'rectifies' => $original->getAttribute('full_number'),
        ]);

        return $draft;
    }

    /**
     * Issue a corrective invoice with every amount at zero.
     *
     * This is the full cancellation of an invoice: the original becomes
     * rectified and its amount in force is zero, so there is nothing left to
     * pay. The reason is kept in the corrective invoice and its audit trail.
     */
    public function cancel(Invoice $original, string $reason, ?User $user = null): Invoice
    {
        $draft = $this->createDraft($original, $reason, $user);
        $invoiceData = $original->getAttribute('invoice_data');

        $draft->update([
            'discount_amount' => 0,
            'discount_total' => 0,
            'subtotal' => 0,
            'base_amount' => 0,
            'vat_amount' => 0,
            'vat_amount_eur' => 0,
            'irpf_amount' => 0,
            'irpf_amount_eur' => 0,
            'total' => 0,
            'amount_due' => 0,
            'invoice_data' => is_array($invoiceData) ? $this->zeroedInvoiceData($invoiceData) : [],
        ]);

        return $this->issuance->issue($draft, $user);
    }

    /**
     * Reject an invoice that cannot be rectified again.
     *
     * @throws ValidationException
     */
    private function guard(Invoice $original): void
    {
        if (! $original->isIssued()) {
            throw ValidationException::withMessages([
                'invoice' => __('Only issued invoices can be rectified.'),
            ]);
        }

        if ($original->rectifications()->exists()) {
            throw ValidationException::withMessages([
                'invoice' => __('This invoice has already been rectified.'),
            ]);
        }
    }

    /**
     * Keep the line item descriptions but set their price to zero, so the
     * cancellation document still explains what is being cancelled.
     *
     * @param  array<string, mixed>  $invoiceData
     * @return array<string, mixed>
     */
    private function zeroedInvoiceData(array $invoiceData): array
    {
        if (isset($invoiceData['line_items']) && is_array($invoiceData['line_items'])) {
            $invoiceData['line_items'] = array_map(function (array $lineItem): array {
                $lineItem['unit_price'] = 0;

                return $lineItem;
            }, $invoiceData['line_items']);
        }

        return $invoiceData;
    }
}
