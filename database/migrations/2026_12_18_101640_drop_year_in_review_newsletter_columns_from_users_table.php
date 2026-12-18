<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Drops the one-time Year in Review newsletter tracking columns. The
     * newsletter was sent manually for 2026 and will not be sent again.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn([
                'year_in_review_newsletter_year',
                'year_in_review_newsletter_sent_at',
            ]);
        });
    }

    /**
     * Restores the empty tracking columns so the previous migration can be
     * rolled back safely. Sent markers are not recoverable.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedSmallInteger('year_in_review_newsletter_year')->nullable()->after('language');
            $table->timestamp('year_in_review_newsletter_sent_at')->nullable()->after('year_in_review_newsletter_year');
        });
    }
};
