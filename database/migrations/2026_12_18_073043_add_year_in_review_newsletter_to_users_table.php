<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tracks the one-time Year in Review announcement email per account.
 *
 * The year marker keeps a second `year-in-review:newsletter --force` run from
 * queueing the same campaign twice; the timestamp records when it was queued.
 * Both columns are additive and safe to roll back before the campaign is sent.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedSmallInteger('year_in_review_newsletter_year')->nullable()->after('language');
            $table->timestamp('year_in_review_newsletter_sent_at')->nullable()->after('year_in_review_newsletter_year');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn([
                'year_in_review_newsletter_year',
                'year_in_review_newsletter_sent_at',
            ]);
        });
    }
};
