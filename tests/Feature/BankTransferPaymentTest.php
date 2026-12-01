<?php

use App\Enums\BookingStatus;
use App\Enums\DepositType;
use App\Enums\PaymentKind;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\AvailabilityWindow;
use App\Models\Booking;
use App\Models\BookingSetting;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Team;
use App\Models\User;
use App\Notifications\BookingPendingManual;
use App\Notifications\BookingPendingManualForPhotographer;
use App\Notifications\ManualPaymentPending;
use App\Notifications\ManualPaymentPendingForPhotographer;
use App\Services\Booking\BookingFulfilmentService;
use App\Services\Booking\BookingPageGate;
use App\Services\PaymentLinkService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake(config('picstome.disk'));
    Notification::fake();

    $this->travelTo(CarbonImmutable::parse('2026-06-01 05:00:00', 'UTC'));

    $this->user = User::factory()->withPersonalTeam()->create();
    $this->team = $this->user->currentTeam;
    $this->team->markOnboarded();

    config([
        'picstome.bookings_feature_enabled' => true,
        'picstome.bookings_feature_admin_only' => true,
        'picstome.admin_emails' => [$this->user->email],
        'picstome.payments_fake' => true,
    ]);
});

/**
 * A team configured for bank transfers only.
 */
function transferTeam(Team $team, array $overrides = []): Team
{
    $team->update(array_merge([
        'bank_transfer_enabled' => true,
        'bank_account_holder' => 'Ana Torres Studio SL',
        'bank_iban' => 'ES91 2100 0418 4502 0005 1332',
        'bank_instructions' => 'Send the transfer and reply with the receipt.',
    ], $overrides));

    return $team->fresh();
}

it('treats a bank transfer as unconfigured without a holder or account', function () {
    expect(transferTeam($this->team, ['bank_iban' => null])->canAcceptBankTransfers())->toBeFalse()
        ->and(transferTeam($this->team, ['bank_transfer_enabled' => false])->canAcceptBankTransfers())->toBeFalse()
        ->and(transferTeam($this->team)->canAcceptBankTransfers())->toBeTrue();
});

it('accepts any account number format, including non european ones', function () {
    $team = transferTeam($this->team, ['bank_iban' => 'CH93 0076 2011 6238 5295 7']);

    expect($team->canAcceptBankTransfers())->toBeTrue();
});

it('lets the gate open the booking page for a transfer-only team', function () {
    $team = transferTeam($this->team);

    Product::factory()->for($team)->create(['price' => 20000]);

    expect(app(BookingPageGate::class)->canPayWithTransfer($team))->toBeTrue()
        ->and(app(BookingPageGate::class)->canPayWithBizum($team))->toBeFalse()
        ->and(app(BookingPageGate::class)->canBook($team))->toBeTrue();
});

it('offers the bank transfer button at the payment step', function () {
    $team = transferTeam($this->team);

    BookingSetting::forTeam($team)->update([
        'timezone' => 'Europe/Madrid',
        'min_notice_hours' => 0,
        'card_enabled' => false,
    ]);

    AvailabilityWindow::factory()->for($team)->forWeekday(1, '09:00:00', '13:00:00')->create();
    $product = Product::factory()->for($team)->create([
        'price' => 20000,
        'duration_minutes' => 60,
        'deposit_type' => DepositType::Percent,
        'deposit_value' => 30,
    ]);

    // A deposit forces the payment step, which is where the method buttons live.
    Livewire::test('pages::handle.book', ['handle' => $team->handle])
        ->call('selectProduct', $product->id)
        ->call('selectDate', '2026-06-01')
        ->call('selectSlot', '09:00')
        ->call('continueToDetails')
        ->set('form.name', 'Ana Torres')
        ->set('form.email', 'ana@example.com')
        ->call('submitDetails')
        ->assertSet('step', 'payment')
        ->assertSee('Pay by bank transfer')
        ->call('payWithTransfer')
        ->assertSet('step', 'transfer')
        ->assertSee('ES91 2100 0418 4502 0005 1332');
});

