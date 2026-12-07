<?php

namespace App\Services\Booking;

use App\Enums\BookingStatus;
use App\Enums\PaymentKind;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Exceptions\BookingLimitReachedException;
use App\Exceptions\SlotUnavailableException;
use App\Models\Booking;
use App\Models\BookingSetting;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Team;
use App\Notifications\BookingCancelled;
use App\Notifications\BookingCancelledForPhotographer;
use App\Notifications\BookingRescheduled;
use App\Notifications\BookingRescheduledForPhotographer;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use InvalidArgumentException;
use LogicException;

/**
 * Creates, confirms, reschedules, cancels and expires bookings.
 *
 * Creating a hold serialises on the team row inside a transaction. A solo
 * photographer receives few bookings at a time, so a team-wide lock is
 * simpler and safer than a per-day lock table, and it makes the "check the
 * slot then write the booking" pair atomic. SQLite ignores the lock, which
 * is fine because its tests run sequentially.
 */
class BookingService
{
    public function __construct(
        private readonly AvailabilityService $availability,
        private readonly BookingNotifier $notifier,
        private readonly BookingPhotoshootService $photoshoots,
    ) {}

    /**
     * Reserve a slot while the client pays, or request it without paying.
     *
     * @param  array{name: string, email: string, phone?: ?string, notes?: ?string, customer_id?: ?int, legal_name?: ?string, tax_id?: ?string, address?: ?string, city?: ?string, state?: ?string, postal_code?: ?string, country?: ?string}  $customer
     */
    public function hold(
        Team $team,
        Product $product,
        CarbonImmutable $startsAt,
        array $customer,
        PaymentMethod $method = PaymentMethod::Card,
        ?string $policy = null,
        string $source = 'public',
        bool $requiresPayment = true,
    ): Booking {
        if ($product->team_id !== $team->id) {
            throw new InvalidArgumentException('The product does not belong to the team.');
        }

        return DB::transaction(function () use ($team, $product, $startsAt, $customer, $method, $policy, $source, $requiresPayment) {
            Team::query()->whereKey($team->id)->lockForUpdate()->firstOrFail();

            if ($source === 'public' && ! app(BookingPlanLimitService::class)->canReceive($team)) {
                throw new BookingLimitReachedException;
            }

            if (! $this->availability->isAvailable($team, $product, $startsAt)) {
                throw new SlotUnavailableException;
            }

            $settings = BookingSetting::forTeam($team);
            $total = $product->price;
            $deposit = $requiresPayment ? $product->depositAmount($settings) : 0;

            if (! $requiresPayment) {
                // The photographer confirms it by hand, so there is no payment
                // window to expire.
                $status = BookingStatus::PendingConfirmation;
                $expiresAt = null;
            } elseif ($method === PaymentMethod::Bizum) {
                $status = BookingStatus::PendingManual;
                $expiresAt = now()->addHours(config('bookings.bizum_expiry_hours'));
            } else {
                $status = BookingStatus::PendingPayment;
                $expiresAt = now()->addMinutes(config('bookings.hold_minutes'));
            }

            $customerModel = $this->customerFor($team, $customer);

            return $team->bookings()->create([
                'product_id' => $product->id,
                'customer_id' => $customerModel->id,
                'product_name' => $product->name,
                'duration_minutes' => $product->duration_minutes,
                'status' => $status,
                'starts_at' => $startsAt->utc(),
                'ends_at' => $startsAt->utc()->addMinutes($product->duration_minutes),
                'timezone' => $settings->timezone,
                'total_amount' => $total,
                'deposit_amount' => $deposit,
                'balance_amount' => max(0, $total - $deposit),
                'currency' => $product->currency,
                'customer_name' => $customer['name'],
                'customer_email' => $customer['email'],
                'customer_phone' => $customer['phone'] ?? null,
                'notes' => $customer['notes'] ?? null,
                'payment_method' => $requiresPayment ? $method : null,
                'payment_kind' => $requiresPayment ? PaymentKind::Full : null,
                'source' => $source,
                'hold_expires_at' => $expiresAt,
                'policy_snapshot' => $policy,
                'policy_accepted_at' => $policy !== null ? now() : null,
            ]);
        });
    }

