<?php

use App\Enums\BookingStatus;
use App\Exceptions\SlotUnavailableException;
use App\Models\AvailabilityWindow;
use App\Models\Booking;
use App\Models\BookingSetting;
use App\Models\Photoshoot;
use App\Models\Product;
use App\Models\User;
use App\Notifications\BookingRescheduled;
use App\Notifications\BookingRescheduledForPhotographer;
use App\Services\Booking\BookingCalendarFile;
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

    $this->product = Product::factory()->for($this->team)->create([
        'duration_minutes' => 60,
        'price' => 20000,
        'buffer_minutes' => null,
    ]);

    $this->booking = Booking::factory()
        ->for($this->team)
        ->forProduct($this->product)
        ->create([
            'starts_at' => CarbonImmutable::parse('2026-06-01 09:00', 'Europe/Madrid'),
            'ends_at' => CarbonImmutable::parse('2026-06-01 10:00', 'Europe/Madrid'),
            'customer_email' => 'ana@example.com',
            'total_amount' => 20000,
            'deposit_amount' => 5000,
            'balance_amount' => 15000,
        ]);
});

it('moves a confirmed booking and keeps the customer and the money', function () {
    $before = $this->booking->only([
        'product_id',
        'customer_id',
        'customer_name',
        'customer_email',
        'status',
        'total_amount',
        'deposit_amount',
        'balance_amount',
        'currency',
    ]);

    app(BookingService::class)->reschedule(
        $this->booking,
        CarbonImmutable::parse('2026-06-01 11:00', 'Europe/Madrid'),
    );

    $booking = $this->booking->fresh();

    expect($booking->starts_at->setTimezone('Europe/Madrid')->format('H:i'))->toBe('11:00')
        ->and($booking->ends_at->setTimezone('Europe/Madrid')->format('H:i'))->toBe('12:00')
        ->and($booking->rescheduled_at)->not->toBeNull()
        ->and($booking->only(array_keys($before)))->toEqual($before);
});

it('rejects a new time that overlaps another booking', function () {
    Booking::factory()->for($this->team)->forProduct($this->product)->create([
        'starts_at' => CarbonImmutable::parse('2026-06-01 11:00', 'Europe/Madrid'),
        'ends_at' => CarbonImmutable::parse('2026-06-01 12:00', 'Europe/Madrid'),
    ]);

    expect(fn () => app(BookingService::class)->reschedule(
        $this->booking,
        CarbonImmutable::parse('2026-06-01 11:00', 'Europe/Madrid'),
    ))->toThrow(SlotUnavailableException::class);

    expect($this->booking->fresh()->starts_at->setTimezone('Europe/Madrid')->format('H:i'))->toBe('09:00');
});

it('does not move a cancelled booking', function () {
    $this->booking->update([
        'status' => BookingStatus::Cancelled,
        'cancelled_at' => now(),
    ]);

    expect(fn () => app(BookingService::class)->reschedule(
        $this->booking->fresh(),
        CarbonImmutable::parse('2026-06-01 11:00', 'Europe/Madrid'),
    ))->toThrow(LogicException::class);
});

it('notifies both sides with the previous and the new time', function () {
    app(BookingService::class)->reschedule(
        $this->booking,
        CarbonImmutable::parse('2026-06-01 11:00', 'Europe/Madrid'),
    );

    Notification::assertSentOnDemand(
        BookingRescheduled::class,
        fn (BookingRescheduled $notification, $channels, $notifiable): bool => $notifiable->routes['mail'] === 'ana@example.com'
            && $notification->previousStartsAt->setTimezone('Europe/Madrid')->format('H:i') === '09:00',
    );

    Notification::assertSentTo($this->user, BookingRescheduledForPhotographer::class);
});

