<?php

namespace App\Notifications\Concerns;

use App\Models\Booking;
use Laravel\Cashier\Cashier;

/**
 * Total / Paid now / Pending lines shared by the booking emails.
 *
 * The amounts come from `Booking::paidAmount()` and
 * `Booking::pendingAmount()` so a reminder, a confirmation and the invoice can
 * never disagree. A booking that was never paid only shows "Total" and
 * "Pending", which is what the reminder needs most.
 */
trait FormatsBookingAmounts
{
    use FormatsEmailRows;

    /**
     * @param  bool  $showTotal  Show the total before the paid/pending split.
     * @param  bool  $onlyWhenOwed  Skip the block entirely when nothing is paid
     *                              and nothing is owed (defensive, e.g. a free
     *                              session).
     * @return array<int, string> Bold "Label: value" rows, in reading order.
     */
    protected function bookingAmountRows(
        Booking $booking,
        bool $showTotal = true,
        bool $onlyWhenOwed = true,
    ): array {
        $paid = $booking->paidAmount();
        $pending = $booking->pendingAmount();

        if ($onlyWhenOwed && $paid === 0 && $pending <= 0) {
            return [];
        }

        $rows = [];

        if ($showTotal) {
            $rows[] = $this->row(__('Total'), $this->bookingMoney($booking, $booking->total_amount));
        }

        if ($paid > 0) {
            $rows[] = $this->row(__('Paid now'), $this->bookingMoney($booking, $paid));
        }

        if ($pending > 0) {
            $rows[] = $this->row(__('Pending'), $this->bookingMoney($booking, $pending));
        }

        return $rows;
    }

    protected function bookingMoney(Booking $booking, int $minorUnits): string
    {
        return Cashier::formatAmount($minorUnits, $booking->currency);
    }
}
