<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * Dates of a Monday-first month grid, including the leading and trailing days
 * that complete the weeks. Shared by the agenda, the public calendar and the
 * monthly availability editor.
 *
 * It also centralises the `Y-m` month string used by the `?month=` deep links,
 * so an URL copied or edited by hand can never crash a `CarbonImmutable::parse()`
 * call with an invalid value.
 */
class MonthGrid
{
    /**
     * A `Y-m` month string: four-digit year and a 01-12 month, no leading or
     * trailing characters.
     */
    public function isValidMonth(string $month): bool
    {
        return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) === 1;
    }

    /**
     * Start of the month requested in the URL, falling back to the current
     * month when the value is missing or invalid.
     */
    public function monthStart(?string $month, string $timezone): CarbonImmutable
    {
        if ($month === null || ! $this->isValidMonth($month)) {
            return CarbonImmutable::now($timezone)->startOfMonth();
        }

        return CarbonImmutable::parse($month.'-01', $timezone)->startOfMonth();
    }

    /**
     * Selected day for a month: today when the visible month is the current
     * one, otherwise its first day. It keeps the agenda side panel pointing at
     * something the visitor can actually see.
     */
    public function selectedDate(CarbonImmutable $monthStart, string $timezone): CarbonImmutable
    {
        $today = CarbonImmutable::now($timezone)->startOfDay();

        return $today->isSameMonth($monthStart) ? $today : $monthStart;
    }

    /**
     * @return array<int, CarbonImmutable>
     */
    public function days(CarbonImmutable $monthStart): array
    {
        $start = $monthStart->startOfMonth()->startOfWeek(CarbonImmutable::MONDAY);
        $end = $monthStart->endOfMonth()->endOfWeek(CarbonImmutable::SUNDAY);

        $days = [];

        for ($date = $start; $date->lessThanOrEqualTo($end); $date = $date->addDay()) {
            $days[] = $date;
        }

        return $days;
    }
}
