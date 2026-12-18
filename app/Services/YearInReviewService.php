<?php

namespace App\Services;

use App\Enums\BookingStatus;
use App\Enums\MediaType;
use App\Models\Photo;
use App\Models\Team;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Number;
use Illuminate\Support\Str;

/**
 * Builds the personalised "Year in Review" story for a user.
 *
 * Every number is scoped to the user's current team and to the calendar year
 * being reviewed, so switching teams never mixes studios in the same story.
 * Slides whose metric is empty are skipped: a brand new account gets a short
 * story instead of a wall of zeroes, while the cover and the finale are always
 * present.
 */
class YearInReviewService
{
    /**
     * Cookies written by the front-end when a promo is dismissed. They hold
     * the year so next year's campaign shows up again.
     */
    public const PROMO_BANNER_COOKIE = 'yir_banner_dismissed';

    public const PROMO_CARD_COOKIE = 'yir_card_dismissed';

    /**
     * Year that should be promoted right now, or null outside the campaign.
     *
     * The campaign runs from December 1 until January 7 (the first week of
     * January still reviews the previous year).
     */
    public function promoYear(?CarbonInterface $now = null): ?int
    {
        $now ??= now();

        if ((int) $now->month === 12) {
            return (int) $now->year;
        }

        if ((int) $now->month === 1 && (int) $now->day <= 7) {
            return (int) $now->year - 1;
        }

        return null;
    }

    /**
     * Promo year for a concrete user. Accounts created after the reviewed
     * year, unverified accounts and accounts without photos or galleries in
     * that year have nothing to celebrate yet, so the promo stays hidden.
     */
    public function promoYearFor(User $user, ?CarbonInterface $now = null): ?int
    {
        $year = $this->promoYear($now);

        if ($year === null) {
            return null;
        }

        if ($user->email_verified_at === null) {
            return null;
        }

        $firstYear = (int) ($user->created_at ? $user->created_at->year : $year);

        if ($firstYear > $year) {
            return null;
        }

        return $this->hasYearActivity($user, $year) ? $year : null;
    }

    /**
     * Ready photos uploaded by the user's team in a calendar year.
     */
    public function photoCountFor(User $user, int $year): int
    {
        return $this->yearActivityCounts($user, $year)['photos'];
    }

    /**
     * Galleries created by the user's team in a calendar year.
     */
    public function galleryCountFor(User $user, int $year): int
    {
        return $this->yearActivityCounts($user, $year)['galleries'];
    }

    /**
     * Whether the user's team uploaded photos and created galleries in the
     * year. Used to hide the promo and skip empty accounts in the newsletter.
     */
    public function hasYearActivity(User $user, int $year): bool
    {
        $counts = $this->yearActivityCounts($user, $year);

        return $counts['photos'] > 0 && $counts['galleries'] > 0;
    }

    /**
     * @return array{photos: int, galleries: int}
     */
    public function yearActivityCounts(User $user, int $year): array
    {
        $team = $this->teamForUser($user);

        if (! $team instanceof Team) {
            return ['photos' => 0, 'galleries' => 0];
        }

        $start = CarbonImmutable::create($year, 1, 1)->startOfDay();
        $end = CarbonImmutable::create($year, 12, 31)->endOfDay();

        return [
            'photos' => $this->teamPhotosQuery($team)
                ->whereBetween('photos.created_at', [$start, $end])
                ->count(),
            'galleries' => $team->galleries()
                ->whereBetween('created_at', [$start, $end])
                ->count(),
        ];
    }

    /**
     * Current team without triggering the `currentTeam` accessor, which calls
     * switchTeam() and throws when the account has no team yet. Falls back to
     * the personal team and then to any owned team.
     */
    private function teamForUser(User $user): ?Team
    {
        if ($user->current_team_id !== null) {
            $current = $user->ownedTeams()->whereKey($user->current_team_id)->first();

            if ($current instanceof Team) {
                return $current;
            }
        }

        $personal = $user->ownedTeams()->where('personal_team', true)->first();

        if ($personal instanceof Team) {
            return $personal;
        }

        $fallback = $user->ownedTeams()->first();

        return $fallback instanceof Team ? $fallback : null;
    }

