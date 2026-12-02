<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Draft invoices are optional now.
 *
 * Existing teams keep creating them only when they opt in, so the default is
 * off and no existing behavior is silently changed for them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('booking_settings', function (Blueprint $table) {
            $table->boolean('auto_create_invoices')->default(false)->after('cancellation_policy');
        });
    }

    public function down(): void
    {
        Schema::table('booking_settings', function (Blueprint $table) {
            $table->dropColumn('auto_create_invoices');
        });
    }
};
