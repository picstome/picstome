<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Give a date to galleries that were created before gallery retention existed.
 *
 * Free and lifetime galleries expire one year after creation. Private galleries
 * without a date would otherwise live forever, so they get one year from
 * creation, or a month of grace when that is already in the past.
 *
 * Subscribed teams and platform administrators are skipped: their galleries
 * never expire, so the backfill must not give them a date (doing so sent
 * expiration warnings to paying customers and scheduled their galleries for
 * deletion).
 *
 * Public galleries are skipped on purpose: they are the portfolio and do not
 * expire. Galleries with a date are never touched: an owner may already have
 * chosen a shorter one.
 *
 * The update runs in PHP instead of a date function so the same migration works
 * on MySQL and on the SQLite database used by the test suite.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $oneYearAgo = now()->subYear();
        $graceDate = now()->addMonth()->toDateString();

        // Mirrors Team::hasUnlimitedRetention() against the raw tables: an
        // active or trialing subscription and no lifetime purchase.
        $exemptTeamIds = DB::table('teams')
            ->whereNull('lifetime_at')
            ->whereExists(function ($query): void {
                $query->select(DB::raw(1))
                    ->from('subscriptions')
                    ->whereColumn('subscriptions.team_id', 'teams.id')
                    ->whereIn('stripe_status', ['active', 'trialing'])
                    ->where(function ($query): void {
                        $query->whereNull('ends_at')->orWhere('ends_at', '>', now());
                    });
            })
            ->pluck('id');

        // Platform administrators keep their galleries forever even on
        // lifetime, so their teams are exempt as well.
        $adminEmails = config('picstome.admin_emails', []);

        if ($adminEmails !== []) {
            $exemptTeamIds = $exemptTeamIds->merge(
                DB::table('teams')
                    ->whereIn('user_id', DB::table('users')->select('id')->whereIn('email', $adminEmails))
                    ->pluck('id')
            )->unique();
        }

        DB::table('galleries')
            ->whereNull('expiration_date')
            ->where('is_public', false)
            ->when($exemptTeamIds->isNotEmpty(), fn ($query) => $query->whereNotIn('team_id', $exemptTeamIds))
            ->orderBy('id')
            ->chunkById(200, function ($galleries) use ($oneYearAgo, $graceDate): void {
                foreach ($galleries as $gallery) {
                    $createdAt = Carbon::parse($gallery->created_at);

                    $expiration = $createdAt->gt($oneYearAgo)
                        ? $createdAt->copy()->addYear()->toDateString()
                        : $graceDate;

                    DB::table('galleries')
                        ->where('id', $gallery->id)
                        ->update(['expiration_date' => $expiration]);
                }
            }, 'id');
    }

    /**
     * Reverse the migrations.
     *
     * The previous dates cannot be derived safely, so rollback keeps the
     * applied policy instead of leaving galleries that never expire.
     */
    public function down(): void
    {
        //
    }
};
