<?php

use App\Enums\BookingStatus;
use App\Enums\DepositType;
use App\Enums\PaymentKind;
use App\Enums\PaymentMethod;
use App\Models\AvailabilityWindow;
use App\Models\Booking;
use App\Models\BookingSetting;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\Product;
use App\Models\User;
use App\Notifications\BookingConfirmed;
use App\Notifications\BookingPendingManual;
use App\Notifications\BookingPendingManualForPhotographer;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

use function Pest\Laravel\get;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-06-01 05:00:00', 'UTC'));

    $this->user = User::factory()->withPersonalTeam()->create();
    $this->team = $this->user->currentTeam;

    config([
        'picstome.bookings_feature_enabled' => true,
        'picstome.bookings_feature_admin_only' => true,
        'picstome.admin_emails' => [$this->user->email],
        'picstome.payments_fake' => true,
        'app.debug' => true,
    ]);

    BookingSetting::forTeam($this->team)->update([
        'timezone' => 'Europe/Madrid',
        'min_notice_hours' => 0,
        'slot_step_minutes' => 30,
        'buffer_minutes' => 15,
        'card_enabled' => true,
        'cancellation_policy' => 'The deposit is not refundable.',
    ]);

    AvailabilityWindow::factory()
        ->for($this->team)
        ->forWeekday(1, '09:00:00', '13:00:00')
        ->create();

    $this->product = Product::factory()->for($this->team)->create([
        'name' => 'Sunset session',
        'duration_minutes' => 60,
        'price' => 20000,
        'deposit_type' => DepositType::Fixed,
        'deposit_value' => 5000,
    ]);
});

it('shows the bookable products on the public profile when the public flag is on', function () {
    config(['picstome.bookings_public_profile' => true]);

    get('/@'.$this->team->handle)
        ->assertSuccessful()
        ->assertSee('Book a session')
        ->assertSee(route('handle.products', ['handle' => $this->team->handle]), false);
});

it('hides the booking section from the biolink by default', function () {
    get('/@'.$this->team->handle)
        ->assertSuccessful()
        ->assertDontSee('Book a session');
});

it('explains the monthly booking limit instead of showing a 404', function () {
    $this->team->update(['monthly_payment_limit' => 1]);

    Booking::factory()->for($this->team)->create([
        'status' => BookingStatus::Confirmed,
        'source' => 'public',
        'starts_at' => CarbonImmutable::parse('2026-06-01 09:00', 'Europe/Madrid'),
        'ends_at' => CarbonImmutable::parse('2026-06-01 10:00', 'Europe/Madrid'),
        'created_at' => now(),
    ]);

    get('/@'.$this->team->handle.'/book')
        ->assertSuccessful()
        ->assertSee('Not accepting bookings right now')
        ->assertSee('monthly booking limit of 1');
});

it('opens the public booking page', function () {
    Livewire::test('pages::handle.book', ['handle' => $this->team->handle])
        ->assertSet('step', 'datetime')
        ->assertSee('Sunset session')
        ->assertSee('09:00');
});

it('labels the details step as continue booking', function () {
    Livewire::test('pages::handle.book', ['handle' => $this->team->handle])
        ->call('selectDate', '2026-06-01')
        ->call('selectSlot', '09:00')
        ->call('continueToDetails')
        ->assertSee('Continue booking')
        ->assertDontSee('Continue to payment');
});

it('opens the public booking page from a product link', function () {
    get('/@'.$this->team->handle.'/book/'.$this->product->ulid)
        ->assertSuccessful()
        ->assertSee('Sunset session');
});

it('changes month on the first click', function () {
    Livewire::test('pages::handle.book', ['handle' => $this->team->handle])
        ->assertSee('June 2026')
        ->call('goToMonth', '2026-07')
        ->assertSee('July 2026')
        ->call('goToMonth', '2026-08')
        ->assertSee('August 2026');
});

it('opens the public calendar in the month requested in the query string', function () {
    Livewire::withQueryParams(['month' => '2026-07'])
        ->test('pages::handle.book', ['handle' => $this->team->handle])
        ->assertSet('month', '2026-07')
        ->assertSee('July 2026');
});

it('clamps the public calendar to the booking horizon', function () {
    BookingSetting::forTeam($this->team)->update(['horizon_days' => 45]);

    Livewire::test('pages::handle.book', ['handle' => $this->team->handle])
        ->call('goToMonth', '2027-06')
        ->assertSet('month', '2026-07');
});