    /**
     * Years that can be reviewed, newest first. A user cannot review a year
     * before the account existed.
     *
     * @return list<int>
     */
    public function availableYears(User $user): array
    {
        $currentYear = (int) now()->year;
        $firstYear = $user->created_at ? (int) $user->created_at->year : $currentYear;
        $firstYear = min($firstYear, $currentYear);

        return range($currentYear, $firstYear);
    }

    /**
     * Complete report: stats, slides for the DOM story and the payload the
     * canvas exporter uses to draw the PNG and the video.
     *
     * @return array{
     *     year: int,
     *     available_years: list<int>,
     *     studio: string,
     *     member_since: string,
     *     days_together: string,
     *     stats: array<string, int|float|string|null>,
     *     slides: list<array<string, mixed>>,
     *     config: array<string, mixed>
     * }
     */
    public function report(User $user, ?int $year = null): array
    {
        $locale = app()->getLocale();
        $availableYears = $this->availableYears($user);
        $year = $year !== null && in_array($year, $availableYears, true)
            ? $year
            : $availableYears[0];

        $team = $this->teamForUser($user);

        $start = CarbonImmutable::create($year, 1, 1)->startOfDay();
        $end = CarbonImmutable::create($year, 12, 31)->endOfDay();

        $joinedAt = $user->created_at ?? now();
        $memberSince = $this->formatMemberSince($joinedAt, $locale);
        $days = $this->daysTogether($joinedAt, $year, $end);
        $daysFormatted = $this->formatNumber($days, $locale);
        $daysTogether = trans_choice(':count day together|:count days together', $days, [
            'count' => $daysFormatted,
        ]);
        $daysCount = trans_choice(':count day|:count days', $days, [
            'count' => $daysFormatted,
        ]);

        $stats = [
            'photos' => 0,
            'videos' => 0,
            'favorites' => 0,
            'galleries' => 0,
            'shared_galleries' => 0,
            'customers' => 0,
            'photoshoots' => 0,
            'bookings' => 0,
        ];

        $monthlyCounts = array_fill(1, 12, 0);
        $featuredUrls = [];
        $favoriteUrls = [];
        $galleryNames = [];
        $studioName = $team instanceof Team ? $team->name : '';

        if ($team !== null) {
            $photoBase = $this->teamPhotosQuery($team);

            $photosQuery = (clone $photoBase)->whereBetween('photos.created_at', [$start, $end]);
            $stats['photos'] = (clone $photosQuery)->count();
            $stats['videos'] = $this->countMediaType(clone $photosQuery, MediaType::VIDEO_EXTENSIONS);
            $stats['favorites'] = (clone $photoBase)
                ->whereNull('photos.archived_at')
                ->whereBetween('photos.favorited_at', [$start, $end])
                ->count();

            $monthlyCounts = $this->monthlyPhotoCounts(clone $photosQuery);

            $galleriesQuery = $team->galleries()->whereBetween('created_at', [$start, $end]);
            $stats['galleries'] = (clone $galleriesQuery)->count();
            $stats['shared_galleries'] = (clone $galleriesQuery)->where('is_shared', true)->count();
            $galleryNames = (clone $galleriesQuery)
                ->orderByDesc('is_shared')
                ->orderByDesc('created_at')
                ->limit(3)
                ->pluck('name')
                ->map(fn ($name): string => (string) $name)
                ->all();

            $stats['customers'] = $team->customers()
                ->whereBetween('created_at', [$start, $end])
                ->count();

            $stats['photoshoots'] = $team->photoshoots()
                ->where(function (Builder $query) use ($start, $end): void {
                    $query->whereBetween('date', [$start, $end])
                        ->orWhere(function (Builder $query) use ($start, $end): void {
                            $query->whereNull('date')
                                ->whereBetween('created_at', [$start, $end]);
                        });
                })
                ->count();

            $stats['bookings'] = $team->bookings()
                ->whereBetween('created_at', [$start, $end])
                ->whereNotIn('status', [
                    BookingStatus::Cancelled->value,
                    BookingStatus::Expired->value,
                ])
                ->count();

            $featuredUrls = $this->featuredImageUrls($team, $start, $end);
            $favoriteUrls = $this->favoriteImageUrls($team, $start, $end);

            if ($stats['photos'] > 0 && $featuredUrls === []) {
                $featuredUrls = $this->latestImageUrls($team);
            }
        }

        $photos = (int) $stats['photos'];
        $favorites = (int) $stats['favorites'];
        $galleries = (int) $stats['galleries'];
        $shared = (int) $stats['shared_galleries'];
        $customers = (int) $stats['customers'];
        $photoshoots = (int) $stats['photoshoots'];
        $bookings = (int) $stats['bookings'];

        $hasActivity = $photos > 0
            || $favorites > 0
            || $galleries > 0
            || $customers > 0
            || $photoshoots > 0
            || $bookings > 0;

        $slides = [];

        $slides[] = [
            'type' => 'cover',
            'theme' => 'night',
            'duration' => 4200,
            'kicker' => __('Picstome · Year in Review'),
            'greeting' => __('Hi, :name', ['name' => $this->firstName($user)]),
            'title_line1' => __('Your :year', ['year' => $year]),
            'title_line2' => __('in photos'),
            'year' => (string) $year,
            'studio' => $studioName,
            'member_since' => __('Member since :date', ['date' => $memberSince]),
            'days_together' => $daysTogether,
            'photo' => $featuredUrls[0] ?? null,
            'photos' => array_slice($featuredUrls, 0, 3),
        ];

        if (! $hasActivity) {
            $slides[] = [
                'type' => 'beginning',
                'theme' => 'green',
                'duration' => 4600,
                'kicker' => __('Just getting started'),
                'eyebrow' => __('Your year'),
                'year' => (string) $year,
                'title_line1' => __('Your story'),
                'title_line2' => __('is just beginning'),
                'body' => __('There are no photos or projects in :year yet, but you have already been here for :days. Your next chapter starts with a gallery.', [
                    'year' => $year,
                    'days' => $daysCount,
                ]),
                'member_since' => __('Member since :date', ['date' => $memberSince]),
                'studio' => $studioName,
            ];
        }

        if ($photos > 0) {
            $months = $this->buildMonths($year, $monthlyCounts, $locale);
            $topMonth = $months['top'];
            $topMonthName = $topMonth['name'];

            $slides[] = [
                'type' => 'months',
                'theme' => 'green',
                'duration' => 5200,
                'eyebrow' => __('Month by month'),
                'title_line1' => __('Your most'),
                'title_line2' => __('photogenic month'),
                'month_name' => $topMonthName,
                'month_label' => Str::ucfirst($topMonthName),
                'top_month' => (int) $topMonth['number'],
                'count' => (int) $topMonth['count'],
                'formatted' => $topMonth['formatted'],
                'footnote' => trans_choice(':month takes the crown with :count photo.|:month takes the crown with :count photos.', (int) $topMonth['count'], [
                    'month' => Str::ucfirst($topMonthName),
                    'count' => $topMonth['formatted'],
                ]),
                'months' => $months['months'],
            ];

            $slides[] = [
                'type' => 'photos',
                'theme' => 'cream',
                'duration' => 4600,
                'eyebrow' => __('Photos uploaded'),
                'count' => $photos,
                'formatted' => $this->formatNumber($photos, $locale),
                'unit' => (int) $stats['videos'] > 0
                    ? __('photos and videos')
                    : trans_choice('photo|photos', $photos),
                'subtitle' => __('uploaded to your galleries in :year', ['year' => $year]),
                'photos' => array_slice($featuredUrls, 0, 3),
            ];
        }

        if ($favorites > 0) {
            $slides[] = [
                'type' => 'selected',
                'theme' => 'ink',
                'duration' => 4600,
                'eyebrow' => __('Favorites'),
                'count' => $favorites,
                'formatted' => $this->formatNumber($favorites, $locale),
                'unit' => trans_choice('favorite|favorites', $favorites),
                'body' => __('The photos that won a heart this year.'),
                'photos' => array_slice($favoriteUrls, 0, 2),
            ];
        }

        if ($galleries > 0) {
            $delivered = $shared > 0 ? $shared : $galleries;

            $gallerySubtitle = $shared > 0
                ? ($galleries > $shared
                    ? __(':count created in total this year', ['count' => $this->formatNumber($galleries, $locale)])
                    : __('Shared with your clients in :year', ['year' => $year]))
                : __('Ready to share with your clients');

            $slides[] = [
                'type' => 'galleries',
                'theme' => 'sage',
                'duration' => 5000,
                'eyebrow' => __('Galleries'),
                'count' => $delivered,
                'formatted' => $this->formatNumber($delivered, $locale),
                'unit' => $shared > 0
                    ? trans_choice('gallery delivered|galleries delivered', $delivered)
                    : trans_choice('gallery created|galleries created', $delivered),
                'subtitle' => $gallerySubtitle,
                'names' => $galleryNames,
            ];
        }

        $workStats = [];

        if ($customers > 0) {
            $workStats[] = [
                'key' => 'customers',
                'label' => __('New customers'),
                'count' => $customers,
                'formatted' => $this->formatNumber($customers, $locale),
            ];
        }

        if ($photoshoots > 0) {
            $workStats[] = [
                'key' => 'photoshoots',
                'label' => __('Photoshoots'),
                'count' => $photoshoots,
                'formatted' => $this->formatNumber($photoshoots, $locale),
            ];
        }

        if ($bookings > 0) {
            $workStats[] = [
                'key' => 'bookings',
                'label' => __('Bookings'),
                'count' => $bookings,
                'formatted' => $this->formatNumber($bookings, $locale),
            ];
        }

        if ($workStats !== []) {
            $slides[] = [
                'type' => 'work',
                'theme' => 'night',
                'duration' => 5200,
                'eyebrow' => __('A year of work'),
                'title_line1' => __('Behind the'),
                'title_line2' => __('camera'),
                'stats' => $workStats,
            ];
        }

        $summary = [];

        if ($hasActivity) {
            if ($photos > 0) {
                $summary[] = ['label' => __('Photos'), 'value' => $this->formatNumber($photos, $locale), 'count' => $photos];
            }
            if ($favorites > 0) {
                $summary[] = ['label' => __('Favorites'), 'value' => $this->formatNumber($favorites, $locale), 'count' => $favorites];
            }
            if ($galleries > 0) {
                $summary[] = ['label' => __('Galleries'), 'value' => $this->formatNumber($galleries, $locale), 'count' => $galleries];
            }
            if ($customers > 0) {
                $summary[] = ['label' => __('Customers'), 'value' => $this->formatNumber($customers, $locale), 'count' => $customers];
            }
        } else {
            $summary[] = ['label' => __('Member since'), 'value' => $memberSince, 'count' => null];
            $summary[] = ['label' => __('Days together'), 'value' => $daysFormatted, 'count' => $days];
        }

        $slides[] = [
            'type' => 'finale',
            'theme' => 'cream',
            'duration' => 5800,
            'eyebrow' => __('That was your :year', ['year' => $year]),
            'year' => (string) $year,
            'title_serif' => __('in Picstome'),
            'summary' => $summary,
            'name' => $user->name,
            'studio' => $studioName,
            'member_since' => __('Member since :date', ['date' => $memberSince]),
            'days_together' => $daysTogether,
            'thank_you' => __('Thank you for being with us!'),
            'tagline' => __('Made with Picstome'),
            'note' => $hasActivity ? null : __('A new year is a blank roll of film.'),
        ];

        $assets = array_values(array_unique(array_filter([
            '/app-logo.png',
            '/app-logo-dark.png',
            ...array_map(fn (array $slide): string => $slide['photo'] ?? '', $slides),
            ...$this->collectPhotoUrls($slides),
        ])));

        $config = [
            'locale' => $locale === 'es' ? 'es-ES' : 'en-US',
            'year' => $year,
            'userId' => $user->id,
            'fileName' => (Str::slug('picstome-'.$year.'-'.$user->name) ?: 'picstome-'.$year),
            'slides' => $slides,
            'assets' => $assets,
            'audio' => '/audio/year-in-review.mp3',
            'ui' => [
                'play' => __('Play'),
                'pause' => __('Pause'),
                'enableSound' => __('Unmute'),
                'mute' => __('Mute'),
                'downloadImage' => __('Download image'),
                'downloadVideo' => __('Download video'),
                'preparingVideo' => __('Preparing video…'),
                'recordingVideo' => __('Recording video… :seconds s', ['seconds' => ':seconds']),
                'recordingDone' => __('Video ready. Downloading…'),
                'videoUnsupported' => __('Your browser cannot record the video. Download the image instead.'),
                'imageReady' => __('Image downloaded.'),
                'exportCancelled' => __('Export cancelled.'),
                'slideLabel' => __('Slide :current of :total', ['current' => ':current', 'total' => ':total']),
                'previous' => __('Previous'),
                'next' => __('Next'),
                'cancel' => __('Cancel'),
            ],
        ];

        return [
            'year' => $year,
            'available_years' => $availableYears,
            'studio' => $studioName,
            'member_since' => __('Member since :date', ['date' => $memberSince]),
            'days_together' => $daysTogether,
            'stats' => $stats,
            'slides' => $slides,
            'config' => $config,
        ];
    }

