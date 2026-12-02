<?php

use App\Enums\BookingStatus;
use App\Enums\PaymentKind;
use App\Enums\PaymentMethod;
use App\Models\Booking;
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

it('points the confirmation email action at that page', function () {
    $url = (new BookingConfirmed($this->booking))->toMail($this->user)->actionUrl;

    expect($url)->toBe(route('handle.book.success', [
        'handle' => 'estudionorte',
        'booking' => $this->booking->ulid,
    ]));
});
