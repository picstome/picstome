<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A photoshoot is the working folder of a booking, so it needs the real time
 * of the session.
 *
 * It used to store only the date and keep the time inside the free-text
 * `comment` ("Booked time: 16:00 - 17:30"), which is unusable for sorting,
 * reminders or calendar files. The two columns are nullable because a
 * photoshoot created by hand still has no time of its own.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('photoshoots', function (Blueprint $table) {
            $table->timestamp('starts_at')->nullable()->after('date');
            $table->timestamp('ends_at')->nullable()->after('starts_at');
        });

        // Backfill from the booking that created each photoshoot: it is the only
        // place where the real time is stored.
        DB::table('bookings')
            ->whereNotNull('photoshoot_id')
            ->whereNotNull('starts_at')
            ->orderBy('id')
            ->each(function (object $booking): void {
                DB::table('photoshoots')
                    ->where('id', $booking->photoshoot_id)
                    ->whereNull('starts_at')
                    ->update([
                        'starts_at' => $booking->starts_at,
                        'ends_at' => $booking->ends_at,
                        'updated_at' => now(),
                    ]);
            });
    }

    public function down(): void
    {
        Schema::table('photoshoots', function (Blueprint $table) {
            $table->dropColumn(['starts_at', 'ends_at']);
        });
    }
};
