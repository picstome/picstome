<?php

use App\Enums\BookingStatus;
use App\Enums\PaymentKind;
use App\Enums\PaymentMethod;
use App\Models\Booking;
use App\Models\User;
use App\Notifications\BookingPendingManualForPhotographer;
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

    $this->booking = Booking::factory()->for($this->team)->create([
        'status' => BookingStatus::Confirmed,
        'payment_method' => PaymentMethod::Transfer,
        'payment_kind' => PaymentKind::Full,
        'product_name' => 'Sunset session',
        'customer_name' => 'Ana Torres',
        'total_amount' => 20000,
        'starts_at' => CarbonImmutable::parse('2026-09-17 09:00', 'Europe/Madrid'),
        'ends_at' => CarbonImmutable::parse('2026-09-17 10:00', 'Europe/Madrid'),
    ]);
});

it('builds an agenda link that opens the booking itself', function () {
    $url = $this->booking->agendaUrl();

    expect($url)->toContain('booking='.$this->booking->id)
        ->and($url)->toContain('month=2026-09')
        ->and($url)->toContain('view=month');
});

it('opens the booking detail straight from the URL', function () {
    Livewire::actingAs($this->user)
        ->withQueryParams(['booking' => $this->booking->id])
        ->test('pages::bookings.index')
        ->assertSet('selectedBookingId', $this->booking->id)
        ->assertSet('month', '2026-09')
        ->assertSet('selectedDate', '2026-09-17')
        ->assertSee('Sunset session');
});

it('moves the calendar to the month of the linked booking', function () {
    $other = Booking::factory()->for($this->team)->create([
        'status' => BookingStatus::Confirmed,
        'product_name' => 'Winter session',
        'starts_at' => CarbonImmutable::parse('2027-02-10 09:00', 'Europe/Madrid'),
        'ends_at' => CarbonImmutable::parse('2027-02-10 10:00', 'Europe/Madrid'),
    ]);

    Livewire::actingAs($this->user)
        ->withQueryParams(['booking' => $other->id])
        ->test('pages::bookings.index')
        ->assertSet('month', '2027-02')
        ->assertSee('Winter session');
});

it('falls back to the plain agenda when the linked booking does not exist', function () {
    Livewire::actingAs($this->user)
        ->withQueryParams(['booking' => 999999])
        ->test('pages::bookings.index')
        ->assertSet('selectedBookingId', null)
        ->assertSee('Bookings');
});

it('ignores a booking that belongs to another team', function () {
    $foreign = Booking::factory()->create();

    Livewire::actingAs($this->user)
        ->withQueryParams(['booking' => $foreign->id])
        ->test('pages::bookings.index')
        ->assertSet('selectedBookingId', null);
});

it("uses the deep link in the photographer's pending payment email", function () {
    $body = (new BookingPendingManualForPhotographer($this->booking))
        ->toMail($this->user)
        ->actionText;

    expect($body)->toBe(__('Open the agenda'));

    $url = (new BookingPendingManualForPhotographer($this->booking))
        ->toMail($this->user)
        ->actionUrl;

    expect($url)->toContain('booking='.$this->booking->id);
});

it('opens the linked booking from a real request', function () {
    actingAs($this->user)
        ->get($this->booking->agendaUrl())
        ->assertSuccessful()
        ->assertSee('Sunset session');
});