    /**
     * Create a booking typed in by the photographer, for clients who book by
     * phone or in person.
     *
     * It is confirmed straight away because the photographer is the one
     * entering it. When money has already been received, the photographer can
     * record a deposit or the full payment in the same step. Otherwise the
     * booking stays confirmed but unpaid.
     *
     * @param  array{name: string, email: string, phone?: ?string, notes?: ?string, customer_id?: ?int, legal_name?: ?string, tax_id?: ?string, address?: ?string, city?: ?string, state?: ?string, postal_code?: ?string, country?: ?string}  $customer
     */
    public function createManual(
        Team $team,
        Product $product,
        CarbonImmutable $startsAt,
        array $customer,
        ?string $notes = null,
        ?PaymentKind $paymentKind = null,
        ?int $paidAmount = null,
    ): Booking {
        $booking = $this->hold(
            $team,
            $product,
            $startsAt,
            array_merge($customer, ['notes' => $notes]),
            PaymentMethod::Cash,
            null,
            'manual',
        );

        $booking = $this->confirm($booking, PaymentMethod::Cash);

        if ($paymentKind === null) {
            $photoshoot = $this->photoshoots->createFor($booking);

            $booking->update(['photoshoot_id' => $photoshoot->id]);

            $this->notifier->confirmed($booking->fresh());

            return $booking->fresh();
        }

        if ($paymentKind === PaymentKind::Deposit && $paidAmount !== null) {
            $paidAmount = min(max(0, $paidAmount), $booking->total_amount);

            $booking->update([
                'deposit_amount' => $paidAmount,
                'balance_amount' => max(0, $booking->total_amount - $paidAmount),
            ]);
        }

        app(BookingFulfilmentService::class)->pay(
            $booking->fresh(),
            $paymentKind,
            PaymentMethod::Cash,
        );

        return $booking->fresh();
    }

    /**
     * Resolve the client of the booking.
     *
     * An explicit id wins (the photographer picked an existing customer).
     * Otherwise the email is the identity: the customer is reused if the team
     * already has one and created when it does not, so manual bookings and the
     * public page feed the same address book.
     *
     * @param  array{name: string, email: string, phone?: ?string, notes?: ?string, customer_id?: ?int, legal_name?: ?string, tax_id?: ?string, address?: ?string, city?: ?string, state?: ?string, postal_code?: ?string, country?: ?string}  $customer
     */
    private function customerFor(Team $team, array $customer): Customer
    {
        $customerId = $customer['customer_id'] ?? null;

        if ($customerId !== null) {
            return $team->customers()->findOrFail($customerId);
        }

        $existing = $team->customers()->where('email', $customer['email'])->first();

        if ($existing === null) {
            return $team->customers()->create(array_merge([
                'email' => $customer['email'],
                'name' => $customer['name'],
                'phone' => $customer['phone'] ?? null,
            ], $this->customerFiscalData($customer)));
        }

        // The email is the identity, but the name typed in the latest booking
        // is newer than the address book: keep the customer card and the
        // invoices in sync with it.
        $updates = [];

        if (filled($customer['name']) && $existing->name !== $customer['name']) {
            $updates['name'] = $customer['name'];
        }

        if (filled($customer['phone'] ?? null) && $existing->phone !== $customer['phone']) {
            $updates['phone'] = $customer['phone'];
        }

        foreach ($this->customerFiscalData($customer) as $field => $value) {
            if ($value !== null && $existing->{$field} !== $value) {
                $updates[$field] = $value;
            }
        }

        if ($updates !== []) {
            $existing->update($updates);
        }

        return $existing;
    }

    /**
     * @param  array<string, mixed>  $customer
     * @return array<string, string|null>
     */
    private function customerFiscalData(array $customer): array
    {
        return [
            'legal_name' => filled($customer['legal_name'] ?? null) ? (string) $customer['legal_name'] : null,
            'tax_id' => filled($customer['tax_id'] ?? null) ? strtoupper((string) $customer['tax_id']) : null,
            'address' => filled($customer['address'] ?? null) ? (string) $customer['address'] : null,
            'city' => filled($customer['city'] ?? null) ? (string) $customer['city'] : null,
            'state' => filled($customer['state'] ?? null) ? (string) $customer['state'] : null,
            'postal_code' => filled($customer['postal_code'] ?? null) ? (string) $customer['postal_code'] : null,
            'country' => filled($customer['country'] ?? null) ? strtoupper((string) $customer['country']) : null,
        ];
    }

    /**
     * Turn a pending booking into a confirmed session.
     *
     * Payments and invoices are created by the payment fulfilment. The
     * photoshoot is created by the caller when the booking is confirmed
     * without a payment.
     */
    public function confirm(Booking $booking, PaymentMethod $method): Booking
    {
        if ($booking->status->isFinal()) {
            throw new LogicException('A finished booking cannot be confirmed.');
        }

        $booking->update([
            'status' => BookingStatus::Confirmed,
            'payment_method' => $method,
            'confirmed_at' => now(),
            'hold_expires_at' => null,
        ]);

        return $booking;
    }

