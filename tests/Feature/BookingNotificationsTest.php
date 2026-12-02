<?php

use App\Enums\BookingStatus;
use App\Enums\PaymentKind;
use App\Enums\PaymentMethod;
use App\Models\AvailabilityWindow;
use App\Models\Booking;
use App\Models\BookingSetting;
use App\Models\Customer;
use App\Models\Gallery;
use App\Models\Invoice;
use App\Models\InvoiceSetting;
use App\Models\Photoshoot;
use App\Models\Product;
use App\Models\Team;
use App\Models\User;
use App\Notifications\BookingCancelled;
use App\Notifications\BookingCancelledForPhotographer;
use App\Notifications\BookingConfirmed;
use App\Notifications\BookingPaid;
use App\Notifications\BookingPendingManual;
use App\Notifications\BookingPendingManualForPhotographer;
use App\Services\Booking\BookingFulfilmentService;
use App\Services\Booking\BookingService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-06-01 05:00:00', 'UTC'));

    Notification::fake();

    Storage::fake(config('picstome.disk'));

    $this->user = User::factory()->withPersonalTeam()->create();
    $this->team = $this->user->currentTeam;

    BookingSetting::forTeam($this->team)->update([
        'timezone' => 'Europe/Madrid',
        'min_notice_hours' => 0,
        'auto_create_invoices' => true,
    ]);

    AvailabilityWindow::factory()
        ->for($this->team)
        ->forWeekday(1, '09:00:00', '13:00:00')
        ->create();

    $this->product = Product::factory()->for($this->team)->create([
        'name' => 'Sunset session',
        'price' => 20000,
    ]);

    $customer = Customer::factory()->for($this->team)->create([
        'name' => 'Ana Torres',
        'email' => 'ana@example.com',
        'legal_name' => 'Ana Torres SL',
        'tax_id' => 'B10000001',
        'address' => 'Calle Mayor 1',
        'city' => 'Madrid',
        'postal_code' => '28013',
        'country' => 'ES',
    ]);

    $this->booking = Booking::factory()->for($this->team)->pending()->forProduct($this->product)->create([
        'starts_at' => CarbonImmutable::parse('2026-06-01 09:00', 'Europe/Madrid'),
        'ends_at' => CarbonImmutable::parse('2026-06-01 10:00', 'Europe/Madrid'),
        'customer_id' => $customer->id,
        'customer_email' => $customer->email,
        'deposit_amount' => 5000,
        'balance_amount' => 15000,
    ]);
});

it('notifies the client and the photographer when a booking is paid', function () {
    app(BookingFulfilmentService::class)->pay(
        $this->booking,
        PaymentKind::Full,
        PaymentMethod::Cash,
    );

    Notification::assertSentOnDemand(BookingConfirmed::class);
    Notification::assertSentTo($this->user, BookingPaid::class);
});

it('names the photoshoot after the client and the product', function () {
    app(BookingFulfilmentService::class)->pay(
        $this->booking,
        PaymentKind::Full,
        PaymentMethod::Cash,
    );

    $booking = $this->booking->fresh();

    expect($booking->photoshoot?->name)->toBe($booking->customer_name.' - '.$booking->product_name);
});

it('notifies the client and the photographer when a booking is cancelled', function () {
    app(BookingService::class)->cancel($this->booking, 'Bad weather');

    expect($this->booking->fresh()->status)->toBe(BookingStatus::Cancelled)
        ->and($this->booking->fresh()->cancellation_reason)->toBe('Bad weather');

    Notification::assertSentOnDemand(BookingCancelled::class);
    Notification::assertSentTo($this->user, BookingCancelledForPhotographer::class);
});

it('does not notify twice when an already cancelled booking is cancelled again', function () {
    $service = app(BookingService::class);

    $service->cancel($this->booking);
    $service->cancel($this->booking->fresh());

    Notification::assertSentOnDemandTimes(BookingCancelled::class, 1);
    Notification::assertSentToTimes($this->user, BookingCancelledForPhotographer::class, 1);
});

it('keeps teams isolated in the notification assertions', function () {
    $otherTeam = Team::factory()->create();

    app(BookingService::class)->cancel($this->booking);

    Notification::assertNotSentTo($otherTeam->owner, BookingCancelledForPhotographer::class);
});

it('deletes the photoshoot of a cancelled booking when it has no client material', function () {
    $photoshoot = Photoshoot::factory()->for($this->team)->create();
    $this->booking->update(['photoshoot_id' => $photoshoot->id]);

    app(BookingService::class)->cancel($this->booking);

    expect(Photoshoot::find($photoshoot->id))->toBeNull()
        ->and($this->booking->fresh()->photoshoot_id)->toBeNull();
});