it('shows the bank details once the client picks the transfer step', function () {
    $team = transferTeam($this->team);

    BookingSetting::forTeam($team)->update([
        'timezone' => 'Europe/Madrid',
        'min_notice_hours' => 0,
        'card_enabled' => false,
    ]);

    AvailabilityWindow::factory()->for($team)->forWeekday(1, '09:00:00', '13:00:00')->create();
    Product::factory()->for($team)->create(['price' => 20000, 'duration_minutes' => 60]);

    Livewire::test('pages::handle.book', ['handle' => $team->handle])
        ->call('selectProduct', $team->products()->sole()->id)
        ->call('selectDate', '2026-06-01')
        ->call('selectSlot', '09:00')
        ->set('form.name', 'Ana Torres')
        ->set('form.email', 'ana@example.com')
        ->call('submitDetails')
        ->assertSee('Ana Torres Studio SL')
        ->assertSee('ES91 2100 0418 4502 0005 1332');
});

it('leaves a booking pending when the client picks a bank transfer', function () {
    $team = transferTeam($this->team);

    $booking = Booking::factory()->for($team)->create([
        'status' => BookingStatus::PendingPayment,
        'payment_method' => PaymentMethod::Transfer,
        'total_amount' => 20000,
        'deposit_amount' => 0,
        'balance_amount' => 20000,
        'customer_email' => 'ana@example.com',
        'starts_at' => CarbonImmutable::parse('2026-06-10 09:00', 'Europe/Madrid'),
        'ends_at' => CarbonImmutable::parse('2026-06-10 10:00', 'Europe/Madrid'),
    ]);

    app(BookingFulfilmentService::class)
        ->markPendingManual($booking, PaymentKind::Full, PaymentMethod::Transfer);

    $booking->refresh();

    expect($booking->status)->toBe(BookingStatus::PendingManual)
        ->and($booking->payment_method)->toBe(PaymentMethod::Transfer)
        ->and($booking->bizum_reference)->not->toBeNull();

    Notification::assertSentOnDemand(BookingPendingManual::class);
    Notification::assertSentTo($this->user, BookingPendingManualForPhotographer::class);
});

it('names the bank transfer in the client email instead of Bizum', function () {
    $team = transferTeam($this->team);

    $booking = Booking::factory()->for($team)->create([
        'status' => BookingStatus::PendingManual,
        'payment_method' => PaymentMethod::Transfer,
        'payment_kind' => PaymentKind::Full,
        'total_amount' => 20000,
        'customer_email' => 'ana@example.com',
        'starts_at' => CarbonImmutable::parse('2026-06-10 09:00', 'Europe/Madrid'),
        'ends_at' => CarbonImmutable::parse('2026-06-10 10:00', 'Europe/Madrid'),
    ]);

    $body = implode(' ', (new BookingPendingManual($booking))->toMail($this->user)->introLines);

    expect($body)->toContain('ES91 2100 0418 4502 0005 1332')
        ->and($body)->toContain('Ana Torres Studio SL')
        ->and($body)->not->toContain('Send the Bizum to this phone');
});

it('keeps the Bizum wording for a Bizum booking', function () {
    $team = $this->team->fresh();
    $team->update(['bizum_enabled' => true, 'bizum_phone' => '600123123']);

    $booking = Booking::factory()->for($team)->create([
        'status' => BookingStatus::PendingManual,
        'payment_method' => PaymentMethod::Bizum,
        'payment_kind' => PaymentKind::Full,
        'total_amount' => 20000,
        'customer_email' => 'ana@example.com',
        'starts_at' => CarbonImmutable::parse('2026-06-10 09:00', 'Europe/Madrid'),
        'ends_at' => CarbonImmutable::parse('2026-06-10 10:00', 'Europe/Madrid'),
    ]);

    $body = implode(' ', (new BookingPendingManual($booking))->toMail($this->user)->introLines);

    expect($body)->toContain('Send the Bizum to this phone')
        ->and($body)->not->toContain('ES91 2100');
});

it('starts a pending bank transfer from a payment link', function () {
    $team = transferTeam($this->team);

    $payment = app(PaymentLinkService::class)->startManualPayment($team, [
        'amount' => 10000,
        'currency' => 'eur',
        'description' => 'Wedding session',
        'customer_name' => 'Ana Torres',
        'customer_email' => 'ana@example.com',
    ], PaymentMethod::Transfer);

    expect($payment->status)->toBe(PaymentStatus::PendingManual)
        ->and($payment->payment_method)->toBe(PaymentMethod::Transfer)
        ->and($payment->reference)->not->toBeNull();

    Notification::assertSentTo($this->user, ManualPaymentPendingForPhotographer::class);
    Notification::assertSentOnDemand(ManualPaymentPending::class);
});