it('ignores a month before today and an invalid month on the public calendar', function () {
    Livewire::test('pages::handle.book', ['handle' => $this->team->handle])
        ->call('goToMonth', '2020-01')
        ->assertSet('month', '2026-06')
        ->call('goToMonth', 'garbage')
        ->assertSet('month', '2026-06');
});

it('is not available when the feature is disabled', function () {
    config(['picstome.bookings_feature_enabled' => false]);

    get('/@'.$this->team->handle.'/book')->assertNotFound();
});

it('is not available for a team whose owner cannot see the feature', function () {
    config(['picstome.admin_emails' => []]);

    get('/@'.$this->team->handle.'/book')->assertNotFound();
});

it('preselects the deposit when the product asks for one', function () {
    // The studio configured a deposit, so that is the amount it expects to
    // collect from the booking. The full payment stays one click away.
    Livewire::test('pages::handle.book', ['handle' => $this->team->handle])
        ->assertSet('paymentKind', 'deposit');
});

it('preselects the full payment when the product has no deposit', function () {
    $this->product->update(['deposit_type' => DepositType::None, 'deposit_value' => 0]);

    Livewire::test('pages::handle.book', ['handle' => $this->team->handle])
        ->assertSet('paymentKind', 'full');
});

it('keeps the deposit preselected after choosing another product', function () {
    $second = Product::factory()->for($this->team)->create([
        'name' => 'Wedding session',
        'duration_minutes' => 60,
        'price' => 40000,
        'deposit_type' => DepositType::Percent,
        'deposit_value' => 30,
    ]);

    Livewire::test('pages::handle.book', ['handle' => $this->team->handle])
        ->call('setPaymentKind', 'full')
        ->assertSet('paymentKind', 'full')
        ->call('selectProduct', $second->id)
        ->assertSet('paymentKind', 'deposit');
});

it('lets the client choose the deposit and pays it with a card in fake mode', function () {
    Notification::fake();

    Livewire::test('pages::handle.book', ['handle' => $this->team->handle])
        ->call('selectDate', '2026-06-01')
        ->call('selectSlot', '09:00')
        ->call('continueToDetails')
        ->assertSet('step', 'details')
        ->set('form.name', 'Ana Torres')
        ->set('form.email', 'ana@example.com')
        ->set('form.phone', '+34 600 000 000')
        ->set('form.acceptedPolicy', true)
        ->call('submitDetails')
        ->assertSet('step', 'payment')
        ->call('setPaymentKind', 'deposit')
        ->call('payWithCard');

    $booking = Booking::query()->sole();

    expect($booking->status)->toBe(BookingStatus::Confirmed)
        ->and($booking->payment_kind)->toBe(PaymentKind::Deposit)
        ->and($booking->customer_name)->toBe('Ana Torres')
        ->and($booking->policy_snapshot)->toBe('The deposit is not refundable.')
        ->and($booking->photoshoot_id)->not->toBeNull();

    expect(Payment::query()->where('booking_id', $booking->id)->sole()->amount)->toBe(5000)
        ->and(Customer::query()->where('email', 'ana@example.com')->exists())->toBeTrue();

    Notification::assertSentOnDemand(BookingConfirmed::class);
});

it('requires the phone number when the photographer enabled it', function () {
    $this->team->update(['phone_required' => true]);

    Livewire::test('pages::handle.book', ['handle' => $this->team->handle])
        ->call('selectDate', '2026-06-01')
        ->call('selectSlot', '09:00')
        ->call('continueToDetails')
        ->set('form.name', 'Ana Torres')
        ->set('form.email', 'ana@example.com')
        ->set('form.acceptedPolicy', true)
        ->call('submitDetails')
        ->assertHasErrors('form.phone');
});

