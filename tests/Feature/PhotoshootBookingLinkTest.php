<?php

use App\Enums\BookingStatus;
use App\Enums\PaymentKind;
use App\Enums\PaymentMethod;
use App\Models\Booking;
use App\Models\Product;
use App\Models\User;
use App\Services\Booking\BookingFulfilmentService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-06-01 05:00:00', 'UTC'));

    $this->user = User::factory()->withPersonalTeam()->create();
    $this->team = $this->user->currentTeam;

    config([
        'picstome.bookings_feature_enabled' => true,
        'picstome.bookings_feature_admin_only' => true,
        'picstome.admin_emails' => [$this->user->email],
    ]);

    $this->product = Product::factory()->for($this->team)->create([
        'name' => 'Sesion exteriores',
        'duration_minutes' => 90,
        'price' => 30000,
        'location_name' => 'Playa',
    ]);

    $this->booking = Booking::factory()->for($this->team)->forProduct($this->product)->create([
        'status' => BookingStatus::PendingManual,
        'payment_method' => PaymentMethod::Cash,
        'payment_kind' => PaymentKind::Full,
        'product_name' => 'Sesion exteriores',
        'customer_name' => 'Antonia',
        'total_amount' => 30000,
        'starts_at' => CarbonImmutable::parse('2026-09-17 16:00', 'Europe/Madrid'),
        'ends_at' => CarbonImmutable::parse('2026-09-17 17:30', 'Europe/Madrid'),
    ]);
});

it('keeps the real time of the session instead of a comment', function () {
    app(BookingFulfilmentService::class)->pay(
        $this->booking,
        PaymentKind::Full,
        PaymentMethod::Cash,
    );

    $photoshoot = $this->booking->fresh()->photoshoot;

    expect($photoshoot)->not->toBeNull()
        ->and($photoshoot->timeRange())->toBe('16:00 - 17:30')
        ->and($photoshoot->comment)->toBeNull()
        ->and($photoshoot->formatted_date)->toBe('2026-09-17');
});

it('links the photoshoot back to its booking', function () {
    app(BookingFulfilmentService::class)->pay(
        $this->booking,
        PaymentKind::Full,
        PaymentMethod::Cash,
    );

    $photoshoot = $this->booking->fresh()->photoshoot;

    expect($photoshoot->booking?->id)->toBe($this->booking->id);
});

it('leaves the time empty on a photoshoot created by hand', function () {
    $photoshoot = $this->team->photoshoots()->create([
        'name' => 'Manual session',
        'date' => '2026-10-01',
        'customer_name' => 'Walk in',
    ]);

    expect($photoshoot->timeRange())->toBeNull();
});

it('shows the time and the booking link on the photoshoot page', function () {
    app(BookingFulfilmentService::class)->pay(
        $this->booking,
        PaymentKind::Full,
        PaymentMethod::Cash,
    );

    $photoshoot = $this->booking->fresh()->photoshoot;

    actingAs($this->user)
        ->get(route('photoshoots.show', $photoshoot))
        ->assertSuccessful()
        ->assertSee('16:00 - 17:30')
        ->assertSee('booking='.$this->booking->id);
});

it('shows the session link in the booking detail', function () {
    app(BookingFulfilmentService::class)->pay(
        $this->booking,
        PaymentKind::Full,
        PaymentMethod::Cash,
    );

    $booking = $this->booking->fresh();
    $photoshoot = $booking->photoshoot;

    Livewire::actingAs($this->user)
        ->withQueryParams(['booking' => $booking->id])
        ->test('pages::bookings.index')
        ->assertSee('Open the session')
        ->assertSee('photoshoots/'.$photoshoot->id);
});

it('does not offer the session link for a booking without a photoshoot', function () {
    Livewire::actingAs($this->user)
        ->withQueryParams(['booking' => $this->booking->id])
        ->test('pages::bookings.index')
        ->assertDontSee('Open the session');
});

it('shows the time in the photoshoots list', function () {
    app(BookingFulfilmentService::class)->pay(
        $this->booking,
        PaymentKind::Full,
        PaymentMethod::Cash,
    );

    actingAs($this->user)
        ->get(route('photoshoots'))
        ->assertSuccessful()
        ->assertSee('16:00 - 17:30');
});
