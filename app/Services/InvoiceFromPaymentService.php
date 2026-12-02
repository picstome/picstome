<?php

namespace App\Services;

use App\Enums\PaymentKind;
use App\Enums\PaymentStatus;
use App\Models\Booking;
use App\Models\BookingSetting;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceEvent;
use App\Models\InvoiceSetting;
use App\Models\Payment;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Creates a draft invoice from a payment, so a photographer can settle the
 * invoice of a payment with a couple of clicks.
 *
 * The invoice is always a draft: it is reviewed and issued by the user. The
 * type is chosen automatically, a complete invoice when the client has its
 * fiscal data and a simplified one when it only has a name and an email.
 */
class InvoiceFromPaymentService
{
    public function __construct(
        private readonly InvoiceService $snapshots,
        private readonly InvoiceTotalsService $totals,
    ) {}

    /**
     * Whether the team opted in and the client gave enough billing data.
     *
     * Without complete fiscal data the invoice would be simplified, so it is
     * not created automatically: the photographer can still generate it on
     * demand from the booking.
     */
    public function shouldAutoCreate(Payment $payment): bool
    {
        $settings = BookingSetting::forTeam($payment->team);

        if (! $settings->auto_create_invoices) {
            return false;
        }

        $customer = $this->customer($payment);

        if ($customer === null) {
            return false;
        }

        return $this->snapshots->missingCustomerFields(
            $this->snapshots->customerSnapshot($customer),
        ) === [];
    }

    /**
     * Create the draft invoice of a booking from its first completed payment.
     *
     * Used by the agenda when the team does not create invoices automatically.
     *
     * @throws ValidationException
     */
    public function createForBooking(Booking $booking, ?User $user = null): Invoice
    {
        $payments = $booking->payments()
            ->with('invoice')
            ->where('status', PaymentStatus::Completed->value)
            ->orderBy('completed_at')
            ->orderBy('id')
            ->get();

        if ($payments->isEmpty()) {
            throw ValidationException::withMessages([
                'payment' => __('Record a payment before generating the invoice.'),
            ]);
        }

        foreach ($payments as $payment) {
            if ($payment->invoice !== null) {
                return $payment->invoice;
            }
        }

        $first = $payments->first();

        if ($first->payment_kind === PaymentKind::Deposit) {
            $invoice = $this->createFromBookingDeposit($first, $user);

            foreach ($payments->skip(1) as $payment) {
                if ($payment->payment_kind === PaymentKind::Balance && $payment->invoice_id === null) {
                    $this->linkBalancePayment($payment, $user);
                }
            }

            return $invoice->fresh();
        }

        if ($first->payment_kind === PaymentKind::Balance) {
            return $this->linkBalancePayment($first, $user)
                ?? $this->createFromPayment($first, $user);
        }

        return $this->createFromPayment($first, $user);
    }

    /**
     * @throws ValidationException
     */
    public function createFromPayment(Payment $payment, ?User $user = null): Invoice
    {
        if ($payment->invoice) {
            throw ValidationException::withMessages([
                'payment' => __('This payment is already invoiced.'),
            ]);
        }

        return $this->createInvoice(
            $payment,
            $payment->amount / 100,
            $payment->description,
            $payment->booking_id !== null ? $payment->completed_at : null,
            null,
            $user,
        );
    }

    /**
     * An invoice for the full booking, with the deposit already linked and the
     * balance shown as pending.
     */
    public function createFromBookingDeposit(Payment $payment, ?User $user = null): Invoice
    {
        if ($payment->invoice) {
            throw ValidationException::withMessages([
                'payment' => __('This payment is already invoiced.'),
            ]);
        }

        $booking = $payment->booking()->firstOrFail();
        $description = $booking->product_name
            .' · '.$booking->starts_at->setTimezone($booking->timezone)->translatedFormat('j M Y');

        return $this->createInvoice(
            $payment,
            $booking->total_amount / 100,
            $description,
            null,
            $booking->balance_amount / 100,
            $user,
        );
    }