it('keeps the photoshoot when it already has a gallery', function () {
    $photoshoot = Photoshoot::factory()->for($this->team)->create();
    Gallery::factory()->for($photoshoot)->create();
    $this->booking->update(['photoshoot_id' => $photoshoot->id]);

    app(BookingService::class)->cancel($this->booking);

    expect(Photoshoot::find($photoshoot->id))->not->toBeNull();
});

it('links the photographer email to the draft invoice', function () {
    app(BookingFulfilmentService::class)->pay(
        $this->booking,
        PaymentKind::Full,
        PaymentMethod::Cash,
    );

    $payment = $this->booking->payments()->where('payment_kind', 'full')->sole();
    $mail = (new BookingPaid($this->booking->fresh()))->toMail($this->user);

    expect($payment->invoice)->not->toBeNull()
        ->and($mail->actionUrl)->toBe(route('invoices.show', ['invoice' => $payment->invoice]));
});

it('notifies the photographer when a booking is left pending by Bizum', function () {
    app(BookingFulfilmentService::class)->markPendingManual($this->booking, PaymentKind::Deposit);

    Notification::assertSentOnDemand(BookingPendingManual::class);
    Notification::assertSentTo($this->user, BookingPendingManualForPhotographer::class);
});

it('keeps the customer card and the invoice in sync with the booking name', function () {
    $customer = Customer::factory()->for($this->team)->create([
        'name' => 'Old Name',
        'email' => 'new@example.com',
        'legal_name' => 'New Name SL',
        'tax_id' => 'B10000002',
        'address' => 'Calle Mayor 1',
        'city' => 'Madrid',
        'postal_code' => '28013',
        'country' => 'ES',
    ]);

    $booking = app(BookingService::class)->hold(
        $this->team,
        $this->product,
        CarbonImmutable::parse('2026-06-01 11:00', 'Europe/Madrid'),
        ['name' => 'New Name', 'email' => 'new@example.com'],
        PaymentMethod::Cash,
    );

    expect($customer->fresh()->name)->toBe('New Name')
        ->and($booking->customer_id)->toBe($customer->id);

    app(BookingFulfilmentService::class)->pay($booking, PaymentKind::Full, PaymentMethod::Cash);

    $payment = $booking->payments()->where('payment_kind', 'full')->sole();
    $invoice = $payment->invoice;

    expect($invoice)->not->toBeNull()
        ->and($invoice->paid_at)->not->toBeNull()
        ->and($invoice->customer_id)->toBe($customer->id)
        ->and($invoice->invoice_data['customer']['name'])->toBe('New Name')
        ->and($invoice->total)->toEqual('200.00');
});

it('issues the invoice automatically when the team enabled it and has fiscal data', function () {
    InvoiceSetting::factory()->for($this->team)->create();
    BookingSetting::forTeam($this->team)->update(['auto_issue_invoices' => true]);

    app(BookingFulfilmentService::class)->pay($this->booking, PaymentKind::Full, PaymentMethod::Cash);

    $invoice = $this->booking->payments()->where('payment_kind', 'full')->sole()->invoice;

    expect($invoice->status)->toBe(Invoice::STATUS_ISSUED)
        ->and($invoice->number)->not->toBeNull()
        ->and($invoice->paid_at)->not->toBeNull();
});

it('keeps the invoice as a draft when auto issue is on but fiscal data is missing', function () {
    InvoiceSetting::factory()->for($this->team)->create([
        'legal_name' => null,
        'tax_id' => null,
        'address' => null,
        'city' => null,
        'postal_code' => null,
    ]);
    BookingSetting::forTeam($this->team)->update(['auto_issue_invoices' => true]);

    app(BookingFulfilmentService::class)->pay($this->booking, PaymentKind::Full, PaymentMethod::Cash);

    $invoice = $this->booking->payments()->where('payment_kind', 'full')->sole()->invoice;

    expect($invoice->status)->toBe(Invoice::STATUS_DRAFT)
        ->and($invoice->number)->toBeNull();
});