    /**
     * All ready media in the team's galleries, including archived photos: the
     * upload counter is about work done, not about what clients can see.
     *
     * @return Builder<Photo>
     */
    private function teamPhotosQuery(Team $team): Builder
    {
        return Photo::query()
            ->whereHas('gallery', fn (Builder $query): Builder => $query->where('team_id', $team->id))
            ->whereIn('photos.status', Photo::READY_STATUSES);
    }

    /**
     * @param  list<string>  $extensions
     */
    private function countMediaType(Builder $query, array $extensions): int
    {
        return $query
            ->where(function (Builder $query) use ($extensions): void {
                foreach ($extensions as $extension) {
                    $query->orWhere('photos.path', 'like', '%.'.$extension);
                }
            })
            ->count();
    }

    /**
     * @return array<int, int> Month number (1-12) => photo count
     */
    private function monthlyPhotoCounts(Builder $query): array
    {
        $driver = DB::connection()->getDriverName();

        $expression = match ($driver) {
            'sqlite' => "strftime('%m', photos.created_at)",
            'pgsql' => "to_char(photos.created_at, 'MM')",
            default => "DATE_FORMAT(photos.created_at, '%m')",
        };

        $rows = $query
            ->selectRaw("{$expression} as month")
            ->selectRaw('count(*) as total')
            ->groupBy('month')
            ->get();

        $counts = array_fill(1, 12, 0);

        foreach ($rows as $row) {
            $month = (int) $row->getAttribute('month');

            if ($month >= 1 && $month <= 12) {
                $counts[$month] = (int) $row->getAttribute('total');
            }
        }

        return $counts;
    }

