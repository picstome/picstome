<?php

namespace App\Console\Commands;

use App\Models\Gallery;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Removes the expiration dates that the November 2026 retention backfill gave
 * to subscribed teams by mistake.
 *
 * `2026_11_12_100200_backfill_gallery_expiration_dates` gave a date to every
 * private gallery without one, including the galleries of subscribed teams and
 * platform administrators. Both keep galleries forever, so those dates made
 * the reminder and deletion commands treat their galleries as expiring.
 *
 * The backfill produced exactly two kinds of dates: one year from creation for
 * galleries younger than a year when it ran, and a shared grace date (one month
 * after the migration) for older ones. The command only clears those exact
 * dates, only for teams that keep galleries forever, and never touches dates
 * set by a billing downgrade or dates the owner chose by hand.
 */
class RepairBackfilledGalleryExpirationsCommand extends Command
{
    /**
     * Day the backfill ran in production, so every gallery created after it was
     * never touched.
     */
    private const BACKFILL_RAN_ON = '2026-11-13';

    /**
     * `now()->addMonth()` on the day the backfill ran. Every gallery older than
     * a year received this same date, which is why the reminders all showed it.
     */
    private const BACKFILL_GRACE_DATE = '2026-12-13';

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'galleries:repair-backfilled-expirations {--dry-run} {--force}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Clear the expiration dates the retention backfill gave to subscribed or administrator teams by mistake.';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $force = (bool) $this->option('force');

        if (! $dryRun && ! $force) {
            $this->warn('Use --dry-run to inspect the matches or --force to clear the dates.');

            return self::FAILURE;
        }

        $matches = $this->galleriesToRepair();

        if ($matches === []) {
            $this->info('No backfilled expiration dates found for teams with unlimited retention.');

            return self::SUCCESS;
        }

        $this->table(
            ['ID', 'Gallery', 'Team', 'Created', 'Expires'],
            array_map(fn (Gallery $gallery): array => [
                $gallery->id,
                $gallery->name,
                $gallery->team->name,
                $gallery->created_at->toDateString(),
                Carbon::parse($gallery->expiration_date)->toDateString(),
            ], $matches),
        );

        if ($dryRun) {
            $this->info(sprintf('Dry run: %d galleries would be cleared.', count($matches)));

            return self::SUCCESS;
        }

        foreach ($matches as $gallery) {
            $gallery->forceFill([
                'expiration_date' => null,
                'reminder_sent_at' => null,
            ])->saveQuietly();
        }

        $this->info(sprintf('Cleared the expiration date of %d galleries.', count($matches)));

        return self::SUCCESS;
    }

    /**
     * Galleries whose date came from the backfill and whose team keeps them
     * forever: an active subscription or an administrator owner.
     *
     * @return array<int, Gallery>
     */
    private function galleriesToRepair(): array
    {
        $matches = [];
        $unlimitedRetention = [];

        Gallery::query()
            ->with('team.owner')
            ->whereNotNull('expiration_date')
            ->where('expiration_set_by_billing', false)
            ->where('created_at', '<', Carbon::parse(self::BACKFILL_RAN_ON)->addDay())
            ->lazyById(200)
            ->each(function (Gallery $gallery) use (&$matches, &$unlimitedRetention): void {
                $team = $gallery->team;

                if ($team === null) {
                    return;
                }

                $unlimitedRetention[$team->id] ??= $team->hasUnlimitedRetention();

                if ($unlimitedRetention[$team->id] && $this->looksBackfilled($gallery)) {
                    $matches[] = $gallery;
                }
            });

        return $matches;
    }

    /**
     * Whether the date is exactly the one the backfill could have produced.
     */
    private function looksBackfilled(Gallery $gallery): bool
    {
        $createdAt = $gallery->created_at;
        $expiration = Carbon::parse($gallery->expiration_date);

        if ($expiration->isSameDay($createdAt->copy()->addYear())) {
            return true;
        }

        // Only galleries older than a year when the backfill ran got the shared
        // grace date; newer ones got their own creation-plus-one-year date.
        $oneYearBeforeBackfill = Carbon::parse(self::BACKFILL_RAN_ON)->subYear()->addDay();

        return $createdAt->lt($oneYearBeforeBackfill)
            && $expiration->isSameDay(Carbon::parse(self::BACKFILL_GRACE_DATE));
    }
}