it('notifies the client and the photographer when a manual booking is created', function () {
    $booking = app(BookingService::class)->createManual(
        $this->team,
        $this->product,
        CarbonImmutable::parse('2026-06-01 11:00', 'Europe/Madrid'),
        ['name' => 'Luis Ramos', 'email' => 'luis@example.com', 'legal_name' => 'Luis Ramos SL', 'tax_id' => 'B10000003', 'address' => 'Calle Mayor 1', 'city' => 'Madrid', 'postal_code' => '28013', 'country' => 'ES'],
    );

    expect($booking->status)->toBe(BookingStatus::Confirmed)
        ->and($booking->source)->toBe('manual');

    Notification::assertSentOnDemand(
        BookingConfirmed::class,
        fn (BookingConfirmed $notification, $channels, $notifiable): bool => $notifiable->routes['mail'] === 'luis@example.com'
            && $notification->booking->is($booking),
    );

    Notification::assertSentTo($this->user, BookingPaid::class);

    $clientBody = implode(' ', (new BookingConfirmed($booking))->toMail($this->user)->introLines);
    $photographerBody = implode(' ', (new BookingPaid($booking))->toMail($this->user)->introLines);

    expect($clientBody)->not->toContain('Paid now')
        ->and($clientBody)->toContain('Pending')
        ->and($photographerBody)->not->toContain('Paid now')
        ->and($photographerBody)->toContain('Pending');
});

it('records a deposit on a manual booking', function () {
    $booking = app(BookingService::class)->createManual(
        $this->team,
        $this->product,
        CarbonImmutable::parse('2026-06-01 11:00', 'Europe/Madrid'),
        ['name' => 'Luis Ramos', 'email' => 'luis@example.com', 'legal_name' => 'Luis Ramos SL', 'tax_id' => 'B10000003', 'address' => 'Calle Mayor 1', 'city' => 'Madrid', 'postal_code' => '28013', 'country' => 'ES'],
        paymentKind: PaymentKind::Deposit,
        paidAmount: 6000,
    );

    $payment = $booking->payments()->sole();
    $invoice = $payment->invoice;

    expect($booking->payment_kind)->toBe(PaymentKind::Deposit)
        ->and($booking->deposit_amount)->toBe(6000)
        ->and($booking->balance_amount)->toBe(14000)
        ->and($payment->amount)->toBe(6000)
        ->and($invoice->paidAmount())->toBe(60.0)
        ->and($invoice->pendingAmount())->toBe(140.0);

    Notification::assertSentOnDemand(BookingConfirmed::class);
    Notification::assertSentTo($this->user, BookingPaid::class);

    $clientBody = implode(' ', (new BookingConfirmed($booking))->toMail($this->user)->introLines);
    $photographerBody = implode(' ', (new BookingPaid($booking))->toMail($this->user)->introLines);

    expect($clientBody)->toContain('Paid now')
        ->and($clientBody)->toContain('Pending')
        ->and($photographerBody)->toContain('Paid now')
        ->and($photographerBody)->toContain('Pending');
});

it('records a full payment on a manual booking', function () {
    $booking = app(BookingService::class)->createManual(
        $this->team,
        $this->product,
        CarbonImmutable::parse('2026-06-01 11:00', 'Europe/Madrid'),
        ['name' => 'Luis Ramos', 'email' => 'luis@example.com', 'legal_name' => 'Luis Ramos SL', 'tax_id' => 'B10000003', 'address' => 'Calle Mayor 1', 'city' => 'Madrid', 'postal_code' => '28013', 'country' => 'ES'],
        paymentKind: PaymentKind::Full,
    );

    $payment = $booking->payments()->sole();

    expect($booking->payment_kind)->toBe(PaymentKind::Full)
        ->and($payment->amount)->toBe(20000)
        ->and($payment->invoice->isPaid())->toBeTrue();
});

it('invoices the full booking when only the deposit has been paid', function () {
    $payment = app(BookingFulfilmentService::class)->pay(
        $this->booking,
        PaymentKind::Deposit,
        PaymentMethod::Card,
    );

    $invoice = $payment->invoice;

    expect($invoice)->not->toBeNull()
        ->and((float) $invoice->total)->toBe(200.0)
        ->and($invoice->paidAmount())->toBe(50.0)
        ->and($invoice->pendingAmount())->toBe(150.0)
        ->and((float) $invoice->amount_due)->toBe(150.0)
        ->and($invoice->paid_at)->toBeNull()
        ->and($invoice->isPaid())->toBeFalse();
});

it('links the balance payment to the deposit invoice', function () {
    $deposit = app(BookingFulfilmentService::class)->pay(
        $this->booking,
        PaymentKind::Deposit,
        PaymentMethod::Card,
    );

    $balance = app(BookingFulfilmentService::class)->pay(
        $this->booking->fresh(),
        PaymentKind::Balance,
        PaymentMethod::Card,
    );

    $invoice = $deposit->fresh()->invoice;

    expect($balance->amount)->toBe(15000)
        ->and($balance->invoice_id)->toBe($invoice->id)
        ->and($this->team->invoices()->count())->toBe(1)
        ->and($invoice->fresh()->pendingAmount())->toBe(0.0)
        ->and((float) $invoice->fresh()->amount_due)->toBe(0.0)
        ->and($invoice->fresh()->isPaid())->toBeTrue();
});
