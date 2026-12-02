<?php

namespace App\Services\Booking;

use App\Enums\BookingStatus;
use App\Enums\PaymentKind;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\Booking;
use App\Models\BookingSetting;
use App\Models\InvoiceSetting;
use App\Models\Payment;
use App\Models\Photoshoot;
use App\Notifications\BookingPendingManual;
use App\Notifications\BookingPendingManualForPhotographer;
use App\Services\InvoiceFromPaymentService;
use App\Services\InvoiceIssuanceService;
use App\Services\PaymentReference;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * Turns a paid booking into everything the photographer expects: a confirmed
 * session, a payment, a photoshoot, a draft invoice and the emails.
 *
 * Every entry point (Stripe webhook, success page, fake payments) calls the
 * same method, which is idempotent per payment kind: a booking is never
 * confirmed twice and a payment is never duplicated.
 */
class BookingFulfilmentService
{
    public function __construct(
        private readonly InvoiceFromPaymentService $invoices,
        private readonly BookingNotifier $notifier,
    ) {}

    /**
     * Record the money and confirm the booking.
     */
    public function pay(
        Booking $booking,
        PaymentKind $kind,
        PaymentMethod $method,
        ?string $stripePaymentIntentId = null,
        ?string $customerEmail = null,
    ): Payment {
        $payment = DB::transaction(function () use ($booking, $kind, $method, $stripePaymentIntentId, $customerEmail) {
            $booking = Booking::query()->whereKey($booking->id)->lockForUpdate()->firstOrFail();

            $existing = $booking->payments()
                ->where('payment_kind', $kind->value)
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            $amount = match ($kind) {
                PaymentKind::Deposit => $booking->deposit_amount,
                PaymentKind::Balance => $booking->balance_amount,
                PaymentKind::Full => $booking->total_amount,
            };

            $payment = $booking->team->payments()->create([
                'booking_id' => $booking->id,
                'amount' => $amount,
                'currency' => $booking->currency,
                'description' => $booking->product_name
                    .' · '.$booking->starts_at->setTimezone($booking->timezone)->translatedFormat('j M Y')
                    .' · '.match ($kind) {
                        PaymentKind::Deposit => __('Deposit'),
                        PaymentKind::Balance => __('Remaining balance'),
                        PaymentKind::Full => __('Full payment'),
                    },
                'customer_email' => $customerEmail ?? $booking->customer_email,
                'stripe_payment_intent_id' => $stripePaymentIntentId,
                'completed_at' => now(),
                'payment_kind' => $kind,
                'payment_method' => $method,
                'status' => PaymentStatus::Completed,
            ]);

            $photoshoot = $booking->photoshoot ?? $this->createPhotoshoot($booking);

            $booking->update([
                'status' => BookingStatus::Confirmed,
                'payment_method' => $method,
                'payment_kind' => $kind,
                'confirmed_at' => $booking->confirmed_at ?? now(),
                'hold_expires_at' => null,
                'photoshoot_id' => $photoshoot->id,
            ]);

            return $payment;
        });

        $this->createInvoiceDraft($payment);

        $this->notifier->confirmed($booking->fresh());

        return $payment;
    }

    /**
     * The client chose a manual method (Bizum or a bank transfer): the slot
     * stays held while the photographer confirms the money by hand.
     *
     * Both methods share the pending state and the reference; the
     * `payment_method` column is what tells them apart in the emails and the
     * agenda.
     */
    public function markPendingManual(
        Booking $booking,
        PaymentKind $kind,
        PaymentMethod $method = PaymentMethod::Bizum,
    ): Booking {
        $booking->update([
            'status' => BookingStatus::PendingManual,
            'payment_method' => $method,
            'payment_kind' => $kind,
            'bizum_reference' => $booking->bizum_reference
                ?: app(PaymentReference::class)->forBooking($booking),
            'hold_expires_at' => now()->addHours(config('bookings.bizum_expiry_hours')),
        ]);

        Notification::route('mail', $booking->customer_email)
            ->notify(new BookingPendingManual($booking));

        $owner = $booking->team->owner;

        if ($owner === null) {
            Log::warning('Pending booking has no owner to notify', ['booking' => $booking->ulid]);
        } else {
            $owner->notify(new BookingPendingManualForPhotographer($booking));
        }

        return $booking;
    }

    /**
     * The job that galleries, contracts and invoices attach to.
     */
    private function createPhotoshoot(Booking $booking): Photoshoot
    {
        $startsAt = $booking->starts_at->setTimezone($booking->timezone);

        return $booking->team->photoshoots()->create([
            'name' => $booking->photoshootName(),
            'date' => $startsAt->toDateString(),
            // The real time lives in its own columns, not in the comment: the
            // agenda, the calendar file and the reminders all need it.
            'starts_at' => $booking->starts_at,
            'ends_at' => $booking->ends_at,
            'customer_name' => $booking->customer_name,
            'customer_email' => $booking->customer_email,
            'customer_id' => $booking->customer_id,
            'location' => $booking->product?->location_name,
        ]);
    }

    /**
     * A draft invoice is ready for review; issuing it stays a human decision.
     */
    private function createInvoiceDraft(Payment $payment): void
    {
        try {
            if ($payment->invoice()->exists()) {
                return;
            }

            if (! $this->invoices->shouldAutoCreate($payment)) {
                return;
            }

            $invoice = match ($payment->payment_kind) {
                PaymentKind::Deposit => $this->invoices->createFromBookingDeposit($payment),
                PaymentKind::Balance => $this->invoices->linkBalancePayment($payment),
                default => $this->invoices->createFromPayment($payment),
            };

            if ($invoice !== null && $payment->payment_kind !== PaymentKind::Balance && $this->shouldAutoIssue($payment)) {
                app(InvoiceIssuanceService::class)->issue($invoice);
            }
        } catch (\Throwable $exception) {
            Log::warning('Booking invoice draft could not be created', [
                'payment_id' => $payment->id,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * Only when the photographer opted in and their fiscal data is complete:
     * issuing with missing data would produce a legally incomplete invoice.
     */
    private function shouldAutoIssue(Payment $payment): bool
    {
        $settings = BookingSetting::forTeam($payment->team);

        if (! $settings->auto_issue_invoices) {
            return false;
        }

        return InvoiceSetting::firstOrCreate(
            ['team_id' => $payment->team_id],
            config('invoices.defaults'),
        )->hasCompleteIssuerData();
    }
}
