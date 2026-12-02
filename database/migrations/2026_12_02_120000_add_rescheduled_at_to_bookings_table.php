<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tracks the last time the photographer moved a booking.
 *
 * The original date is not stored: rescheduling keeps the same booking, and
 * the notification receives the previous range before the update. This column
 * is enough to show the change and to raise the `SEQUENCE` of the calendar
 * file so an existing event is updated instead of duplicated.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->timestamp('rescheduled_at')->nullable()->after('confirmed_at');
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropColumn('rescheduled_at');
        });
    }
};
