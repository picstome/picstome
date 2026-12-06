<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Local state for failed subscription payments.
 *
 * Stripe is still the source of truth: `past_due` means it is retrying and the
 * team keeps its plan, `unpaid` means it gave up and the team is downgraded.
 * These columns let the application notify once per invoice, stop the deletion
 * clock from running while an invoice is still open, and remember which
 * galleries got their expiration date from a downgrade so a later payment can
 * restore them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('teams', function (Blueprint $table) {
            $table->timestamp('payment_failed_at')->nullable();
            $table->string('payment_failed_invoice_id')->nullable();
            $table->timestamp('payment_failed_notified_at')->nullable();
            $table->timestamp('plan_downgraded_at')->nullable();
            $table->date('subscription_expiring_notified_on')->nullable();
            $table->timestamp('deletion_warning_sent_at')->nullable();
            $table->timestamp('deletion_due_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('teams', function (Blueprint $table) {
            $table->dropColumn([
                'payment_failed_at',
                'payment_failed_invoice_id',
                'payment_failed_notified_at',
                'plan_downgraded_at',
                'subscription_expiring_notified_on',
                'deletion_warning_sent_at',
                'deletion_due_at',
            ]);
        });
    }
};