it('moves the photoshoot and clears the already sent reminders', function () {
    $photoshoot = Photoshoot::factory()->for($this->team)->create([
        'date' => '2026-06-01',
        'starts_at' => CarbonImmutable::parse('2026-06-01 09:00', 'Europe/Madrid'),
        'ends_at' => CarbonImmutable::parse('2026-06-01 10:00', 'Europe/Madrid'),
    ]);

    $this->booking->update(['photoshoot_id' => $photoshoot->id]);
    $this->booking->reminders()->create(['type' => 'reminder_first', 'sent_at' => now()]);

    app(BookingService::class)->reschedule(
        $this->booking,
        CarbonImmutable::parse('2026-06-08 11:00', 'Europe/Madrid'),
    );

    $photoshoot->refresh();

    expect($photoshoot->date->toDateString())->toBe('2026-06-08')
        ->and($photoshoot->starts_at->setTimezone('Europe/Madrid')->format('H:i'))->toBe('11:00')
        ->and($photoshoot->ends_at->setTimezone('Europe/Madrid')->format('H:i'))->toBe('12:00')
        ->and($this->booking->fresh()->reminders()->count())->toBe(0);
});

it('does nothing when the start has not changed', function () {
    app(BookingService::class)->reschedule(
        $this->booking,
        CarbonImmutable::parse('2026-06-01 09:00', 'Europe/Madrid'),
    );

    expect($this->booking->fresh()->rescheduled_at)->toBeNull();

    Notification::assertNothingSent();
});

it('can move the only booking of a day with a daily cap', function () {
    BookingSetting::forTeam($this->team)->update(['max_sessions_per_day' => 1]);

    app(BookingService::class)->reschedule(
        $this->booking,
        CarbonImmutable::parse('2026-06-01 11:00', 'Europe/Madrid'),
    );

    expect($this->booking->fresh()->starts_at->setTimezone('Europe/Madrid')->format('H:i'))->toBe('11:00');
});

it('extends the payment window of a pending booking', function () {
    $this->booking->update([
        'status' => BookingStatus::PendingPayment,
        'confirmed_at' => null,
        'hold_expires_at' => now()->addMinute(),
    ]);

    app(BookingService::class)->reschedule(
        $this->booking->fresh(),
        CarbonImmutable::parse('2026-06-01 11:00', 'Europe/Madrid'),
    );

    expect($this->booking->fresh()->hold_expires_at->greaterThan(now()->addMinutes(10)))->toBeTrue();
});

it('reschedules a booking whose product was deleted', function () {
    $this->product->delete();

    app(BookingService::class)->reschedule(
        $this->booking->fresh(),
        CarbonImmutable::parse('2026-06-01 11:00', 'Europe/Madrid'),
    );

    $booking = $this->booking->fresh();

    expect($booking->product_id)->toBeNull()
        ->and($booking->starts_at->setTimezone('Europe/Madrid')->format('H:i'))->toBe('11:00')
        ->and($booking->total_amount)->toBe(20000);
});

it('strikes through the previous date and time in both reschedule emails', function () {
    app(BookingService::class)->reschedule(
        $this->booking,
        CarbonImmutable::parse('2026-06-01 11:00', 'Europe/Madrid'),
    );

    $previousStartsAt = CarbonImmutable::parse('2026-06-01 09:00', 'Europe/Madrid');
    $previousEndsAt = CarbonImmutable::parse('2026-06-01 10:00', 'Europe/Madrid');
    $booking = $this->booking->fresh();

    $client = (string) (new BookingRescheduled($booking, $previousStartsAt, $previousEndsAt))
        ->toMail($this->user)
        ->render();

    $photographer = (string) (new BookingRescheduledForPhotographer($booking, $previousStartsAt, $previousEndsAt))
        ->toMail($this->user)
        ->render();

    expect($client)->toContain('Previous date:</strong> <del')
        ->and($client)->toContain($previousStartsAt->isoFormat('LL').'</del>')
        ->and($client)->toContain('09:00 - 10:00</del>')
        ->and($photographer)->toContain('Previous date:</strong> <del')
        ->and($photographer)->toContain($previousStartsAt->isoFormat('LL').'</del>')
        ->and($photographer)->toContain('09:00 - 10:00</del>');
});

it('raises the calendar sequence after a reschedule', function () {
    app(BookingService::class)->reschedule(
        $this->booking,
        CarbonImmutable::parse('2026-06-01 11:00', 'Europe/Madrid'),
    );

    $booking = $this->booking->fresh();

    expect(app(BookingCalendarFile::class)->for($booking))
        ->toContain('SEQUENCE:'.$booking->rescheduled_at->timestamp);
});
