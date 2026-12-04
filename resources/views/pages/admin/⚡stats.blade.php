<?php

use App\Services\AdminUsageStatsService;
use App\Traits\FormatsFileSize;
use Carbon\Carbon;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use TallStackUi\Traits\Interactions;

new class extends Component
{
    use FormatsFileSize;
    use Interactions;

    #[Url]
    public string $preset = 'current_month';

    public array $customRange = [];

    public function mount(): void
    {
        $this->customRange = [
            now()->startOfMonth()->toDateString(),
            now()->toDateString(),
        ];
    }

    public function updatedPreset(): void
    {
        unset($this->rangeStats, $this->attribution);
    }

    public function updatedCustomRange(): void
    {
        unset($this->rangeStats, $this->attribution);
    }

    #[Computed]
    public function snapshot(): array
    {
        return app(AdminUsageStatsService::class)->snapshot();
    }

    #[Computed]
    public function rangeStats(): array
    {
        [$from, $to] = $this->period();

        return app(AdminUsageStatsService::class)->range($from, $to);
    }

    /**
     * @return list<array{source: string, medium: string|null, signups: int, paid: int, conversion: float}>
     */
    #[Computed]
    public function attribution(): array
    {
        [$from, $to] = $this->period();

        return app(AdminUsageStatsService::class)->attribution($from, $to);
    }

    #[Computed]
    public function periodLabel(): string
    {
        [$from, $to] = $this->period();

        return $from
            ? $from->isoFormat('ll').' – '.$to->isoFormat('ll')
            : __('All time');
    }

    #[Computed]
    public function updatedLabel(): string
    {
        return Carbon::parse($this->snapshot['computed_at'])->diffForHumans();
    }

    /**
     * Every metric on the page, grouped for the "All metrics" table.
     *
     * Values are pre-formatted so the view only has to print them; a null
     * period means the metric cannot be scoped to a date range.
     *
     * @return list<array{
     *     title: string,
     *     icon: string,
     *     rows: list<array{
     *         key: string,
     *         label: string,
     *         hint: string|null,
     *         period: string|null,
     *         total: string,
     *         chart: string|null
     *     }>
     * }>
     */
    #[Computed]
    public function metricGroups(): array
    {
        $snapshot = $this->snapshot;
        $range = $this->rangeStats;

        return [
            [
                'title' => __('Users'),
                'icon' => 'users',
                'rows' => [
                    [
                        'key' => 'users',
                        'label' => __('Users'),
                        'hint' => null,
                        'period' => number_format($range['users']),
                        'total' => number_format($snapshot['users']),
                        'chart' => 'users',
                    ],
                    [
                        'key' => 'paid-subscriptions',
                        'label' => __('Paid subscriptions'),
                        'hint' => __('Started in the period · active now'),
                        'period' => number_format($range['paid_users']),
                        'total' => number_format($snapshot['paid_users']),
                        'chart' => 'paid_users',
                    ],
                    [
                        'key' => 'lifetime-users',
                        'label' => __('Lifetime users'),
                        'hint' => __('Purchased or granted'),
                        'period' => number_format($range['lifetime_users']),
                        'total' => number_format($snapshot['lifetime_users']),
                        'chart' => 'lifetime_users',
                    ],
                    [
                        'key' => 'stripe-accounts',
                        'label' => __('Stripe accounts'),
                        'hint' => __(':count of :total accounts', [
                            'count' => number_format($snapshot['stripe_accounts']),
                            'total' => number_format($snapshot['accounts']),
                        ]),
                        'period' => null,
                        'total' => number_format($snapshot['stripe_accounts']),
                        'chart' => null,
                    ],
                ],
            ],
            [
                'title' => __('Content'),
                'icon' => 'photo',
                'rows' => [
                    [
                        'key' => 'photos',
                        'label' => __('Photos'),
                        'hint' => null,
                        'period' => number_format($range['photos']),
                        'total' => number_format($snapshot['photos']),
                        'chart' => 'photos',
                    ],
                    [
                        'key' => 'storage',
                        'label' => __('S3 storage used'),
                        'hint' => __('Includes retained versions'),
                        'period' => null,
                        'total' => $this->formatFileSize($snapshot['storage_bytes']),
                        'chart' => null,
                    ],
                    [
                        'key' => 'galleries',
                        'label' => __('Galleries'),
                        'hint' => null,
                        'period' => number_format($range['galleries']),
                        'total' => number_format($snapshot['galleries']),
                        'chart' => 'galleries',
                    ],
                    [
                        'key' => 'contracts',
                        'label' => __('Contracts'),
                        'hint' => null,
                        'period' => number_format($range['contracts']),
                        'total' => number_format($snapshot['contracts']),
                        'chart' => 'contracts',
                    ],
                ],
            ],
            [
                'title' => __('Billing'),
                'icon' => 'receipt-percent',
                'rows' => [
                    [
                        'key' => 'invoices',
                        'label' => __('Invoices'),
                        'hint' => $snapshot['invoice_teams'] > 0
                            ? __('Used by :count teams', ['count' => number_format($snapshot['invoice_teams'])])
                            : null,
                        'period' => number_format($range['invoices']),
                        'total' => number_format($snapshot['invoices']),
                        'chart' => 'invoices',
                    ],
                    [
                        'key' => 'stripe-payments',
                        'label' => __('Stripe payments'),
                        'hint' => __('Completed through Stripe'),
                        'period' => number_format($range['stripe_payments']),
                        'total' => number_format($snapshot['stripe_payments']),
                        'chart' => 'stripe_payments',
                    ],
                ],
            ],
            [
                'title' => __('Bookings'),
                'icon' => 'calendar-days',
                'rows' => [
                    [
                        'key' => 'confirmed-bookings',
                        'label' => __('Confirmed bookings'),
                        'hint' => __('Accepted or completed'),
                        'period' => number_format($range['confirmed_bookings']),
                        'total' => number_format($snapshot['confirmed_bookings']),
                        'chart' => 'confirmed_bookings',
                    ],
                    [
                        'key' => 'teams-with-bookings',
                        'label' => __('Teams with bookings'),
                        'hint' => __('Received at least one booking'),
                        'period' => number_format($range['booking_teams']),
                        'total' => number_format($snapshot['booking_teams']),
                        'chart' => 'booking_teams',
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    #[Computed]
    public function chartTitles(): array
    {
        return [
            'photos' => __('Photos'),
            'galleries' => __('Galleries'),
            'contracts' => __('Contracts'),
            'users' => __('Users'),
            'paid_users' => __('Paid users'),
            'lifetime_users' => __('Lifetime users'),
            'invoices' => __('Invoices'),
            'stripe_payments' => __('Stripe payments'),
            'confirmed_bookings' => __('Confirmed bookings'),
            'booking_teams' => __('Teams booking'),
        ];
    }

    /**
     * Modal content is ignored by Livewire after its first render, so
     * every series is prepared server-side up front and swapped with Alpine.
     *
     * @return array<string, list<array{month: string, label: string, value: int}>>
     */
    #[Computed]
    public function chartSeries(): array
    {
        return app(AdminUsageStatsService::class)->monthlySeriesForAll(
            now()->subMonths(11)->startOfMonth(),
            now()->endOfDay(),
        );
    }

    public function refreshStats(): void
    {
        [$from, $to] = $this->period();

        $service = app(AdminUsageStatsService::class);
        $service->forgetSnapshot();
        $service->forgetRange($from, $to);
        $service->forgetAttribution($from, $to);

        unset($this->snapshot, $this->rangeStats, $this->attribution, $this->updatedLabel);

        $this->toast()->success(__('Usage stats refreshed.'))->send();
    }

    /**
     * @return array{0: ?Carbon, 1: Carbon}
     */
    private function period(): array
    {
        $now = now();

        return match ($this->preset) {
            'last_30_days' => [$now->copy()->subDays(29)->startOfDay(), $now->copy()->endOfDay()],
            'last_90_days' => [$now->copy()->subDays(89)->startOfDay(), $now->copy()->endOfDay()],
            'last_year' => [$now->copy()->subYear()->startOfDay(), $now->copy()->endOfDay()],
            'always' => [null, $now->copy()->endOfDay()],
            'custom' => $this->customPeriod(),
            default => [$now->copy()->startOfMonth(), $now->copy()->endOfDay()],
        };
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    private function customPeriod(): array
    {
        $start = Carbon::parse($this->customRange[0] ?? now()->startOfMonth())->startOfDay();
        $end = Carbon::parse($this->customRange[1] ?? now())->endOfDay();

        if ($end->lt($start)) {
            [$start, $end] = [$end->copy()->startOfDay(), $start->copy()->endOfDay()];
        }

        return [$start, $end];
    }
}; ?>

<div x-data="{ chart: null, titles: @js($this->chartTitles) }">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <x-ts-heading size="xl" class="text-brand-green dark:text-brand-cream font-semibold">
                {{ __('Usage stats') }}
            </x-ts-heading>
            <x-ts-text class="text-brand-ink/70 dark:text-brand-sage/80 mt-1">
                {{ __('Content, users and revenue across Picstome.') }}
            </x-ts-text>

            <div class="text-brand-ink/70 dark:text-brand-sage/80 mt-1 flex items-center gap-2 text-sm font-medium">
                <x-icon name="clock" class="size-4" />
                <span>{{ __('Updated :time', ['time' => $this->updatedLabel]) }}</span>
            </div>
        </div>

        <div class="flex flex-wrap items-end gap-3">
            <x-ts-select wire:model.live="preset" :label="__('Period')" class="w-full sm:w-52">
                <x-ts-select-option value="current_month">{{ __('Current month') }}</x-ts-select-option>
                <x-ts-select-option value="last_30_days">{{ __('Last 30 days') }}</x-ts-select-option>
                <x-ts-select-option value="last_90_days">{{ __('Last 90 days') }}</x-ts-select-option>
                <x-ts-select-option value="last_year">{{ __('Last year') }}</x-ts-select-option>
                <x-ts-select-option value="always">{{ __('Always') }}</x-ts-select-option>
                <x-ts-select-option value="custom">{{ __('Custom range') }}</x-ts-select-option>
            </x-ts-select>

            @if ($preset === 'custom')
                <x-date range wire:model.live="customRange" :label="__('Date range')" class="w-full sm:w-64" />
            @endif

            <x-ts-button
                wire:click="refreshStats"
                icon="arrow-path"
                variant="primary"
                wire:loading.attr="disabled"
                class="btn-ink"
            >
                {{ __('Refresh') }}
            </x-ts-button>
        </div>
    </div>

    <section class="mt-8" aria-labelledby="summary-heading">
        <div class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <div class="flex items-center gap-2">
                    <x-icon name="arrow-trending-up" class="text-brand-coral size-5" />

                    <x-ts-heading
                        id="summary-heading"
                        size="lg"
                        class="text-brand-green dark:text-brand-cream font-semibold"
                    >
                        {{ __('Summary') }}
                    </x-ts-heading>
                </div>

                <x-ts-text class="text-brand-ink/70 dark:text-brand-sage/80 mt-1">
                    {{ $this->periodLabel }}
                </x-ts-text>
            </div>
        </div>

        <div class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <x-stat-card
                :label="__('New users')"
                :value="number_format($this->rangeStats['users'])"
                :hint="__('Total: :count', ['count' => number_format($this->snapshot['users'])])"
                clickable
                x-on:click="chart = 'users'; $tsui.open.modal('usage-chart')"
            />

            <x-stat-card
                :label="__('New subscriptions')"
                :value="number_format($this->rangeStats['paid_users'])"
                :hint="__('Active now: :count', ['count' => number_format($this->snapshot['paid_users'])])"
                clickable
                x-on:click="chart = 'paid_users'; $tsui.open.modal('usage-chart')"
            />

            <x-stat-card
                :label="__('Confirmed bookings')"
                :value="number_format($this->rangeStats['confirmed_bookings'])"
                :hint="__('Total: :count', ['count' => number_format($this->snapshot['confirmed_bookings'])])"
                clickable
                x-on:click="chart = 'confirmed_bookings'; $tsui.open.modal('usage-chart')"
            />

            <x-stat-card
                :label="__('Photos uploaded')"
                :value="number_format($this->rangeStats['photos'])"
                :hint="__('Total: :count', ['count' => number_format($this->snapshot['photos'])])"
                data-test="photos-card"
                clickable
                x-on:click="chart = 'photos'; $tsui.open.modal('usage-chart')"
            />
        </div>
    </section>

    <section class="mt-6" aria-labelledby="metrics-heading">
        <div class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <div class="flex items-center gap-2">
                    <x-icon name="queue-list" class="text-brand-coral size-5" />

                    <x-ts-heading
                        id="metrics-heading"
                        size="lg"
                        class="text-brand-green dark:text-brand-cream font-semibold"
                    >
                        {{ __('All metrics') }}
                    </x-ts-heading>
                </div>

                <x-ts-text class="text-brand-ink/70 dark:text-brand-sage/80 mt-1">
                    {{ __('Click a metric to see its 12-month chart') }}
                </x-ts-text>
            </div>
        </div>

        <div class="mt-4 grid gap-4 lg:grid-cols-2">
            @foreach ($this->metricGroups as $group)
                <x-ts-card class="overflow-hidden p-0!">
                    <table class="w-full text-sm">
                        <thead
                            class="bg-brand-sage-soft/60 dark:bg-brand-green/10 text-brand-green-deep dark:text-brand-cream text-xs font-semibold tracking-wide uppercase"
                        >
                            <tr>
                                <th class="px-4 py-2 text-left font-semibold">
                                    <span class="flex items-center gap-2">
                                        <x-icon :name="$group['icon']" class="size-4 shrink-0" />
                                        {{ $group['title'] }}
                                    </span>
                                </th>
                                <th class="w-24 px-4 py-2 text-right text-[0.65rem] font-semibold">
                                    {{ __('Period') }}
                                </th>
                                <th class="w-24 px-4 py-2 text-right text-[0.65rem] font-semibold">
                                    {{ __('Total') }}
                                </th>
                            </tr>
                        </thead>

                        <tbody class="divide-brand-green/10 divide-y dark:divide-white/10">
                            @foreach ($group['rows'] as $row)
                                <tr
                                    @if ($row['chart'])
                                        role="button"
                                        tabindex="0"
                                        class="hover:bg-brand-ink/5 focus-visible:outline-brand-coral dark:hover:bg-white/10 cursor-pointer transition-colors focus-visible:outline-2 focus-visible:-outline-offset-2"
                                        x-on:keydown.enter="$el.click()"
                                        x-on:keydown.space.prevent="$el.click()"
                                        x-on:click="
                                            chart = '{{ $row['chart'] }}'
                                            $tsui.open.modal('usage-chart')
                                        "
                                    @endif
                                    data-test="metric-{{ $row['key'] }}"
                                >
                                    <td class="px-4 py-2">
                                        <span
                                            class="text-brand-ink dark:text-brand-cream flex items-center gap-2 font-medium"
                                        >
                                            {{ $row['label'] }}

                                            @if ($row['chart'])
                                                <x-icon
                                                    name="chart-bar"
                                                    class="text-brand-green/35 dark:text-brand-sage/35 size-3.5 shrink-0"
                                                />
                                            @endif
                                        </span>

                                        @if ($row['hint'])
                                            <span
                                                class="text-brand-ink/55 dark:text-brand-sage/65 mt-0.5 block text-xs font-medium"
                                            >
                                                {{ $row['hint'] }}
                                            </span>
                                        @endif
                                    </td>
                                    <td
                                        class="text-brand-green dark:text-brand-sage w-24 px-4 py-2 text-right font-semibold tabular-nums"
                                    >
                                        {{ $row['period'] ?? '—' }}
                                    </td>
                                    <td
                                        class="text-brand-ink dark:text-brand-cream w-24 px-4 py-2 text-right font-semibold tabular-nums"
                                    >
                                        {{ $row['total'] }}
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </x-ts-card>
            @endforeach
        </div>
    </section>

    <div class="mt-6 flex flex-wrap items-end justify-between gap-2">
        <div>
            <div class="flex items-center gap-2">
                <x-icon name="user-group" class="text-brand-coral size-5" />

                <x-ts-heading size="lg" class="text-brand-green dark:text-brand-cream font-semibold">
                    {{ __('Average photos per user') }}
                </x-ts-heading>
            </div>

            <x-ts-text class="text-brand-ink/70 dark:text-brand-sage/80 mt-1">
                {{ __('Paid users have an active subscription. Lifetime includes purchased plans and admin grants.') }}
            </x-ts-text>
        </div>
    </div>

    <div class="mt-4">
        <x-ts-card class="p-0!">
            <div class="bg-brand-green/10 grid grid-cols-2 gap-px sm:grid-cols-4 dark:bg-white/10">
                <div class="dark:bg-dark-800 bg-white px-4 py-3">
                    <x-ts-text
                        class="text-brand-green-deep dark:text-brand-sage text-xs font-semibold tracking-wide uppercase"
                    >
                        {{ __('Users') }}
                    </x-ts-text>
                    <x-ts-heading size="xl" class="mt-1 font-semibold tabular-nums">
                        {{ number_format($this->snapshot['avg_photos_per_user'], 1) }}
                    </x-ts-heading>
                    <x-ts-text class="text-brand-ink/70 dark:text-brand-sage/80 text-xs font-medium">
                        {{ __(':count users', ['count' => number_format($this->snapshot['users'])]) }}
                    </x-ts-text>
                </div>

                <div class="dark:bg-dark-800 bg-white px-4 py-3">
                    <x-ts-text
                        class="text-brand-green-deep dark:text-brand-sage text-xs font-semibold tracking-wide uppercase"
                    >
                        {{ __('Free users') }}
                    </x-ts-text>
                    <x-ts-heading size="xl" class="mt-1 font-semibold tabular-nums">
                        {{ number_format($this->snapshot['avg_photos_per_free_user'], 1) }}
                    </x-ts-heading>
                    <x-ts-text class="text-brand-ink/70 dark:text-brand-sage/80 text-xs font-medium">
                        {{ __(':count free users', ['count' => number_format($this->snapshot['free_users'])]) }}
                    </x-ts-text>
                </div>

                <div class="dark:bg-dark-800 bg-white px-4 py-3">
                    <x-ts-text
                        class="text-brand-green-deep dark:text-brand-sage text-xs font-semibold tracking-wide uppercase"
                    >
                        {{ __('Paid') }}
                    </x-ts-text>
                    <x-ts-heading size="xl" class="mt-1 font-semibold tabular-nums">
                        {{ number_format($this->snapshot['avg_photos_per_paid_user'], 1) }}
                    </x-ts-heading>
                    <x-ts-text class="text-brand-ink/70 dark:text-brand-sage/80 text-xs font-medium">
                        {{ __(':count paid subscribers', ['count' => number_format($this->snapshot['paid_users'])]) }}
                    </x-ts-text>
                </div>

                <div class="dark:bg-dark-800 bg-white px-4 py-3">
                    <x-ts-text
                        class="text-brand-green-deep dark:text-brand-sage text-xs font-semibold tracking-wide uppercase"
                    >
                        {{ __('Lifetime users') }}
                    </x-ts-text>
                    <x-ts-heading size="xl" class="mt-1 font-semibold tabular-nums">
                        {{ number_format($this->snapshot['avg_photos_per_lifetime_user'], 1) }}
                    </x-ts-heading>
                    <x-ts-text class="text-brand-ink/70 dark:text-brand-sage/80 text-xs font-medium">
                        {{ __(':count lifetime users', ['count' => number_format($this->snapshot['lifetime_users'])]) }}
                    </x-ts-text>
                </div>
            </div>
        </x-ts-card>
    </div>

    <section class="mt-6" aria-labelledby="attribution-heading">
        <div class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <div class="flex items-center gap-2">
                    <x-icon name="megaphone" class="text-brand-coral size-5" />

                    <x-ts-heading
                        id="attribution-heading"
                        size="lg"
                        class="text-brand-green dark:text-brand-cream font-semibold"
                    >
                        {{ __('Acquisition') }}
                    </x-ts-heading>
                </div>

                <x-ts-text class="text-brand-ink/70 dark:text-brand-sage/80 mt-1">
                    {{ __('Where new accounts come from and how many end up paying.') }}
                </x-ts-text>
            </div>

            <x-ts-text class="text-brand-ink/55 dark:text-brand-sage/70 text-xs font-medium">
                {{ __('Only accounts created after attribution was enabled.') }}
            </x-ts-text>
        </div>

        <x-ts-card class="mt-4 overflow-hidden p-0!">
            @php($attribution = collect($this->attribution))

            @if ($attribution->isEmpty())
                <div class="p-6">
                    <x-ts-text class="text-brand-ink/70 dark:text-brand-sage/80">
                        {{ __('No attribution data yet.') }}
                    </x-ts-text>
                </div>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="text-brand-ink/60 dark:text-brand-sage/70 text-xs uppercase">
                            <tr>
                                <th class="px-4 py-3 font-semibold">{{ __('Source') }}</th>
                                <th class="px-4 py-3 font-semibold">{{ __('Traffic medium') }}</th>
                                <th class="px-4 py-3 text-right font-semibold">{{ __('Signups') }}</th>
                                <th class="px-4 py-3 text-right font-semibold">{{ __('Converted') }}</th>
                                <th class="px-4 py-3 text-right font-semibold">{{ __('Conversion') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-brand-green/10 divide-y dark:divide-white/10">
                            @foreach ($attribution as $row)
                                <tr data-test="attribution-row">
                                    <td class="px-4 py-3 font-medium">{{ $row['source'] }}</td>
                                    <td class="text-brand-ink/70 dark:text-brand-sage/80 px-4 py-3">
                                        {{ $row['medium'] ?? '—' }}
                                    </td>
                                    <td class="px-4 py-3 text-right">{{ number_format($row['signups']) }}</td>
                                    <td class="px-4 py-3 text-right">{{ number_format($row['paid']) }}</td>
                                    <td class="px-4 py-3 text-right">{{ number_format($row['conversion'], 1) }}%</td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot class="border-brand-green/10 border-t dark:border-white/10">
                            <tr class="font-semibold">
                                <td class="px-4 py-3">{{ __('Total') }}</td>
                                <td class="px-4 py-3"></td>
                                <td class="px-4 py-3 text-right">{{ number_format($attribution->sum('signups')) }}</td>
                                <td class="px-4 py-3 text-right">{{ number_format($attribution->sum('paid')) }}</td>
                                <td class="px-4 py-3 text-right">
                                    {{ number_format($attribution->sum('signups') > 0 ? ($attribution->sum('paid') / $attribution->sum('signups')) * 100 : 0, 1) }}%
                                </td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            @endif
        </x-ts-card>
    </section>

    <x-ts-modal name="usage-chart" class="w-full max-w-3xl">
        <div class="space-y-6" data-test="usage-chart-content">
            <div>
                <x-ts-heading size="lg" x-text="titles[chart] ?? ''"></x-ts-heading>

                <x-ts-text class="mt-1">
                    {{ __('Last 12 months, including the current month.') }}
                </x-ts-text>
            </div>

            @foreach ($this->chartSeries as $metric => $series)
                <template x-if="chart === @js($metric)">
                    <div>
                        <x-usage-chart :series="$series" :label="$this->chartTitles[$metric]" />
                    </div>
                </template>
            @endforeach
        </div>
    </x-ts-modal>
</div>
