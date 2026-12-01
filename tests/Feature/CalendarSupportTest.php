<?php

use App\Models\CalendarBlock;
use App\Support\MonthGrid;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('builds a monday-first grid covering the whole weeks of a month', function () {
    $days = app(MonthGrid::class)->days(CarbonImmutable::parse('2026-06-01'));

    expect($days[0]->dayOfWeekIso)->toBe(1)
        ->and($days[array_key_last($days)]->dayOfWeekIso)->toBe(7)
        ->and(count($days) % 7)->toBe(0)
        ->and($days[0]->toDateString())->toBe('2026-06-01')
        ->and(collect($days)->contains(fn ($day) => $day->toDateString() === '2026-06-30'))->toBeTrue();
});

it('only accepts Y-m month strings from the URL', function () {
    $grid = app(MonthGrid::class);

    expect($grid->isValidMonth('2027-01'))->toBeTrue()
        ->and($grid->isValidMonth('2027-12'))->toBeTrue()
        ->and($grid->isValidMonth('2027-13'))->toBeFalse()
        ->and($grid->isValidMonth('2027-00'))->toBeFalse()
        ->and($grid->isValidMonth('2027-1'))->toBeFalse()
        ->and($grid->isValidMonth('garbage'))->toBeFalse()
        ->and($grid->isValidMonth(''))->toBeFalse();
});

it('falls back to the current month when the URL month is missing or invalid', function () {
    $this->travelTo(CarbonImmutable::parse('2026-06-15 10:00:00', 'UTC'));

    $grid = app(MonthGrid::class);

    expect($grid->monthStart(null, 'Europe/Madrid')->format('Y-m'))->toBe('2026-06')
        ->and($grid->monthStart('not-a-month', 'Europe/Madrid')->format('Y-m'))->toBe('2026-06')
        ->and($grid->monthStart('2027-01', 'Europe/Madrid')->format('Y-m'))->toBe('2027-01')
        ->and($grid->monthStart('2027-01', 'Europe/Madrid')->day)->toBe(1);
});

it('selects today inside the current month and the first day elsewhere', function () {
    $this->travelTo(CarbonImmutable::parse('2026-06-15 10:00:00', 'UTC'));

    $grid = app(MonthGrid::class);

    expect($grid->selectedDate(CarbonImmutable::parse('2026-06-01'), 'Europe/Madrid')->toDateString())
        ->toBe('2026-06-15')
        ->and($grid->selectedDate(CarbonImmutable::parse('2026-09-01'), 'Europe/Madrid')->toDateString())
        ->toBe('2026-09-01');
});

it('detects whether a block covers a whole day', function () {
    $dayStart = CarbonImmutable::parse('2026-06-05 00:00', 'Europe/Madrid');
    $dayEnd = $dayStart->endOfDay()->startOfSecond();

    $fullDay = new CalendarBlock([
        'starts_at' => $dayStart,
        'ends_at' => $dayEnd,
    ]);

    $partial = new CalendarBlock([
        'starts_at' => $dayStart->setTime(10, 0),
        'ends_at' => $dayStart->setTime(12, 0),
    ]);

    expect($fullDay->coversDay($dayStart, $dayEnd))->toBeTrue()
        ->and($partial->coversDay($dayStart, $dayEnd))->toBeFalse();
});
