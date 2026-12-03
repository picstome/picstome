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
            'bookings' => __('Bookings'),
            'public_bookings' => __('Public page bookings'),
            'confirmed_bookings' => __('Confirmed bookings'),
            'booking_teams' => __('Teams booking'),
            'booking_payments' => __('Booking payments'),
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
                <x-date
                    range
                    wire:model.live="customRange"
                    :label="__('Date range')"
                    class="w-full sm:w-64"
                />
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

    <section class="mt-8" aria-labelledby="period-heading">
        <div class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <div class="flex items-center gap-2">
                    <x-icon name="arrow-trending-up" class="text-brand-coral size-5" />

                    <x-ts-heading
                        id="period-heading"
                        size="lg"
                        class="text-brand-green dark:text-brand-cream font-semibold"
                    >
                        {{ __('New in period') }}
                    </x-ts-heading>
                </div>

                <x-ts-text class="text-brand-ink/70 dark:text-brand-sage/80 mt-1">{{ $this->periodLabel }}</x-ts-text>
            </div>

            <x-ts-text class="text-brand-ink/55 dark:text-brand-sage/70 flex items-center gap-2 text-xs font-medium">
                <x-icon name="chart-bar" class="size-4" />
                {{ __('Click a metric to see its 12-month chart') }}
            </x-ts-text>
        </div>

        <x-ts-card class="mt-4 overflow-hidden p-0!">
            <div class="divide-brand-green/10 dark:divide-white/10 grid divide-y lg:grid-cols-3 lg:divide-x lg:divide-y-0">
                <x-stat-group :title="__('Content')" :description="__('Created in the period')" icon="photo" tone="green">
                    <x-stat-row
                        :label="__('Photos')"
                        :value="number_format($this->rangeStats['photos'])"
                        data-test="photos-card"
                        clickable
                        x-on:click="chart = 'photos'; $tsui.open.modal('usage-chart')"
                    />

                    <x-stat-row
                        :label="__('Galleries')"
                        :value="number_format($this->rangeStats['galleries'])"
                        clickable
                        x-on:click="chart = 'galleries'; $tsui.open.modal('usage-chart')"
                    />

                    <x-stat-row
                        :label="__('Contracts')"
                        :value="number_format($this->rangeStats['contracts'])"
                        clickable
                        x-on:click="chart = 'contracts'; $tsui.open.modal('usage-chart')"
                    />
                </x-stat-group>

                <x-stat-group :title="__('Users and plans')" :description="__('New accounts and plan changes')" icon="users" tone="coral">
                    <x-stat-row
                        :label="__('Users')"
                        :value="number_format($this->rangeStats['users'])"
                        clickable
                        x-on:click="chart = 'users'; $tsui.open.modal('usage-chart')"
                    />

                    <x-stat-row
                        :label="__('Paid users')"
                        :value="number_format($this->rangeStats['paid_users'])"
                        :hint="__('Subscription started')"
                        clickable
                        x-on:click="chart = 'paid_users'; $tsui.open.modal('usage-chart')"
                    />

                    <x-stat-row
                        :label="__('Lifetime users')"
                        :value="number_format($this->rangeStats['lifetime_users'])"
                        :hint="__('Purchased or granted')"
                        clickable
                        x-on:click="chart = 'lifetime_users'; $tsui.open.modal('usage-chart')"
                    />
                </x-stat-group>

                <x-stat-group :title="__('Billing')" :description="__('Invoices and Stripe payments')" icon="receipt-percent" tone="sage">
                    <x-stat-row
                        :label="__('Invoices')"
                        :value="number_format($this->rangeStats['invoices'])"
                        :hint="$this->rangeStats['invoice_teams'] > 0
                            ? __('Used by :count teams', ['count' => number_format($this->rangeStats['invoice_teams'])])
                            : __('No issued invoices')"
                        data-test="invoices-card"
                        clickable
                        x-on:click="chart = 'invoices'; $tsui.open.modal('usage-chart')"
                    />

                    <x-stat-row
                        :label="__('Stripe payments')"
                        :value="number_format($this->rangeStats['stripe_payments'])"
                        :hint="__('Completed through Stripe')"
                        data-test="stripe-payments-card"
                        clickable
                        x-on:click="chart = 'stripe_payments'; $tsui.open.modal('usage-chart')"
                    />
                </x-stat-group>
            </div>
        </x-ts-card>
    </section>

    <section class="mt-8" aria-labelledby="bookings-heading">
        <div class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <div class="flex items-center gap-2">
                    <x-icon name="calendar-days" class="text-brand-coral size-5" />

                    <x-ts-heading
                        id="bookings-heading"
                        size="lg"
                        class="text-brand-green dark:text-brand-cream font-semibold"
                    >
                        {{ __('Bookings') }}
                    </x-ts-heading>
                </div>

                <x-ts-text class="text-brand-ink/70 dark:text-brand-sage/80 mt-1">
                    {{ __('Sessions booked, their outcome and which teams use the feature.') }}
                </x-ts-text>
            </div>

            <div class="flex flex-wrap items-center gap-3">
                <x-ts-text class="text-brand-ink/70 dark:text-brand-sage/80 text-sm font-medium">
                    {{ $this->periodLabel }}
                </x-ts-text>

                <x-ts-text class="text-brand-ink/55 dark:text-brand-sage/70 flex items-center gap-2 text-xs font-medium">
                    <x-icon name="chart-bar" class="size-4" />
                    {{ __('Click a metric to see its 12-month chart') }}
                </x-ts-text>
            </div>
        </div>

        <x-ts-card class="mt-4 overflow-hidden p-0!">
            <div class="divide-brand-green/10 dark:divide-white/10 grid divide-y lg:grid-cols-3 lg:divide-x lg:divide-y-0">
                <x-stat-group :title="__('Volume')" :description="__('Created in the period')" icon="calendar-days" tone="green">
                    <x-stat-row
                        :label="__('Bookings')"
                        :value="number_format($this->rangeStats['bookings'])"
                        :hint="__('Booked sessions in the period')"
                        data-test="bookings-card"
                        clickable
                        x-on:click="chart = 'bookings'; $tsui.open.modal('usage-chart')"
                    />

                    <x-stat-row
                        :label="__('Public page')"
                        :value="number_format($this->rangeStats['public_bookings'])"
                        :hint="__('From the booking page')"
                        data-test="public-bookings-card"
                        clickable
                        x-on:click="chart = 'public_bookings'; $tsui.open.modal('usage-chart')"
                    />

                    <x-stat-row
                        :label="__('Photographer-created')"
                        :value="number_format($this->rangeStats['photographer_bookings'])"
                        :hint="__('Manual or payment link')"
                        data-test="photographer-bookings-card"
                    />

                    <x-stat-row
                        :label="__('Booking payments')"
                        :value="number_format($this->rangeStats['booking_payments'])"
                        :hint="__('Completed payments linked to a booking')"
                        data-test="booking-payments-card"
                        clickable
                        x-on:click="chart = 'booking_payments'; $tsui.open.modal('usage-chart')"
                    />
                </x-stat-group>

                <x-stat-group :title="__('Outcome')" :description="__('What happened to them')" icon="check-circle" tone="coral">
                    <x-stat-row
                        :label="__('Confirmed')"
                        :value="number_format($this->rangeStats['confirmed_bookings'])"
                        :hint="__('Accepted or completed')"
                        data-test="confirmed-bookings-card"
                    />

                    <x-stat-row
                        :label="__('Pending')"
                        :value="number_format($this->rangeStats['pending_bookings'])"
                        :hint="__('Waiting for payment or confirmation')"
                        data-test="pending-bookings-card"
                    />

                    <x-stat-row
                        :label="__('Cancelled or expired')"
                        :value="number_format($this->rangeStats['lost_bookings'])"
                        :hint="__('Did not go ahead')"
                        data-test="lost-bookings-card"
                    />

                    <x-stat-row
                        :label="__('Teams booking')"
                        :value="number_format($this->rangeStats['booking_teams'])"
                        :hint="__('Distinct teams in the period')"
                        data-test="booking-teams-card"
                        clickable
                        x-on:click="chart = 'booking_teams'; $tsui.open.modal('usage-chart')"
                    />
                </x-stat-group>

                <x-stat-group :title="__('Adoption')" :description="__('All time')" icon="user-group" tone="sage">
                    <x-stat-row
                        :label="__('Total bookings')"
                        :value="number_format($this->snapshot['bookings'])"
                        :hint="__('All time')"
                        data-test="bookings-total-card"
                    />

                    <x-stat-row
                        :label="__('Teams with bookings')"
                        :value="number_format($this->snapshot['booking_teams'])"
                        :hint="__('They have used the feature')"
                        data-test="teams-with-bookings-card"
                    />

                    <x-stat-row
                        :label="__('Teams with products')"
                        :value="number_format($this->snapshot['booking_ready_teams'])"
                        :hint="__('With active booking products')"
                        data-test="booking-ready-teams-card"
                    />

                    <x-stat-row
                        :label="__('Accounts using bookings')"
                        :value="number_format($this->snapshot['booking_adoption'], 1).'%'"
                        :hint="__(':count of :total accounts', [
                            'count' => number_format($this->snapshot['booking_teams']),
                            'total' => number_format($this->snapshot['accounts']),
                        ])"
                        data-test="booking-adoption-card"
                    />
                </x-stat-group>
            </div>
        </x-ts-card>
    </section>

    <section class="mt-8" aria-labelledby="attribution-heading">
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
                        <tbody class="divide-brand-green/10 dark:divide-white/10 divide-y">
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
                        <tfoot class="border-brand-green/10 dark:border-white/10 border-t">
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

    <section class="mt-8" aria-labelledby="totals-heading">
        <div class="flex flex-wrap items-end justify-between gap-3">
            <div class="flex items-center gap-2">
                <x-icon name="chart-pie" class="text-brand-coral size-5" />

                <x-ts-heading
                    id="totals-heading"
                    size="lg"
                    class="text-brand-green dark:text-brand-cream font-semibold"
                >
                    {{ __('Current totals') }}
                </x-ts-heading>
            </div>

            <div class="text-brand-ink/70 dark:text-brand-sage/80 flex items-center gap-2 text-sm font-medium">
                <x-icon name="clock" class="size-4" />
                <span>{{ __('Updated :time', ['time' => $this->updatedLabel]) }}</span>
            </div>
        </div>

        <x-ts-card class="mt-4 overflow-hidden p-0!">
            <div class="divide-brand-green/10 dark:divide-white/10 grid divide-y lg:grid-cols-3 lg:divide-x lg:divide-y-0">
                <x-stat-group :title="__('Library')" :description="__('Storage and documents')" icon="rectangle-stack" tone="green">
                    <x-stat-row
                        :label="__('Photos stored')"
                        :value="number_format($this->snapshot['photos'])"
                        :hint="__('Current photo files')"
                    />

                    <x-stat-row
                        :label="__('S3 storage used')"
                        :value="$this->formatFileSize($this->snapshot['storage_bytes'])"
                        :hint="__('Includes retained versions')"
                    />

                    <x-stat-row
                        :label="__('Galleries')"
                        :value="number_format($this->snapshot['galleries'])"
                    />

                    <x-stat-row
                        :label="__('Contracts')"
                        :value="number_format($this->snapshot['contracts'])"
                    />
                </x-stat-group>

                <x-stat-group :title="__('Accounts')" :description="__('Users and Stripe accounts')" icon="users" tone="coral">
                    <x-stat-row
                        :label="__('Users')"
                        :value="number_format($this->snapshot['users'])"
                    />

                    <x-stat-row
                        :label="__('Stripe accounts')"
                        :value="number_format($this->snapshot['stripe_accounts'])"
                        :hint="__(':count of :total accounts', [
                            'count' => number_format($this->snapshot['stripe_accounts']),
                            'total' => number_format($this->snapshot['accounts']),
                        ])"
                        data-test="stripe-accounts-card"
                    />
                </x-stat-group>

                <x-stat-group :title="__('Monetization')" :description="__('Accumulated billing')" icon="banknotes" tone="sage">
                    <x-stat-row
                        :label="__('Invoices')"
                        :value="number_format($this->snapshot['invoices'])"
                        :hint="$this->snapshot['invoice_teams'] > 0
                            ? __('Used by :count teams', ['count' => number_format($this->snapshot['invoice_teams'])])
                            : __('Not used yet')"
                        data-test="invoices-total-card"
                    />

                    <x-stat-row
                        :label="__('Stripe payments')"
                        :value="number_format($this->snapshot['stripe_payments'])"
                        :hint="__('Completed through Stripe')"
                        data-test="stripe-payments-total-card"
                    />
                </x-stat-group>
            </div>
        </x-ts-card>
    </section>

    <div class="mt-8 flex flex-wrap items-end justify-between gap-2">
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

    <div class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <x-stat-card
            :label="__('Users')"
            :value="number_format($this->snapshot['avg_photos_per_user'], 1)"
            :hint="__(':count users', ['count' => number_format($this->snapshot['users'])])"
        />

        <x-stat-card
            :label="__('Free users')"
            :value="number_format($this->snapshot['avg_photos_per_free_user'], 1)"
            :hint="__(':count free users', ['count' => number_format($this->snapshot['free_users'])])"
        />

        <x-stat-card
            :label="__('Paid')"
            :value="number_format($this->snapshot['avg_photos_per_paid_user'], 1)"
            :hint="__(':count paid subscribers', ['count' => number_format($this->snapshot['paid_users'])])"
        />

        <x-stat-card
            :label="__('Lifetime users')"
            :value="number_format($this->snapshot['avg_photos_per_lifetime_user'], 1)"
            :hint="__(':count lifetime users', ['count' => number_format($this->snapshot['lifetime_users'])])"
        />
    </div>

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
