<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One-time Meta Pixel conversion markers.
 *
 * users.meta_registration_* ensures CompleteRegistration fires once per
 * account after email verification; teams.meta_purchase_tracked_at keeps
 * Purchase limited to the first successful checkout and out of renewals.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('meta_registration_pending_at')->nullable()->after('email_verified_at');
            $table->timestamp('meta_registration_completed_at')->nullable()->after('meta_registration_pending_at');
        });

        Schema::table('teams', function (Blueprint $table) {
            $table->timestamp('meta_purchase_tracked_at')->nullable()->after('lifetime_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn([
                'meta_registration_pending_at',
                'meta_registration_completed_at',
            ]);
        });

        Schema::table('teams', function (Blueprint $table) {
            $table->dropColumn('meta_purchase_tracked_at');
        });
    }
};