    /**
     * Confirm a request that was booked without paying.
     *
     * The photographer is the one approving it, so the photoshoot is created
     * here and the standard confirmation emails are sent. No payment is
     * recorded: money can be recorded later from the agenda.
     */
    public function confirmWithoutPayment(Booking $booking): Booking
    {
        if ($booking->status !== BookingStatus::PendingConfirmation) {
            throw new LogicException('Only request-only bookings can be confirmed without payment.');
        }

        $confirmed = DB::transaction(function () use ($booking): Booking {
            Team::query()->whereKey($booking->team_id)->lockForUpdate()->firstOrFail();

            $booking->refresh();

            if ($booking->status !== BookingStatus::PendingConfirmation) {
                throw new LogicException('Only request-only bookings can be confirmed without payment.');
            }

            $photoshoot = $this->photoshoots->createFor($booking);

            $booking->update([
                'status' => BookingStatus::Confirmed,
                'confirmed_at' => now(),
                'hold_expires_at' => null,
                'photoshoot_id' => $photoshoot->id,
            ]);

            return $booking;
        });

        $this->notifier->confirmed($confirmed->fresh());

        return $confirmed->fresh();
    }

    public function cancel(Booking $booking, ?string $reason = null): Booking
    {
        if ($booking->status === BookingStatus::Cancelled) {
            return $booking;
        }

        $booking->update([
            'status' => BookingStatus::Cancelled,
            'cancelled_at' => now(),
            'cancellation_reason' => $reason,
            'hold_expires_at' => null,
        ]);

        $this->notifyCancelled($booking);

        $this->removePhotoshoot($booking);

        return $booking;
    }

    /**
     * Record money received outside the public checkout.
     *
     * It deliberately does not create an invoice: invoices are generated
     * separately when the photographer needs one.
     */
    public function recordPayment(Booking $booking, int $amount, PaymentMethod $method): Payment
    {
        if ($booking->status !== BookingStatus::Confirmed) {
            throw new LogicException('Only confirmed bookings can record a payment.');
        }

        return DB::transaction(function () use ($booking, $amount, $method): Payment {
            $booking = Booking::query()->whereKey($booking->id)->lockForUpdate()->firstOrFail();

            $paid = (int) $booking->payments()
                ->where('status', PaymentStatus::Completed->value)
                ->sum('amount');
            $pending = max(0, $booking->total_amount - $paid);

            if ($amount <= 0 || $amount > $pending) {
                throw new InvalidArgumentException('The amount is not valid for this booking.');
            }

            $payment = $booking->team->payments()->create([
                'booking_id' => $booking->id,
                'amount' => $amount,
                'currency' => $booking->currency,
                'description' => $booking->product_name
                    .' · '.$booking->starts_at->setTimezone($booking->timezone)->translatedFormat('j M Y')
                    .' · '.__('Payment recorded'),
                'customer_email' => $booking->customer_email,
                'completed_at' => now(),
                'payment_kind' => $paid + $amount >= $booking->total_amount
                    ? PaymentKind::Full
                    : ($paid > 0 ? PaymentKind::Balance : PaymentKind::Deposit),
                'payment_method' => $method,
                'status' => PaymentStatus::Completed,
            ]);

            $booking->update([
                'balance_amount' => max(0, $booking->total_amount - ($paid + $amount)),
            ]);

            return $payment;
        });
    }

    /**
     * Move a booking to another start, keeping the same session.
     *
     * Only the photographer reschedules, so no client-facing rules are needed:
     * the booking id, customer, amounts, payments and invoice stay untouched.
     * The photoshoot is moved with the booking, the reminders are recalculated
     * and both sides receive a notification with the old and new range.
     *
     * The new start is validated inside the same team lock used by hold(), and
     * the booking itself is excluded from the availability check so its own
     * current range does not block the move.
     */
    public function reschedule(Booking $booking, CarbonImmutable $startsAt): Booking
    {
        if (! in_array($booking->status, [
            BookingStatus::PendingPayment,
            BookingStatus::PendingManual,
            BookingStatus::PendingConfirmation,
            BookingStatus::Confirmed,
        ], true)) {
            throw new LogicException('Only pending or confirmed bookings can be rescheduled.');
        }

        $team = $booking->team;

        $previousStartsAt = $booking->starts_at;
        $previousEndsAt = $booking->ends_at;

        $changed = DB::transaction(function () use ($booking, $team, $startsAt): bool {
            Team::query()->whereKey($team->id)->lockForUpdate()->firstOrFail();

            $booking->refresh();

            if ($startsAt->utc()->equalTo($booking->starts_at)) {
                return false;
            }

            if (! $this->availability->isAvailableForBooking($team, $booking, $startsAt, $booking)) {
                throw new SlotUnavailableException;
            }

            $this->applyNewTime($booking, $startsAt->utc());

            return true;
        });

        if (! $changed) {
            return $booking->fresh();
        }

        $this->notifyRescheduled($booking->fresh(), $previousStartsAt, $previousEndsAt);

        return $booking->fresh();
    }