    /**
     * Link the balance payment to the invoice created for the deposit.
     */
    public function linkBalancePayment(Payment $payment, ?User $user = null): ?Invoice
    {
        $booking = $payment->booking()->first();

        if ($booking === null) {
            return null;
        }

        $invoice = Invoice::query()
            ->whereHas('payments', fn ($query) => $query->where('booking_id', $booking->id))
            ->first();

        if ($invoice === null) {
            return $this->createFromPayment($payment, $user);
        }

        $payment->update(['invoice_id' => $invoice->id]);
        $payment->unsetRelation('invoice');

        $invoice->load('payments');

        $pending = $invoice->pendingAmount();
        $updates = ['amount_due' => $pending];

        if ($invoice->paid_at === null && $pending <= 0) {
            $updates['paid_at'] = $payment->completed_at;
        }

        $invoice->update($updates);

        return $invoice;
    }

    private function createInvoice(
        Payment $payment,
        float $gross,
        string $description,
        ?CarbonInterface $paidAt,
        ?float $amountDue,
        ?User $user,
    ): Invoice {
        $team = $payment->team;

        $settings = $team->invoiceSetting ?? InvoiceSetting::firstOrCreate(
            ['team_id' => $team->id],
            config('invoices.defaults')
        );

        $customer = $this->customer($payment);
        $customerSnapshot = $this->snapshots->customerSnapshot($customer);

        $vatPercent = (float) $settings->vat_percent;
        $net = $vatPercent > 0 ? $gross / (1 + $vatPercent / 100) : $gross;

        $lineItems = [[
            'id' => (string) Str::uuid(),
            'description' => $description,
            'quantity' => 1,
            'unit_price' => round($net, 2),
        ]];

        $applyIrpf = (bool) $settings->apply_irpf;

        $totals = $this->totals->calculate(
            $lineItems,
            null,
            0,
            $vatPercent,
            (float) $settings->irpf_percent,
            $applyIrpf,
        );

        $invoice = $team->invoices()->create([
            'customer_id' => $customer?->id,
            'invoice_type' => $this->snapshots->missingCustomerFields($customerSnapshot) === []
                ? Invoice::TYPE_FULL
                : Invoice::TYPE_SIMPLIFIED,
            'issue_date' => now()->toDateString(),
            'due_date' => null,
            'currency' => strtoupper($payment->currency ?: $settings->currency),
            'vat_percent' => $settings->vat_percent,
            'vat_amount' => $totals['vat_amount'],
            'irpf_percent' => $settings->irpf_percent,
            'irpf_amount' => $totals['irpf_amount'],
            'subtotal' => $totals['subtotal'],
            'base_amount' => $totals['base_amount'],
            'total' => $totals['total'],
            'amount_due' => $amountDue ?? $totals['amount_due'],
            'paid_at' => $paidAt,
            'invoice_data' => [
                'line_items' => $lineItems,
                'issuer' => $this->snapshots->issuerSnapshot($settings),
                'customer' => $customerSnapshot,
                'payment_terms' => $settings->payment_terms,
                'notes' => $settings->notes,
                'apply_irpf' => $applyIrpf,
                'locale' => app()->getLocale(),
            ],
        ]);

        $payment->update(['invoice_id' => $invoice->id]);
        $payment->unsetRelation('invoice');

        $invoice->recordEvent(InvoiceEvent::CREATED, $user, [
            'payment_id' => $payment->id,
            'payment_amount' => $payment->amount,
            'payment_currency' => $payment->currency,
            'payment_date' => $payment->completed_at?->format('Y-m-d'),
        ]);

        return $invoice;
    }

    /**
     * The client of the payment, created by the platform when it was paid.
     */
    protected function customer(Payment $payment): ?Customer
    {
        if (blank($payment->customer_email)) {
            return null;
        }

        return $payment->team->customers()->where('email', $payment->customer_email)->first();
    }
}