    /**
     * @param  array<int, int>  $counts
     * @return array{
     *     months: list<array<string, mixed>>,
     *     top: array<string, mixed>
     * }
     */
    private function buildMonths(int $year, array $counts, string $locale): array
    {
        $max = max($counts);
        $topMonth = 1;
        $topCount = 0;
        $months = [];

        for ($month = 1; $month <= 12; $month++) {
            $count = $counts[$month] ?? 0;

            if ($count > $topCount) {
                $topCount = $count;
                $topMonth = $month;
            }

            $date = CarbonImmutable::create($year, $month, 1)->locale($locale);

            $months[] = [
                'number' => $month,
                'short' => Str::ucfirst(rtrim($date->translatedFormat('M'), '.')),
                'name' => $date->translatedFormat('F'),
                'count' => $count,
                'formatted' => $this->formatNumber($count, $locale),
                'percent' => $max > 0 && $count > 0
                    ? max(4, (int) round(($count / $max) * 100))
                    : 0,
            ];
        }

        return [
            'months' => $months,
            'top' => $months[$topMonth - 1],
        ];
    }

    /**
     * Featured photos for the cover and upload slides. If the year has
     * favorites, only those are shown; otherwise it falls back to the
     * highest-rated uploads of the year.
     *
     * @return list<string>
     */
    private function featuredImageUrls(Team $team, CarbonInterface $start, CarbonInterface $end): array
    {
        $photos = $this->readyVisibleImagesQuery($team)
            ->whereBetween('photos.created_at', [$start, $end]);

        $favorites = $this->imageUrls(
            (clone $photos)
                ->whereBetween('photos.favorited_at', [$start, $end])
                ->orderByDesc('photos.favorited_at'),
            3,
        );

        if ($favorites !== []) {
            return $favorites;
        }

        return $this->imageUrls(
            $photos
                ->orderByDesc('photos.rating')
                ->orderByDesc('photos.created_at'),
            3,
        );
    }