    /**
     * Persist the new range and keep everything that mirrors it in sync.
     *
     * A pending booking extends its payment window: otherwise a hold that was
     * about to expire could release the new slot minutes after the move.
     */
    private function applyNewTime(Booking $booking, CarbonImmutable $startsAt): void
    {
        $endsAt = $startsAt->addMinutes($booking->duration_minutes);

        $attributes = [
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'rescheduled_at' => now(),
        ];

        if ($booking->status->isAwaitingPayment()) {
            $attributes['hold_expires_at'] = $booking->status === BookingStatus::PendingManual
                ? now()->addHours(config('bookings.bizum_expiry_hours'))
                : now()->addMinutes(config('bookings.hold_minutes'));
        }

        $booking->update($attributes);

        // Reminders are claimed by (booking, type); keeping the old rows would
        // stop the new date from ever receiving its 72 h and 24 h emails.
        $booking->reminders()->delete();

        // The photoshoot mirrors the booking in three columns: the range and
        // the plain date used by the sessions list, the dashboard and the
        // customer page. The date is the local one, not the UTC one, so a
        // session after midnight keeps the day the photographer sees.
        $booking->photoshoot?->update([
            'date' => $startsAt->setTimezone($booking->timezone)->toDateString(),
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
        ]);
    }

    /**
     * A reschedule is relevant to both sides, like a cancellation.
     */
    private function notifyRescheduled(
        Booking $booking,
        CarbonInterface $previousStartsAt,
        CarbonInterface $previousEndsAt,
    ): void {
        Notification::route('mail', $booking->customer_email)
            ->notify(new BookingRescheduled($booking, $previousStartsAt, $previousEndsAt));

        $owner = $booking->team->owner;

        if ($owner === null) {
            Log::warning('Rescheduled booking has no owner to notify', ['booking' => $booking->ulid]);

            return;
        }

        $owner->notify(new BookingRescheduledForPhotographer($booking, $previousStartsAt, $previousEndsAt));
    }

    /**
     * A cancelled session must not keep a ghost job in the photoshoots list.
     * Galleries and contracts are never destroyed: if the session already has
     * client material, the photoshoot is kept and the situation is logged.
     */
    private function removePhotoshoot(Booking $booking): void
    {
        $photoshoot = $booking->photoshoot;

        if ($photoshoot === null) {
            return;
        }

        if ($photoshoot->galleries()->exists() || $photoshoot->contracts()->exists()) {
            Log::warning('Cancelled booking keeps its photoshoot because it has galleries or contracts', [
                'booking' => $booking->ulid,
                'photoshoot' => $photoshoot->id,
            ]);

            return;
        }

        $photoshoot->delete();
    }

    /**
     * The client and the photographer both need to know; the calendar is not
     * an inbox.
     */
    private function notifyCancelled(Booking $booking): void
    {
        Notification::route('mail', $booking->customer_email)
            ->notify(new BookingCancelled($booking));

        $owner = $booking->team->owner;

        if ($owner === null) {
            Log::warning('Cancelled booking has no owner to notify', ['booking' => $booking->ulid]);

            return;
        }

        $owner->notify(new BookingCancelledForPhotographer($booking));
    }

    /**
     * Release the slots of pending bookings whose payment window closed.
     *
     * The availability query already ignores expired holds, so this only
     * tidies the state and lets the agenda show the booking as expired.
     */
    public function expirePending(): int
    {
        return Booking::query()
            ->whereIn('status', [
                BookingStatus::PendingPayment->value,
                BookingStatus::PendingManual->value,
            ])
            ->whereNotNull('hold_expires_at')
            ->where('hold_expires_at', '<=', now())
            ->update([
                'status' => BookingStatus::Expired->value,
                'updated_at' => now(),
            ]);
    }
}