it('records the transfer method when the client submits the public form', function () {
    // Regression: the public component computed the method but the call to
    // startManualPayment() dropped it, so every transfer request was stored as
    // a Bizum one and the client saw the phone instead of the account.
    $team = transferTeam($this->team);

    Livewire::test('pages::pay.show', [
        'handle' => $team->handle,
        'amount' => 100,
        'description' => 'Wedding session',
    ])
        ->call('showTransferForm')
        ->assertSet('manualMethod', 'transfer')
        ->set('name', 'Ana Torres')
        ->set('email', 'ana@example.com')
        ->call('payWithBizum')
        ->assertHasNoErrors();

    $payment = Payment::query()->sole();

    expect($payment->payment_method)->toBe(PaymentMethod::Transfer)
        ->and($payment->status)->toBe(PaymentStatus::PendingManual);
});

it('keeps bizum as the method when the client picks the Bizum form', function () {
    $team = $this->team->fresh();
    $team->update(['bizum_enabled' => true, 'bizum_phone' => '600123123']);

    Livewire::test('pages::pay.show', [
        'handle' => $team->handle,
        'amount' => 100,
        'description' => 'Wedding session',
    ])
        ->call('showBizumForm')
        ->assertSet('manualMethod', 'bizum')
        ->set('name', 'Ana Torres')
        ->set('email', 'ana@example.com')
        ->call('payWithBizum')
        ->assertHasNoErrors();

    expect(Payment::query()->sole()->payment_method)->toBe(PaymentMethod::Bizum);
});

it('refuses a transfer payment link when the team has no bank account', function () {
    $team = $this->team->fresh();

    expect(fn () => app(PaymentLinkService::class)->startManualPayment($team, [
        'amount' => 10000,
        'description' => 'Wedding session',
    ], PaymentMethod::Transfer))->toThrow(ValidationException::class);
});

it('shows the bank details on the payment request page', function () {
    $team = transferTeam($this->team);

    $payment = app(PaymentLinkService::class)->startManualPayment($team, [
        'amount' => 10000,
        'currency' => 'eur',
        'description' => 'Wedding session',
        'customer_name' => 'Ana Torres',
        'customer_email' => 'ana@example.com',
    ], PaymentMethod::Transfer);

    actingAs($this->user)
        ->get('/@'.$team->handle.'/pay/request/'.$payment->reference)
        ->assertSuccessful()
        ->assertSee('ES91 2100 0418 4502 0005 1332')
        ->assertSee('Ana Torres Studio SL')
        ->assertSee('Send the transfer and reply with the receipt.');
});

it('confirms a pending transfer and completes the payment', function () {
    $team = transferTeam($this->team);

    $payment = app(PaymentLinkService::class)->startManualPayment($team, [
        'amount' => 10000,
        'currency' => 'eur',
        'description' => 'Wedding session',
        'customer_name' => 'Ana Torres',
        'customer_email' => 'ana@example.com',
    ], PaymentMethod::Transfer);

    Livewire::actingAs($this->user)
        ->test('pages::payments')
        ->call('confirmManualPayment', $payment->id)
        ->assertHasNoErrors();

    expect($payment->fresh()->status)->toBe(PaymentStatus::Completed)
        ->and($payment->fresh()->payment_method)->toBe(PaymentMethod::Transfer);
});

it('lists the bank transfer in the booking agenda with its own label', function () {
    $team = transferTeam($this->team);

    $booking = Booking::factory()->for($team)->create([
        'status' => BookingStatus::PendingManual,
        'payment_method' => PaymentMethod::Transfer,
        'payment_kind' => PaymentKind::Full,
        'total_amount' => 20000,
        'deposit_amount' => 0,
        'balance_amount' => 20000,
        'customer_email' => 'ana@example.com',
        'customer_name' => 'Ana Torres',
        'product_name' => 'Sunset session',
        'starts_at' => CarbonImmutable::parse('2026-06-10 09:00', 'Europe/Madrid'),
        'ends_at' => CarbonImmutable::parse('2026-06-10 10:00', 'Europe/Madrid'),
    ]);

    Livewire::actingAs($this->user)
        ->test('pages::bookings.index')
        ->call('selectDay', '2026-06-10')
        ->call('showBooking', $booking->id)
        ->assertSee('Confirm transfer received');
});
