<?php

use App\Enums\PaymentKind;
use App\Enums\PaymentMethod;
use App\Models\AvailabilityWindow;
use App\Models\Booking;
use App\Models\BookingSetting;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceSetting;
use App\Models\Product;
use App\Models\Team;
use App\Models\User;
use App\Services\Booking\BookingFulfilmentService;
use App\Services\InvoiceFromPaymentService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-06-01 05:00:00', 'UTC'));

    Notification::fake();

    $this->user = User::factory()->withPersonalTeam()->create();
    $this->team = $this->user->currentTeam;

    BookingSetting::forTeam($this->team)->update([
        'timezone' => 'Europe/Madrid',
        'min_notice_hours' => 0,
    ]);

    AvailabilityWindow::factory()
        ->for($this->team)
        ->forWeekday(1, '09:00:00', '13:00:00')
        ->create();

    $this->product = Product::factory()->for($this->team)->create([
        'name' => 'Sunset session',
        'price' => 20000,
    ]);
});

/**
 * @return array{0: Booking, 1: Customer}
 */
function invoiceBooking(Team $team, Product $product, bool $withBillingData): array
{
    $customer = Customer::factory()->for($team)->create([
        'name' => 'Ana Torres',
        'email' => 'ana@example.com',
        'legal_name' => $withBillingData ? 'Ana Torres SL' : null,
        'tax_id' => $withBillingData ? 'B12345678' : null,
        'address' => $withBillingData ? 'Calle Mayor 1' : null,
        'city' => $withBillingData ? 'Madrid' : null,
        'postal_code' => $withBillingData ? '28013' : null,
        'country' => $withBillingData ? 'ES' : null,
    ]);

    $booking = Booking::factory()->for($team)->forProduct($product)->create([
        'customer_id' => $customer->id,
        'customer_email' => $customer->email,
        'starts_at' => CarbonImmutable::parse('2026-06-01 09:00', 'Europe/Madrid'),
        'ends_at' => CarbonImmutable::parse('2026-06-01 10:00', 'Europe/Madrid'),
        'total_amount' => 20000,
        'deposit_amount' => 0,
        'balance_amount' => 20000,
    ]);

    return [$booking, $customer];
}

it('does not create an invoice by default', function () {
    [$booking] = invoiceBooking($this->team, $this->product, withBillingData: true);

    app(BookingFulfilmentService::class)->pay($booking, PaymentKind::Full, PaymentMethod::Cash);

    expect(Invoice::count())->toBe(0)
        ->and($booking->fresh()->payments()->sole()->invoice_id)->toBeNull();
});

it('creates a draft when auto creation is enabled and the client has billing data', function () {
    BookingSetting::forTeam($this->team)->update(['auto_create_invoices' => true]);

    [$booking] = invoiceBooking($this->team, $this->product, withBillingData: true);

    app(BookingFulfilmentService::class)->pay($booking, PaymentKind::Full, PaymentMethod::Cash);

    $invoice = $booking->fresh()->payments()->sole()->invoice;

    expect($invoice)->not->toBeNull()
        ->and($invoice->status)->toBe(Invoice::STATUS_DRAFT)
        ->and($invoice->invoice_type)->toBe(Invoice::TYPE_FULL);
});

it('skips auto creation when the client has no billing data', function () {
    BookingSetting::forTeam($this->team)->update(['auto_create_invoices' => true]);

    [$booking] = invoiceBooking($this->team, $this->product, withBillingData: false);

    app(BookingFulfilmentService::class)->pay($booking, PaymentKind::Full, PaymentMethod::Cash);

    expect(Invoice::count())->toBe(0);
});

it('issues the auto-created invoice when auto issue is enabled and issuer data is complete', function () {
    InvoiceSetting::factory()->for($this->team)->create();
    BookingSetting::forTeam($this->team)->update([
        'auto_create_invoices' => true,
        'auto_issue_invoices' => true,
    ]);

    [$booking] = invoiceBooking($this->team, $this->product, withBillingData: true);

    app(BookingFulfilmentService::class)->pay($booking, PaymentKind::Full, PaymentMethod::Cash);

    $invoice = $booking->fresh()->payments()->sole()->invoice;

    expect($invoice->status)->toBe(Invoice::STATUS_ISSUED)
        ->and($invoice->number)->not->toBeNull();
});

it('generates a draft on demand without issuing it', function () {
    InvoiceSetting::factory()->for($this->team)->create();
    BookingSetting::forTeam($this->team)->update([
        'auto_create_invoices' => false,
        'auto_issue_invoices' => true,
    ]);

    [$booking] = invoiceBooking($this->team, $this->product, withBillingData: true);

    app(BookingFulfilmentService::class)->pay($booking, PaymentKind::Full, PaymentMethod::Cash);

    $invoice = app(InvoiceFromPaymentService::class)->createForBooking($booking->fresh(), $this->user);

    expect($invoice->status)->toBe(Invoice::STATUS_DRAFT)
        ->and($invoice->number)->toBeNull();
});

it('refuses to generate an invoice without a payment', function () {
    [$booking] = invoiceBooking($this->team, $this->product, withBillingData: true);

    expect(fn () => app(InvoiceFromPaymentService::class)->createForBooking($booking, $this->user))
        ->toThrow(ValidationException::class);
});
