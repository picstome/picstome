<?php

use App\Enums\BookingStatus;
use App\Enums\PaymentKind;
use App\Enums\PaymentMethod;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\User;
use App\Notifications\BookingConfirmed;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\get;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-06-01 05:00:00', 'UTC'));

    $this->user = User::factory()->withPersonalTeam()->create();
    $this->team = $this->user->currentTeam;
    $this->team->update(['handle' => 'estudionorte']);

    config([
        'picstome.bookings_feature_enabled' => true,
        'picstome.bookings_feature_admin_only' => true,
        'picstome.admin_emails' => [$this->user->email],
    ]);

    $this->booking = Booking::factory()->for($this->team)->create([
        'status' => BookingStatus::Confirmed,
        'payment_method' => PaymentMethod::Card,
        'payment_kind' => PaymentKind::Full,
        'product_name' => 'Sesion exteriores',
        'customer_name' => 'Ana Torres',
        'customer_email' => 'ana@example.com',
        'total_amount' => 30000,
        'starts_at' => CarbonImmutable::parse('2026-09-17 09:00', 'Europe/Madrid'),
        'ends_at' => CarbonImmutable::parse('2026-09-17 10:00', 'Europe/Madrid'),
    ]);
});

it('opens the booking success page from the emailed link', function () {
    // Regression: `mount()` took a `?string $booking` parameter while the
    // component also had a typed `Booking $booking` property. Livewire assigned
    // the raw ULID to the model before mount() ran, so every "View booking"
    // link in the confirmation email returned a 404.
    get('/@estudionorte/book/success?booking='.$this->booking->ulid)
        ->assertSuccessful()
        ->assertSee('Sesion exteriores')
        ->assertSee('Booking confirmed');
});

it('still answers 404 when there is no booking and no checkout session', function () {
    get('/@estudionorte/book/success')->assertNotFound();
});

it('answers 404 for a booking of another team', function () {
    $foreign = Booking::factory()->create();

    get('/@estudionorte/book/success?booking='.$foreign->ulid)->assertNotFound();
});

it('shows the transfer reference on the success page', function () {
    $this->booking->update([
        'status' => BookingStatus::PendingManual,
        'payment_method' => PaymentMethod::Transfer,
    ]);

    get('/@estudionorte/book/success?booking='.$this->booking->ulid)
        ->assertSuccessful()
        ->assertSee('Booking received')
        ->assertSee($this->booking->bizumReference());
});

it('shows a cancelled booking as cancelled', function () {
    $this->booking->update([
        'status' => BookingStatus::Cancelled,
        'cancelled_at' => now(),
        'cancellation_reason' => 'Bad weather',
    ]);

    get('/@estudionorte/book/success?booking='.$this->booking->ulid)
        ->assertSuccessful()
        ->assertSee('Booking cancelled')
        ->assertSee('This booking has been cancelled.')
        ->assertSee('Bad weather')
        ->assertDontSee('Booking confirmed')
        ->assertDontSee('Add to my calendar');
});

it('shows the refund note on a cancelled paid booking', function () {
    Payment::factory()->for($this->team)->create([
        'booking_id' => $this->booking->id,
        'amount' => 6000,
        'currency' => 'EUR',
        'completed_at' => now(),
    ]);

    $this->booking->update([
        'status' => BookingStatus::Cancelled,
        'cancelled_at' => now(),
    ]);

    get('/@estudionorte/book/success?booking='.$this->booking->ulid)
        ->assertSuccessful()
        ->assertSee('Paid now')
        ->assertSee('If a refund applies, the photographer will handle it separately.')
        ->assertDontSee('Pending');
});

it('shows an expired booking as expired', function () {
    $this->booking->update(['status' => BookingStatus::Expired]);

    get('/@estudionorte/book/success?booking='.$this->booking->ulid)
        ->assertSuccessful()
        ->assertSee('Booking expired')
        ->assertSee('This booking is no longer available. Please book another time.');
});

it('shows the total, what was paid and what is pending', function () {
    $this->booking->update([
        'total_amount' => 30000,
        'deposit_amount' => 6000,
        'balance_amount' => 24000,
    ]);

    Payment::factory()->for($this->team)->create([
        'booking_id' => $this->booking->id,
        'amount' => 6000,
        'currency' => 'EUR',
        'completed_at' => now(),
    ]);

    get('/@estudionorte/book/success?booking='.$this->booking->ulid)
        ->assertSuccessful()
        ->assertSee('Total')
        ->assertSee('300.00')
        ->assertSee('Paid now')
        ->assertSee('60.00')
        ->assertSee('Pending')
        ->assertSee('240.00');
});

it('hides the paid line when nothing has been charged yet', function () {
    get('/@estudionorte/book/success?booking='.$this->booking->ulid)
        ->assertSuccessful()
        ->assertDontSee('Paid now')
        ->assertSee('Pending')
        ->assertSee('300.00');
});

it('shows no pending line on a fully paid booking', function () {
    Payment::factory()->for($this->team)->create([
        'booking_id' => $this->booking->id,
        'amount' => 30000,
        'currency' => 'EUR',
        'completed_at' => now(),
    ]);

    get('/@estudionorte/book/success?booking='.$this->booking->ulid)
        ->assertSuccessful()
        ->assertSee('Paid now')
        ->assertDontSee('Pending');
});

it('points the confirmation email action at that page', function () {
    $url = (new BookingConfirmed($this->booking))->toMail($this->user)->actionUrl;

    expect($url)->toBe(route('handle.book.success', [
        'handle' => 'estudionorte',
        'booking' => $this->booking->ulid,
    ]));
});