it('keeps the booking pending when only Bizum is available', function () {
    Notification::fake();

    BookingSetting::forTeam($this->team)->update([
        'card_enabled' => false,
    ]);

    $this->team->update([
        'bizum_enabled' => true,
        'bizum_phone' => '+34 600 000 000',
    ]);

    Livewire::test('pages::handle.book', ['handle' => $this->team->handle])
        ->call('selectDate', '2026-06-01')
        ->call('selectSlot', '09:00')
        ->call('continueToDetails')
        ->set('form.name', 'Ana Torres')
        ->set('form.email', 'ana@example.com')
        ->set('form.acceptedPolicy', true)
        ->call('submitDetails')
        ->assertSet('step', 'payment')
        ->call('setPaymentKind', 'deposit')
        ->call('payWithBizum')
        ->assertSet('step', 'bizum')
        ->assertSee('+34 600 000 000');

    $booking = Booking::query()->sole();

    expect($booking->status)->toBe(BookingStatus::PendingManual)
        ->and($booking->payment_method)->toBe(PaymentMethod::Bizum)
        ->and($booking->bizum_reference)->toBe('Ana-1');

    Notification::assertSentOnDemand(BookingPendingManual::class);
    Notification::assertSentTo($this->user, BookingPendingManualForPhotographer::class);
});

it('stores the invoice details the client enters before paying', function () {
    Livewire::test('pages::handle.book', ['handle' => $this->team->handle])
        ->call('selectDate', '2026-06-01')
        ->call('selectSlot', '09:00')
        ->call('continueToDetails')
        ->set('form.name', 'Ana Torres')
        ->set('form.email', 'ana@example.com')
        ->set('form.needsInvoice', true)
        ->set('form.legalName', 'Ana Torres Studio SL')
        ->set('form.taxId', 'b12345678')
        ->set('form.address', 'Calle Mayor 1')
        ->set('form.city', 'Madrid')
        ->set('form.postalCode', '28013')
        ->set('form.country', 'ES')
        ->set('form.acceptedPolicy', true)
        ->call('submitDetails')
        ->assertHasNoErrors()
        ->assertSet('step', 'payment');

    $customer = Customer::query()->where('email', 'ana@example.com')->sole();

    expect($customer->legal_name)->toBe('Ana Torres Studio SL')
        ->and($customer->tax_id)->toBe('B12345678')
        ->and($customer->address)->toBe('Calle Mayor 1')
        ->and($customer->city)->toBe('Madrid')
        ->and($customer->postal_code)->toBe('28013')
        ->and($customer->country)->toBe('ES');
});

it('requires the fiscal fields when the client asks for an invoice', function () {
    Livewire::test('pages::handle.book', ['handle' => $this->team->handle])
        ->call('selectDate', '2026-06-01')
        ->call('selectSlot', '09:00')
        ->call('continueToDetails')
        ->set('form.name', 'Ana Torres')
        ->set('form.email', 'ana@example.com')
        ->set('form.needsInvoice', true)
        ->set('form.acceptedPolicy', true)
        ->call('submitDetails')
        ->assertHasErrors(['form.legalName', 'form.taxId', 'form.address', 'form.city', 'form.postalCode', 'form.country']);
});

it('creates a request without payment for a request-only product', function () {
    Notification::fake();

    $this->product->update([
        'requires_payment' => false,
        'deposit_type' => DepositType::None,
        'deposit_value' => null,
    ]);

    Livewire::test('pages::handle.book', ['handle' => $this->team->handle])
        ->call('selectDate', '2026-06-01')
        ->call('selectSlot', '09:00')
        ->call('continueToDetails')
        ->set('form.name', 'Ana Torres')
        ->set('form.email', 'ana@example.com')
        ->set('form.acceptedPolicy', true)
        ->call('submitDetails');

    $booking = Booking::query()->sole();

    expect($booking->status)->toBe(BookingStatus::PendingConfirmation)
        ->and($booking->payment_method)->toBeNull()
        ->and($booking->photoshoot_id)->toBeNull()
        ->and($booking->balance_amount)->toBe(20000)
        ->and(Payment::count())->toBe(0);
});

it('allows the booking page without payment methods for a request-only product', function () {
    BookingSetting::forTeam($this->team)->update(['card_enabled' => false]);
    $this->team->update(['bizum_enabled' => false, 'bank_transfer_enabled' => false]);
    $this->product->update(['requires_payment' => false]);

    get('/@'.$this->team->handle.'/book')->assertSuccessful();
});

it('keeps the booking page closed without payment methods for normal products', function () {
    BookingSetting::forTeam($this->team)->update(['card_enabled' => false]);
    $this->team->update(['bizum_enabled' => false, 'bank_transfer_enabled' => false]);

    get('/@'.$this->team->handle.'/book')->assertNotFound();
});
