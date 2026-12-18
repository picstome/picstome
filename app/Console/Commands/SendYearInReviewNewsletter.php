<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RequiresDryRunOrForce;
use App\Models\User;
use App\Notifications\YearInReviewNewsletter;
use App\Services\YearInReviewService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Throwable;

/**
 * Queues the Year in Review announcement email once per verified account with
 * photos and galleries in the campaign year.
 *
 * Sending is explicit: without --dry-run or --force it stops. The per-user
 * marker is claimed atomically before queueing, so running the command again
 * skips every user who already received (or has queued) this year's email.
 */
class SendYearInReviewNewsletter extends Command
{
    use RequiresDryRunOrForce;

    /**
     * @var string
     */
    protected $signature = 'year-in-review:newsletter
                            {--year= : Year to announce (defaults to the active campaign year)}
                            {--dry-run : Show how many users would receive the email without queueing anything}
                            {--force : Queue the newsletter for every eligible user}
                            {--limit= : Process only the first N users}
                            {--user= : Process only this user id or email (still requires eligibility)}';

    /**
     * @var string
     */
    protected $description = 'Queue the one-time Year in Review announcement email (dry-run by default)';

    public function handle(): int
    {
        if (($failure = $this->guardDestructiveOperation('Use --dry-run to preview the recipients or --force to queue the newsletter.')) !== null) {
            return $failure;
        }

        $service = app(YearInReviewService::class);
        $year = $this->option('year') !== null
            ? (int) $this->option('year')
            : ($service->promoYear() ?? (int) now()->year);

        if ($year < 2000 || $year > (int) now()->year) {
            $this->error("Invalid year [{$year}]. Use a year up to ".(int) now()->year.'.');

            return self::FAILURE;
        }

        if ($this->option('user') !== null) {
            return $this->handleSingleUser(trim((string) $this->option('user')), $year, $service);
        }

        $query = $this->eligibleUsersQuery($year);
        $limit = $this->option('limit') !== null ? max(1, (int) $this->option('limit')) : null;

        $alreadyReceived = User::query()
            ->whereNotNull('email_verified_at')
            ->where('year_in_review_newsletter_year', $year)
            ->count();

        if ($this->option('dry-run')) {
            $eligible = 0;
            $skipped = 0;
            $rows = [];

            (clone $query)->chunkById(100, function (Collection $users) use (&$eligible, &$skipped, &$rows, $service, $year): bool {
                foreach ($users as $user) {
                    $counts = $service->yearActivityCounts($user, $year);

                    if ($counts['photos'] === 0 || $counts['galleries'] === 0) {
                        $skipped++;

                        continue;
                    }

                    $eligible++;

                    if (count($rows) < 10) {
                        $rows[] = [
                            $user->id,
                            $user->email,
                            $counts['photos'],
                            $counts['galleries'],
                            $user->language ?: config('app.locale'),
                        ];
                    }
                }

                return true;
            });

            if ($eligible === 0) {
                $this->info("No eligible users for the {$year} Year in Review newsletter.");

                if ($skipped > 0) {
                    $this->line("{$skipped} candidate(s) skipped for having 0 photos or 0 galleries in {$year}.");
                }

                return self::SUCCESS;
            }

            $this->warn('DRY RUN — no emails will be queued.');
            $this->info("Year in Review {$year}: {$eligible} eligible user(s); {$alreadyReceived} already received this year.");

            if ($skipped > 0) {
                $this->line("{$skipped} candidate(s) skipped for having 0 photos or 0 galleries in {$year}.");
            }

            $this->table(['ID', 'Email', 'Photos', 'Galleries', 'Language'], $rows);

            if ($eligible > count($rows)) {
                $this->line('… and '.($eligible - count($rows)).' more.');
            }

            return self::SUCCESS;
        }

        $queued = 0;
        $failed = 0;
        $skipped = 0;

        $query->chunkById(100, function (Collection $users) use (&$queued, &$failed, &$skipped, $year, $limit, $service): bool {
            foreach ($users as $user) {
                if ($limit !== null && ($queued + $failed) >= $limit) {
                    return false;
                }

                if (! $service->hasYearActivity($user, $year)) {
                    $skipped++;

                    continue;
                }

                $previousYear = $user->year_in_review_newsletter_year;
                $previousSentAt = $user->year_in_review_newsletter_sent_at;

                $claimed = User::query()
                    ->whereKey($user->getKey())
                    ->where(function (Builder $query) use ($year): void {
                        $query->whereNull('year_in_review_newsletter_year')
                            ->orWhere('year_in_review_newsletter_year', '!=', $year);
                    })
                    ->update([
                        'year_in_review_newsletter_year' => $year,
                        'year_in_review_newsletter_sent_at' => now(),
                    ]);

                if ($claimed === 0) {
                    continue;
                }

                try {
                    $user->notify(
                        (new YearInReviewNewsletter($year))
                            ->locale($user->language ?? config('app.locale'))
                    );
                    $queued++;
                } catch (Throwable $exception) {
                    User::query()->whereKey($user->getKey())->update([
                        'year_in_review_newsletter_year' => $previousYear,
                        'year_in_review_newsletter_sent_at' => $previousSentAt,
                    ]);
                    $failed++;
                    $this->error("Failed to queue for {$user->email}: {$exception->getMessage()}");
                }
            }

            return true;
        });

        if ($queued === 0 && $failed === 0) {
            $this->info("No eligible users for the {$year} Year in Review newsletter.");

            if ($skipped > 0) {
                $this->line("{$skipped} candidate(s) skipped for having 0 photos or 0 galleries in {$year}.");
            }

            return self::SUCCESS;
        }

        $this->info(
            "Queued the {$year} Year in Review newsletter for {$queued} user(s)"
            .($failed > 0 ? "; {$failed} failed." : '.')
            .($skipped > 0 ? " Skipped {$skipped} without photos or galleries in {$year}." : '')
        );

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Sends (or previews) the newsletter for one explicit account.
     *
     * Targeting one user narrows the run to that account but keeps the same
     * eligibility rules as the mass send: verified, created by the reviewed
     * year, with photos and galleries in that year.
     */
    private function handleSingleUser(string $needle, int $year, YearInReviewService $service): int
    {
        $query = User::query();

        if (ctype_digit($needle)) {
            $query->whereKey((int) $needle);
        } else {
            $query->whereRaw('LOWER(email) = ?', [strtolower($needle)]);
        }

        $user = $query->first();

        if ($user === null) {
            $this->error("User [{$needle}] not found.");

            return self::FAILURE;
        }

        $counts = $service->yearActivityCounts($user, $year);
        $alreadyReceived = (int) $user->year_in_review_newsletter_year === $year;
        $locale = $user->language ?: config('app.locale');
        $verified = $user->email_verified_at !== null;
        $reasons = $this->ineligibilityReasons($user, $year, $counts, $alreadyReceived);

        if ($this->option('dry-run')) {
            $this->warn('DRY RUN — no emails will be queued.');
            $this->info("Year in Review {$year}: targeted user.");
            $this->table(['ID', 'Email', 'Photos', 'Galleries', 'Language', 'Verified', 'Already received'], [[
                $user->id,
                $user->email,
                $counts['photos'],
                $counts['galleries'],
                $locale,
                $verified ? 'yes' : 'no',
                $alreadyReceived ? 'yes' : 'no',
            ]]);
            $this->line('Subject: '.app('translator')->get('Your :year in photos is ready', ['year' => $year], $locale));

            if ($reasons !== []) {
                $this->line('Not eligible: '.implode('; ', $reasons).'.');
            } else {
                $this->line('Eligible: yes.');
            }

            return self::SUCCESS;
        }

        if ($reasons !== []) {
            $this->error("Cannot send to {$user->email}: ".implode('; ', $reasons).'.');

            return self::FAILURE;
        }

        $previousYear = $user->year_in_review_newsletter_year;
        $previousSentAt = $user->year_in_review_newsletter_sent_at;

        $claimed = User::query()
            ->whereKey($user->getKey())
            ->where(function (Builder $query) use ($year): void {
                $query->whereNull('year_in_review_newsletter_year')
                    ->orWhere('year_in_review_newsletter_year', '!=', $year);
            })
            ->update([
                'year_in_review_newsletter_year' => $year,
                'year_in_review_newsletter_sent_at' => now(),
            ]);

        if ($claimed === 0) {
            $this->error("Cannot send to {$user->email}: already received the {$year} Year in Review newsletter.");

            return self::FAILURE;
        }

        try {
            $user->notify(
                (new YearInReviewNewsletter($year))->locale($locale)
            );
        } catch (Throwable $exception) {
            User::query()->whereKey($user->getKey())->update([
                'year_in_review_newsletter_year' => $previousYear,
                'year_in_review_newsletter_sent_at' => $previousSentAt,
            ]);
            $this->error("Failed to queue for {$user->email}: {$exception->getMessage()}");

            return self::FAILURE;
        }

        $this->info("Queued the {$year} Year in Review newsletter for 1 user(s): {$user->email}.");

        return self::SUCCESS;
    }

    /**
     * @param  array{photos: int, galleries: int}  $counts
     * @return list<string>
     */
    private function ineligibilityReasons(User $user, int $year, array $counts, bool $alreadyReceived): array
    {
        $reasons = [];

        if ($user->email_verified_at === null) {
            $reasons[] = 'email not verified';
        }

        $yearEnd = CarbonImmutable::create($year, 12, 31)->endOfDay();

        if ($user->created_at !== null && $user->created_at->gt($yearEnd)) {
            $reasons[] = "account created after {$year}";
        }

        if ($counts['photos'] === 0) {
            $reasons[] = "no photos in {$year}";
        }

        if ($counts['galleries'] === 0) {
            $reasons[] = "no galleries in {$year}";
        }

        if ($alreadyReceived) {
            $reasons[] = "already received the {$year} Year in Review newsletter";
        }

        return $reasons;
    }

    /**
     * Verified accounts created on or before the reviewed year that have not
     * received this campaign year's email yet. Activity (photos + galleries in
     * the year) is checked per user before previewing or queueing.
     *
     * @return Builder<User>
     */
    private function eligibleUsersQuery(int $year): Builder
    {
        return User::query()
            ->whereNotNull('email_verified_at')
            ->where('created_at', '<=', CarbonImmutable::create($year, 12, 31)->endOfDay())
            ->where(function (Builder $query) use ($year): void {
                $query->whereNull('year_in_review_newsletter_year')
                    ->orWhere('year_in_review_newsletter_year', '!=', $year);
            })
            ->orderBy('id');
    }
}
