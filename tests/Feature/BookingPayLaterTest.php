<?php

use App\Enums\BookingStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Exceptions\SlotUnavailableException;
use App\Models\AvailabilityWindow;
use App\Models\Booking;
use App\Models\BookingSetting;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Product;
use App\Models\User;
use App\Notifications\BookingConfirmed;
use App\Notifications\BookingPaid;
use App\Notifications\BookingRequested;
use App\Notifications\BookingRequestedForPhotographer;
use App\Services\Booking\BookingNotifier;
use App\Services\Booking\BookingPageGate;
use App\Services\Booking\BookingPlanLimitService;
use App\Services\Booking\BookingService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-06-01 05:00:00', 'UTC'));

    Notification::fake();

    $this->user = User::factory()->withPersonalTeam()->create();
    $this->team = $this->user->currentTeam;

    config([
        'picstome.bookings_feature_enabled' => true,
        'picstome.bookings_feature_admin_only' => true,
        'picstome.admin_emails' => [$this->user->email],
    ]);

    BookingSetting::forTeam($this->team)->update([
        'timezone' => 'Europe/Madrid',
        'min_notice_hours' => 0,
        'slot_step_minutes' => 30,
        'buffer_minutes' => 15,
    ]);

    AvailabilityWindow::factory()
        ->for($this->team)
        ->forWeekday(1, '09:00:00', '13:00:00')
        ->create();

    $this->product = Product::factory()->for($this->team)->withoutPayment()->create([
        'duration_minutes' => 60,
        'price' => 20000,
        'buffer_minutes' => null,
    ]);
});

it('creates a request without a payment or a photoshoot', function () {
    $booking = app(BookingService::class)->hold(
        $this->team,
        $this->product,
        CarbonImmutable::parse('2026-06-01 09:00', 'Europe/Madrid'),
        ['name' => 'Ana Torres', 'email' => 'ana@example.com'],
        requiresPayment: false,
    );

    expect($booking->status)->toBe(BookingStatus::PendingConfirmation)
        ->and($booking->payment_method)->toBeNull()
        ->and($booking->payment_kind)->toBeNull()
        ->and($booking->hold_expires_at)->toBeNull()
        ->and($booking->deposit_amount)->toBe(0)
        ->and($booking->balance_amount)->toBe(20000)
        ->and($booking->photoshoot_id)->toBeNull()
        ->and(Payment::count())->toBe(0);
});

it('keeps the slot blocked while the request waits for confirmation', function () {
    $startsAt = CarbonImmutable::parse('2026-06-01 09:00', 'Europe/Madrid');

    app(BookingService::class)->hold(
        $this->team,
        $this->product,
        $startsAt,
        ['name' => 'Ana Torres', 'email' => 'ana@example.com'],
        requiresPayment: false,
    );

    expect(fn () => app(BookingService::class)->hold(
        $this->team,
        $this->product,
        $startsAt,
        ['name' => 'Other client', 'email' => 'other@example.com'],
        requiresPayment: false,
    ))->toThrow(SlotUnavailableException::class);
});

it('sends the request notifications from the public page', function () {
    $this->product->update([
        'requires_payment' => false,
        'deposit_type' => null,
        'deposit_value' => null,
    ]);

    Livewire::test('pages::handle.book', ['handle' => $this->team->handle])
        ->call('selectDate', '2026-06-01')
        ->call('selectSlot', '09:00')
        ->call('continueToDetails')
        ->set('form.name', 'Ana Torres')
        ->set('form.email', 'ana@example.com')
        ->call('submitDetails');

    Notification::assertSentOnDemand(BookingRequested::class);
});

it('notifies both sides when a request is created', function () {
    $booking = app(BookingService::class)->hold(
        $this->team,
        $this->product,
        CarbonImmutable::parse('2026-06-01 09:00', 'Europe/Madrid'),
        ['name' => 'Ana Torres', 'email' => 'ana@example.com'],
        requiresPayment: false,
    );

    app(BookingNotifier::class)->requested($booking);

    Notification::assertSentOnDemand(BookingRequested::class);
    Notification::assertSentTo($this->user, BookingRequestedForPhotographer::class);
});

