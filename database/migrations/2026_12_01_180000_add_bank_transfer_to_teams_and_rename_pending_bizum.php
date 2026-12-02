<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Bank transfer joins Bizum as a manual payment method.
 *
 * Both work the same way: the client sends the money outside the app and the
 * photographer confirms it by hand. Instead of adding a second pending state,
 * `pending_bizum` becomes `pending_manual` in bookings and payments; the
 * `payment_method` column still tells Bizum from a bank transfer.
 *
 * The unique reference used to reconcile the transfer keeps its column name
 * (`bookings.bizum_reference`) to avoid a destructive rename on live data, but
 * the model now calls it the payment reference.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('bookings')
            ->where('status', 'pending_bizum')
            ->update(['status' => 'pending_manual', 'updated_at' => now()]);

        DB::table('payments')
            ->where('status', 'pending_bizum')
            ->update(['status' => 'pending_manual', 'updated_at' => now()]);

        Schema::table('teams', function (Blueprint $table) {
            // Same shape as the Bizum block: on/off plus the data the client
            // needs. The IBAN is free text on purpose, so accounts outside
            // Spain and outside the EU keep working.
            $table->boolean('bank_transfer_enabled')->default(false)->after('bizum_instructions');
            $table->string('bank_account_holder', 120)->nullable()->after('bank_transfer_enabled');
            $table->string('bank_iban', 64)->nullable()->after('bank_account_holder');
            $table->text('bank_instructions')->nullable()->after('bank_iban');
        });
    }

    public function down(): void
    {
        Schema::table('teams', function (Blueprint $table) {
            $table->dropColumn([
                'bank_transfer_enabled',
                'bank_account_holder',
                'bank_iban',
                'bank_instructions',
            ]);
        });

        DB::table('bookings')
            ->where('status', 'pending_manual')
            ->update(['status' => 'pending_bizum', 'updated_at' => now()]);

        DB::table('payments')
            ->where('status', 'pending_manual')
            ->update(['status' => 'pending_bizum', 'updated_at' => now()]);
    }
};