    /**
     * @return list<string>
     */
    private function favoriteImageUrls(Team $team, CarbonInterface $start, CarbonInterface $end): array
    {
        return $this->imageUrls(
            $this->readyVisibleImagesQuery($team)
                ->whereBetween('photos.favorited_at', [$start, $end])
                ->orderByDesc('photos.favorited_at'),
            2,
        );
    }

    /**
     * @return list<string>
     */
    private function latestImageUrls(Team $team): array
    {
        return $this->imageUrls(
            $this->readyVisibleImagesQuery($team)
                ->orderByDesc('photos.favorited_at')
                ->orderByDesc('photos.created_at'),
            1,
        );
    }

    /**
     * @return Builder<Photo>
     */
    private function readyVisibleImagesQuery(Team $team): Builder
    {
        $extensions = MediaType::IMAGE_EXTENSIONS;

        return $this->teamPhotosQuery($team)
            ->whereNull('photos.archived_at')
            ->where(function (Builder $query) use ($extensions): void {
                foreach ($extensions as $extension) {
                    $query->orWhere('photos.path', 'like', '%.'.$extension);
                }
            });
    }

    /**
     * @param  Builder<Photo>  $query
     * @return list<string>
     */
    private function imageUrls(Builder $query, int $limit): array
    {
        return $query
            ->limit($limit)
            ->get()
            ->map(fn (Photo $photo): string => route('year-in-review.photo', [
                'photo' => $photo->id,
                'v' => $photo->updated_at?->getTimestamp(),
            ]))
            ->values()
            ->all();
    }

    /**
     * @param  list<array<string, mixed>>  $slides
     * @return list<string>
     */
    private function collectPhotoUrls(array $slides): array
    {
        $urls = [];

        foreach ($slides as $slide) {
            foreach (($slide['photos'] ?? []) as $url) {
                if (is_string($url) && $url !== '') {
                    $urls[] = $url;
                }
            }
        }

        return $urls;
    }

    private function formatMemberSince(CarbonInterface $date, string $locale): string
    {
        $format = $locale === 'es' ? 'F \d\e Y' : 'F Y';

        return (string) $date->copy()->locale($locale)->translatedFormat($format);
    }

    private function daysTogether(CarbonInterface $joinedAt, int $year, CarbonInterface $endOfYear): int
    {
        $asOf = $year === (int) now()->year ? now() : $endOfYear;

        return max(1, (int) $joinedAt->copy()->startOfDay()->diffInDays($asOf->copy()->startOfDay()) + 1);
    }

    private function formatNumber(int|float $value, string $locale): string
    {
        return Number::format($value, locale: $locale);
    }

    private function firstName(User $user): string
    {
        $name = trim((string) $user->name);
        $first = Str::before($name, ' ');

        return $first !== '' ? $first : $name;
    }
}