it('confirms the request without payment and creates the photoshoot', function () {
    $booking = app(BookingService::class)->hold(
        $this->team,
        $this->product,
        CarbonImmutable::parse('2026-06-01 09:00', 'Europe/Madrid'),
        ['name' => 'Ana Torres', 'email' => 'ana@example.com'],
        requiresPayment: false,
    );

    $confirmed = app(BookingService::class)->confirmWithoutPayment($booking);

    expect($confirmed->status)->toBe(BookingStatus::Confirmed)
        ->and($confirmed->photoshoot_id)->not->toBeNull()
        ->and($confirmed->photoshoot->name)->toBe('Ana Torres - '.$this->product->name)
        ->and($confirmed->photoshoot->starts_at->equalTo($confirmed->starts_at))->toBeTrue()
        ->and(Payment::count())->toBe(0);

    Notification::assertSentOnDemand(BookingConfirmed::class);
    Notification::assertSentTo($this->user, BookingPaid::class);
});

it('records a payment later without creating an invoice', function () {
    $booking = Booking::factory()->for($this->team)->forProduct($this->product)->create([
        'status' => BookingStatus::Confirmed,
        'starts_at' => CarbonImmutable::parse('2026-06-01 09:00', 'Europe/Madrid'),
        'ends_at' => CarbonImmutable::parse('2026-06-01 10:00', 'Europe/Madrid'),
        'total_amount' => 20000,
        'deposit_amount' => 0,
        'balance_amount' => 20000,
    ]);

    $payment = app(BookingService::class)->recordPayment($booking, 5000, PaymentMethod::Cash);

    expect($payment->amount)->toBe(5000)
        ->and($payment->status)->toBe(PaymentStatus::Completed)
        ->and($payment->invoice_id)->toBeNull()
        ->and(Invoice::count())->toBe(0)
        ->and($booking->fresh()->balance_amount)->toBe(15000);
});

it('rejects a payment above the pending amount', function () {
    $booking = Booking::factory()->for($this->team)->forProduct($this->product)->create([
        'starts_at' => CarbonImmutable::parse('2026-06-01 09:00', 'Europe/Madrid'),
        'ends_at' => CarbonImmutable::parse('2026-06-01 10:00', 'Europe/Madrid'),
        'total_amount' => 20000,
        'deposit_amount' => 0,
        'balance_amount' => 20000,
    ]);

    expect(fn () => app(BookingService::class)->recordPayment($booking, 20001, PaymentMethod::Cash))
        ->toThrow(InvalidArgumentException::class);

    expect($booking->payments()->count())->toBe(0);
});

it('counts requests against the monthly booking limit', function () {
    $this->team->update(['monthly_payment_limit' => 1]);

    Booking::factory()->for($this->team)->forProduct($this->product)->awaitingConfirmation()->create([
        'source' => 'public',
        'created_at' => now(),
    ]);

    expect(app(BookingPlanLimitService::class)->canReceive($this->team))->toBeFalse();
});

it('allows the booking page without a payment method when a request-only product exists', function () {
    $this->team->update(['bizum_enabled' => false, 'bank_transfer_enabled' => false]);
    BookingSetting::forTeam($this->team)->update(['card_enabled' => false]);

    expect(app(BookingPageGate::class)->canBook($this->team))->toBeTrue();
});

it('keeps requiring a payment method for normal products', function () {
    $this->product->update(['requires_payment' => true]);
    $this->team->update(['bizum_enabled' => false, 'bank_transfer_enabled' => false]);
    BookingSetting::forTeam($this->team)->update(['card_enabled' => false]);

    expect(app(BookingPageGate::class)->canBook($this->team))->toBeFalse();
});

it('does not expire a request waiting for confirmation', function () {
    $booking = Booking::factory()->for($this->team)->forProduct($this->product)->awaitingConfirmation()->create([
        'starts_at' => CarbonImmutable::parse('2026-06-01 09:00', 'Europe/Madrid'),
        'ends_at' => CarbonImmutable::parse('2026-06-01 10:00', 'Europe/Madrid'),
    ]);

    app(BookingService::class)->expirePending();

    expect($booking->fresh()->status)->toBe(BookingStatus::PendingConfirmation);
});
