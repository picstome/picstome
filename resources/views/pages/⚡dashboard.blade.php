<?php

use App\Models\BookingSetting;
use App\Models\Gallery;
use App\Services\FinanceOverviewService;
use App\Services\RevenueService;
use App\Traits\FormatsMoney;
use Illuminate\Support\Facades\Auth;
use Laravel\Cashier\Cashier;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    use FormatsMoney;

    #[Computed]
    public function birthdaySoonCustomers()
    {
        return $this->team->customers()
            ->birthdaySoon()
            ->get()
            ->filter(fn ($customer) => $customer->isBirthdaySoon())
            ->sortBy(function ($customer) {
                $now = now()->startOfDay();
                $thisYearBirthday = $customer->birthdate->copy()->year($now->year);
                if ($thisYearBirthday->lt($now)) {
                    $thisYearBirthday->addYear();
                }

                return $now->diffInDays($thisYearBirthday, false);
            });
    }

    #[Computed]
    public function customersCount()
    {
        return $this->team->customers()->count();
    }

    #[Computed]
    public function expiringGalleries()
    {
        return $this->team->galleries()
            ->whereNotNull('expiration_date')
            ->where('expiration_date', '>=', now()->copy()->startOfDay())
            ->where('expiration_date', '<=', now()->addDays(7)->toDateString())
            ->orderBy('expiration_date')
            ->get();
    }

    #[Computed]
    public function galleriesCount()
    {
        return $this->team->galleries()->count();
    }

    #[Computed]
    public function incompleteSteps()
    {
        $dismissed = $this->team->dismissed_setup_steps ?? [];

        return collect($this->steps)
            ->where('complete', false)
            ->reject(fn ($step) => in_array($step['key'], $dismissed));
    }

    /**
     * Money collected in the last 30 days, from Stripe payments and from the
     * invoices the team marked as paid by hand.
     */
    #[Computed]
    public function revenue30Days(): string
    {
        $amount = app(RevenueService::class)->lastDays($this->team, 30);

        return Cashier::formatAmount((int) round($amount * 100), $this->team->stripe_currency);
    }

    /**
     * Progress is based on the full checklist, including steps the user dismissed.
     *
     * @return array{completed: int, total: int, percent: int}
     */
    #[Computed]
    public function setupProgress(): array
    {
        $steps = collect($this->steps);
        $completed = $steps->where('complete', true)->count();
        $total = $steps->count();

        return [
            'completed' => $completed,
            'total' => $total,
            'percent' => $total > 0 ? (int) round(($completed / $total) * 100) : 0,
        ];
    }

    #[Computed]
    public function steps()
    {
        return [
            [
                'short' => __('Configure'),
                'key' => 'branding',
                'label' => __('Configure branding settings'),
                'desc' => __('Upload your studio logos and visual identity.'),
                'action' => __('Configure branding'),
                'route' => route('branding.logos'),
                'icon' => 'paint-brush',
                'complete' => $this->isBrandingConfigured(),
            ],
            [
                'short' => __('Configure'),
                'key' => 'watermark',
                'label' => __('Configure watermark settings'),
                'desc' => __('Protect your photos with custom watermarks.'),
                'action' => __('Configure watermark'),
                'route' => route('branding.watermark'),
                'icon' => 'sparkles',
                'complete' => $this->isWatermarkConfigured(),
            ],
            [
                'short' => __('Set up'),
                'key' => 'portfolio',
                'label' => __('Set up your portfolio'),
                'desc' => __('Showcase your best work to attract clients.'),
                'action' => __('Set up portfolio'),
                'route' => route('portfolio'),
                'icon' => 'folder',
                'complete' => $this->isPortfolioComplete(),
            ],
            [
                'short' => __('Create'),
                'key' => 'biolink',
                'label' => __('Create your BioLink'),
                'desc' => __('Share a single link to all your socials and portfolio.'),
                'action' => __('Create BioLink'),
                'route' => route('public-profile'),
                'icon' => 'link',
                'complete' => $this->isBiolinkCreated(),
            ],
            [
                'short' => __('Configure'),
                'key' => 'payments',
                'label' => __('Configure payment settings'),
                'desc' => __('Enable payments to get paid for your work.'),
                'action' => __('Configure payments'),
                'route' => route('branding.payments'),
                'icon' => 'credit-card',
                'complete' => $this->isPaymentsConfigured(),
            ],
        ];
    }

    #[Computed]
    public function team()
    {
        return Auth::user()->currentTeam;
    }

    /**
     * Bookings are available to every photographer; only the kill switch
     * hides the agenda.
     */
    #[Computed]
    public function canSeeBookings(): bool
    {
        return (bool) Auth::user()?->canSeeBookingsFeature();
    }

    #[Computed]
    public function bookingTimezone(): string
    {
        return BookingSetting::forTeam($this->team)->timezone;
    }

    /**
     * Unpaid bookings, shown on the dashboard as a follow-up reminder.
     * Confirmed sessions already appear as photoshoots, so listing them here
     * would duplicate the information.
     *
     * @return \Illuminate\Support\Collection<int, \App\Models\Booking>
     */
    #[Computed]
    public function pendingBookings()
    {
        if (! $this->canSeeBookings) {
            return collect();
        }

        return app(FinanceOverviewService::class)->pendingBookings($this->team, 5);
    }

    #[Computed]
    public function totalGb()
    {
        return $this->team->hasUnlimitedStorage ? __('Unlimited') : $this->team->storage_limit_gb;
    }

    #[Computed]
    public function upcomingContractsAwaitingSignature()
    {
        return $this->team->contracts()
            ->whereNull('executed_at')
            ->orderBy('shooting_date')
            ->get();
    }

    #[Computed]
    public function upcomingPhotoshoots()
    {
        return $this->team->photoshoots()
            ->where('date', '>=', now()->copy()->startOfDay())
            ->with('customer')
            ->orderBy('date')
            ->get();
    }

    /**
     * Issued invoices that still have money pending.
     */
    #[Computed]
    public function unpaidInvoices()
    {
        return app(FinanceOverviewService::class)->unpaidInvoices($this->team, 25);
    }

    #[Computed]
    public function usagePercent()
    {
        return $this->team->hasUnlimitedStorage ? null : $this->team->storage_used_percent;
    }

    #[Computed]
    public function usedGb()
    {
        return $this->team->storage_used_gb;
    }

    #[Computed]
    public function user()
    {
        return Auth::user();
    }

    public function dismissStep(string $step)
    {
        $this->team->dismissSetupStep($step);
        $this->team->refresh();
    }

    public function formatEventDate($date)
    {
        return $date->isoFormat('MMM D, YYYY');
    }

    public function isToday($date)
    {
        return $date->isSameDay(now());
    }

    public function getUpcomingEventsAndReminders()
    {
        $events = collect();

        foreach ($this->birthdaySoonCustomers as $customer) {
            $now = now()->startOfDay();

            $birthday = $customer->birthdate->copy()->year($now->year);

            if ($birthday->lt($now)) {
                $birthday->addYear();
            }

            $isToday = $this->isToday($birthday);
            $age = $isToday ? $customer->age : $customer->age + 1;

            $events->push([
                'type' => 'birthday',
                'label' => $customer->name,
                'date' => $birthday,
                'link' => route('customers.show', $customer),
                'is_today' => $isToday,
                'icon' => 'cake',
                'badge' => $isToday ? __('Birthday today') : __('Birthday soon'),
                'badge_color' => $isToday ? 'green' : 'yellow',
                'badge_icon' => 'cake',
                'detail' => __('Turns :age', ['age' => $age]),
                'today_color' => 'green',
            ]);
        }

        foreach ($this->upcomingPhotoshoots as $photoshoot) {
            $isToday = $this->isToday($photoshoot->date);

            $events->push([
                'type' => 'photoshoot',
                'label' => $photoshoot->name,
                'date' => $photoshoot->date,
                'link' => route('photoshoots.show', ['photoshoot' => $photoshoot]),
                'is_today' => $isToday,
                'icon' => 'camera',
                'badge' => $isToday ? __('Scheduled today') : __('Scheduled'),
                'badge_color' => $isToday ? 'green' : 'blue',
                'badge_icon' => 'camera',
                'detail' => $photoshoot->customer?->name ?? $photoshoot->customer_name,
                'today_color' => 'green',
            ]);
        }

        foreach ($this->unpaidInvoices as $invoice) {
            $isOverdue = $invoice->due_date !== null && $invoice->due_date->isBefore(now()->startOfDay());
            $isToday = $invoice->due_date !== null && $this->isToday($invoice->due_date);

            $status = match (true) {
                $isOverdue => __('Overdue'),
                $isToday => __('Due today'),
                default => __('Payment pending'),
            };

            $events->push([
                'type' => 'invoice',
                'label' => $invoice->full_number ?? __('Invoice'),
                'date' => $invoice->due_date ?? $invoice->issue_date,
                'link' => route('invoices.show', $invoice),
                'is_today' => $isToday,
                'is_overdue' => $isOverdue,
                'icon' => 'receipt-percent',
                // The amount travels inside the badge: it only makes sense for
                // invoices, so a dedicated column would sit empty on every other
                // reminder.
                'badge' => $status.' · '.$this->money($invoice->pendingAmount()).' '.$invoice->currency,
                'badge_color' => match (true) {
                    $isOverdue => 'red',
                    $isToday => 'orange',
                    default => 'yellow',
                },
                'badge_icon' => $isOverdue ? 'exclamation-triangle' : 'receipt-percent',
                'detail' => $invoice->customer?->name,
                'today_color' => 'orange',
            ]);
        }

        foreach ($this->expiringGalleries as $gallery) {
            $isToday = $this->isToday($gallery->expiration_date);

            $events->push([
                'type' => 'gallery',
                'label' => $gallery->name,
                'date' => $gallery->expiration_date,
                'link' => route('galleries.show', ['gallery' => $gallery]),
                'is_today' => $isToday,
                'icon' => 'clock',
                'badge' => $isToday ? __('Expiring today') : __('Expiring soon'),
                'badge_color' => $isToday ? 'green' : 'red',
                'badge_icon' => 'clock',
                'detail' => null,
                'today_color' => 'green',
            ]);
        }

        foreach ($this->upcomingContractsAwaitingSignature as $contract) {
            $isToday = $this->isToday($contract->shooting_date);

            $events->push([
                'type' => 'contract',
                'label' => $contract->title ?? __('Contract'),
                'date' => $contract->shooting_date,
                'link' => route('contracts.show', ['contract' => $contract]),
                'is_today' => $isToday,
                'icon' => 'document-text',
                'badge' => __('Awaiting signature'),
                'badge_color' => 'orange',
                'badge_icon' => 'document-text',
                'detail' => $contract->location,
                'today_color' => 'green',
            ]);
        }

        return $events
            ->sortBy(fn (array $event) => [
                ($event['is_overdue'] ?? false) ? 0 : 1,
                $event['date']?->toDateString() ?? '9999-12-31',
            ])
            ->values();
    }

    public function hasUpcomingEventsOrReminders()
    {
        return
            $this->birthdaySoonCustomers?->isNotEmpty() ||
            $this->upcomingPhotoshoots?->isNotEmpty() ||
            $this->unpaidInvoices?->isNotEmpty() ||
            $this->expiringGalleries?->isNotEmpty() ||
            $this->upcomingContractsAwaitingSignature?->isNotEmpty();
    }

    public function isBiolinkCreated()
    {
        return $this->team->bioLinks()->exists();
    }

    public function isPaymentsConfigured()
    {
        return $this->team->hasCompletedOnboarding();
    }

    public function isPortfolioComplete()
    {
        return $this->team->galleries()->public()->exists();
    }

    public function isWatermarkConfigured()
    {
        return $this->team->hasBrandWatermark();
    }

    public function isBrandingConfigured()
    {
        return ! empty($this->team->brand_logo_path);
    }

    /**
     * The latest galleries with their cover and photo count, for the home.
     */
    #[Computed]
    public function latestGalleries()
    {
        return $this->team->galleries()
            ->with(['coverPhoto', 'firstImagePhoto'])
            ->withCount(['photos' => fn ($query) => $query->notArchived()])
            ->latest()
            ->limit(2)
            ->get();
    }

    /**
     * The most recently updated shared gallery, the one whose client activity
     * the home shows.
     */
    #[Computed]
    public function clientActivity(): ?Gallery
    {
        return $this->team->galleries()
            ->with('firstImagePhoto')
            ->where('is_shared', true)
            ->latest('updated_at')
            ->first();
    }

    /**
     * Pending and overdue money in the team currency, so the home can show a
     * task instead of a table of zeros.
     *
     * @return array{currency: string, pending: string, overdue: string, has_pending: bool, has_overdue: bool}
     */
    #[Computed]
    public function moneySummary(): array
    {
        $currency = strtoupper($this->team->stripe_currency ?: 'EUR');
        $invoices = $this->unpaidInvoices->filter(
            fn ($invoice) => strtoupper((string) $invoice->currency) === $currency,
        );
        $pending = (float) $invoices->sum(fn ($invoice) => $invoice->pendingAmount());
        $overdue = (float) $invoices
            ->filter(fn ($invoice) => $invoice->due_date?->isBefore(today()))
            ->sum(fn ($invoice) => $invoice->pendingAmount());

        return [
            'currency' => $currency,
            'pending' => Cashier::formatAmount((int) round($pending * 100), $currency),
            'overdue' => Cashier::formatAmount((int) round($overdue * 100), $currency),
            'has_pending' => $pending > 0,
            'has_overdue' => $overdue > 0,
        ];
    }
} ?>

<div>
    <livewire:storage-alert-banner />

    @if (! $this->team->subscribed() && request()->cookie('pro_banner_dismissed') !== '1')
        <section
            x-data="{ show: true }"
            x-show="show"
            data-test="pro-banner"
            class="border-brand-green/15 bg-brand-sage/20 dark:bg-brand-sage/5 relative overflow-hidden rounded-2xl border px-4 py-4 sm:px-8 sm:py-6 dark:border-white/10"
        >
            <button
                type="button"
                x-on:click="show = false; document.cookie = 'pro_banner_dismissed=1;path=/;max-age=31536000;samesite=lax'"
                class="text-brand-ink/50 hover:bg-white/50 hover:text-brand-ink dark:text-brand-sage/60 dark:hover:bg-white/10 dark:hover:text-brand-cream absolute top-2.5 right-2.5 flex size-7 items-center justify-center rounded-lg transition"
                aria-label="{{ __('Dismiss') }}"
                title="{{ __('Dismiss') }}"
                data-test="pro-banner-dismiss"
            >
                <x-icon name="x-mark" class="size-4" />
            </button>

            <div class="relative flex flex-col gap-3 pr-7 sm:gap-6 sm:pr-8 lg:flex-row lg:items-center lg:justify-between">
                <div class="flex items-start gap-3 sm:gap-4">
                    <div
                        class="text-brand-green dark:text-brand-sage flex size-8 shrink-0 items-center justify-center rounded-xl bg-white shadow-xs sm:size-11 dark:bg-white/10"
                    >
                        <x-icon name="shield-check" class="size-4 sm:size-5" />
                    </div>

                    <div class="min-w-0 max-w-2xl">
                        <x-ts-heading size="lg" class="text-brand-green dark:text-brand-cream font-semibold">
                            {{ __('Get More With Picstome Pro') }}
                        </x-ts-heading>
                        <x-ts-text size="sm" class="text-brand-ink/80 dark:text-brand-sage/85 mt-1 font-medium sm:mt-2 sm:text-sm">
                            {{ __('Unlock 1000GB storage, galleries that never expire, unlimited contracts, invoices and payments, and white label branding. Upgrade to Pro and power up your business.') }}
                        </x-ts-text>
                    </div>
                </div>

                <x-ts-button :href="route('subscribe')" variant="primary" class="shrink-0 self-start sm:self-auto">
                    {{ __('Upgrade to Pro') }}
                </x-ts-button>
            </div>
        </section>

        <x-ts-spacer class="my-4 sm:my-6" />
    @endif

    <x-page-header
        :title="__('Welcome back, :name', ['name' => $this->user->name])"
        :subtitle="now()->translatedFormat('l, j F')"
    >
        <x-ts-button :href="route('galleries', ['create' => 1])" variant="primary" wire:navigate>
            {{ __('New gallery') }}
        </x-ts-button>
    </x-page-header>

    <div class="mt-8 grid gap-8 xl:grid-cols-[minmax(0,1fr)_340px] xl:items-start">
        <div class="min-w-0 space-y-8">
            @if ($this->hasUpcomingEventsOrReminders())
                @php
                    $events = $this->getUpcomingEventsAndReminders();

                    $eventTypeLabels = [
                        'birthday' => __('Birthday'),
                        'photoshoot' => __('Photoshoot'),
                        'invoice' => __('Invoice'),
                        'gallery' => __('Gallery'),
                        'contract' => __('Contract'),
                    ];
                @endphp

                <section aria-labelledby="upcoming-events">
                    <div class="mb-5 flex items-center gap-3">
                        <h2 id="upcoming-events" class="text-brand-ink dark:text-brand-cream text-sm font-semibold">
                            {{ __('Upcoming Events & Reminders') }}
                        </h2>
                        <span class="bg-brand-green/10 dark:bg-white/10 h-px flex-1"></span>
                        <span class="text-brand-ink/50 dark:text-brand-sage/60 text-xs tabular-nums">
                            {{ trans_choice(':count reminder|:count reminders', $events->count()) }}
                        </span>
                    </div>

                    <ol>
                        @foreach ($events as $event)
                            @php
                                $isToday = ! empty($event['is_today']);
                                $isOverdue = ! empty($event['is_overdue']);
                                $showStatus = in_array($event['type'], ['invoice', 'contract', 'birthday'], true) || $isToday;
                                $needsAttention = $isOverdue || $event['type'] === 'contract';
                                $statusTone = match (true) {
                                    $needsAttention => 'text-brand-coral-deep dark:text-brand-coral',
                                    $isToday => 'text-brand-green dark:text-brand-sage',
                                    default => 'text-brand-ink/60 dark:text-brand-sage/70',
                                };
                            @endphp

                            <li
                                @class([
                                    'border-brand-green/10 dark:border-white/10 border-t first:border-t-0',
                                    'bg-brand-coral/5' => $needsAttention,
                                    'bg-brand-sage/15 dark:bg-brand-sage/10' => $isToday && ! $needsAttention,
                                ])
                            >
                                <a
                                    href="{{ $event['link'] }}"
                                    wire:navigate
                                    class="hover:bg-brand-sage/10 dark:hover:bg-white/5 -mx-3 grid grid-cols-[44px_minmax(0,1fr)] items-start gap-3 rounded-lg py-3 pr-8 pl-3 transition sm:grid-cols-[56px_minmax(0,1fr)_auto]"
                                >
                                    <span class="leading-none tabular-nums">
                                        <span
                                            @class([
                                                'block text-[19px] font-semibold',
                                                'text-brand-green dark:text-brand-sage' => $isToday,
                                                'text-brand-ink dark:text-brand-cream' => ! $isToday,
                                            ])
                                        >
                                            {{ $event['date']?->format('j') }}
                                        </span>
                                        <span class="text-brand-ink/60 dark:text-brand-sage/70 mt-1 block text-[11px]">
                                            {{ $event['date']?->translatedFormat('M') }}
                                        </span>
                                        @if ($event['date'] && $event['date']->year !== now()->year)
                                            <span class="text-brand-ink/45 dark:text-brand-sage/50 block text-[10px]">
                                                {{ $event['date']->year }}
                                            </span>
                                        @endif
                                    </span>

                                    <span class="min-w-0">
                                        <span class="text-brand-ink dark:text-brand-cream block truncate text-sm font-medium">
                                            {{ $event['label'] }}
                                        </span>
                                        <span class="text-brand-ink/60 dark:text-brand-sage/70 mt-0.5 block truncate text-xs">
                                            {{ $eventTypeLabels[$event['type']] ?? '' }}@if (filled($event['detail'])) · {{ $event['detail'] }}@endif
                                        </span>
                                    </span>

                                    @if ($showStatus)
                                        <span
                                            @class([
                                                'col-start-2 mt-1 text-[11.5px] font-medium sm:col-start-3 sm:mt-0 sm:whitespace-nowrap',
                                                $statusTone,
                                            ])
                                        >
                                            {{ $event['badge'] }}
                                        </span>
                                    @endif
                                </a>
                            </li>
                        @endforeach
                    </ol>
                </section>
            @endif

            @if ($this->canSeeBookings && $this->pendingBookings->isNotEmpty())
                <section>
                    <div class="flex flex-wrap items-end justify-between gap-3">
                        <div>
                            <h2 class="text-brand-ink dark:text-brand-cream text-sm font-semibold">
                                {{ __('Pending payments') }}
                            </h2>
                            <p class="text-brand-ink/60 dark:text-brand-sage/70 mt-0.5 text-xs">
                                {{ __('Unpaid bookings that need a follow-up. Confirmed sessions already appear as photoshoots.') }}
                            </p>
                        </div>

                        <x-ts-button :href="route('bookings', ['view' => 'agenda'])" variant="secondary" size="sm" icon="calendar-days">
                            {{ __('Open agenda') }}
                        </x-ts-button>
                    </div>

                    <div
                        class="border-brand-green/10 divide-brand-green/10 mt-4 divide-y overflow-hidden rounded-2xl border bg-white shadow-xs dark:divide-white/10 dark:border-white/10 dark:bg-white/5"
                    >
                        @foreach ($this->pendingBookings as $booking)
                            <a
                                href="{{ route('bookings', ['view' => 'agenda']) }}"
                                wire:navigate
                                class="hover:bg-brand-sage-soft/50 flex flex-wrap items-center gap-3 px-4 py-3 transition dark:hover:bg-white/5"
                            >
                                <span class="w-20 shrink-0 text-sm font-semibold">
                                    {{ $booking->starts_at->setTimezone($this->bookingTimezone)->translatedFormat('d M') }}
                                </span>
                                <span class="w-12 shrink-0 text-sm tabular-nums">
                                    {{ $booking->starts_at->setTimezone($this->bookingTimezone)->format('H:i') }}
                                </span>
                                <span class="min-w-0 flex-1">
                                    <span class="text-brand-ink block truncate text-sm font-medium dark:text-white">
                                        {{ $booking->product_name }}
                                    </span>
                                    <span class="block truncate text-xs text-zinc-500 dark:text-zinc-400">
                                        {{ $booking->customer_name }}
                                    </span>
                                </span>
                                <span class="shrink-0 text-sm font-semibold tabular-nums">
                                    {{ \Laravel\Cashier\Cashier::formatAmount(
                                        $booking->payment_kind === \App\Enums\PaymentKind::Deposit
                                            ? $booking->deposit_amount
                                            : $booking->total_amount,
                                        $booking->currency,
                                    ) }}
                                </span>
                                <x-ts-badge :color="$booking->status->color()" size="sm">
                                    {{ $booking->status->label() }}
                                </x-ts-badge>
                            </a>
                        @endforeach
                    </div>
                </section>
            @endif

            <section aria-labelledby="your-galleries">
                <div class="flex items-center gap-3">
                    <h2 id="your-galleries" class="text-brand-ink dark:text-brand-cream text-sm font-semibold">
                        {{ __('Your galleries') }}
                    </h2>
                    <span class="bg-brand-green/10 dark:bg-white/10 h-px flex-1"></span>
                    <span class="text-brand-ink/50 dark:text-brand-sage/60 text-xs tabular-nums">
                        {{ $this->galleriesCount }}
                    </span>
                </div>

                @php
                    $galleries = $this->latestGalleries;
                @endphp

                @if ($galleries->isEmpty())
                    <div class="border-brand-green/10 dark:border-white/10 mt-3 rounded-2xl border bg-white p-5 shadow-xs dark:bg-white/5">
                        <p class="text-brand-ink dark:text-brand-cream text-sm font-medium">
                            {{ __('No galleries yet') }}
                        </p>
                        <p class="text-brand-ink/60 dark:text-brand-sage/70 mt-1 text-xs">
                            {{ __('Create your first gallery and share it with your client.') }}
                        </p>
                        <x-ts-button :href="route('galleries', ['create' => 1])" variant="primary" size="sm" class="mt-4" wire:navigate>
                            {{ __('New gallery') }}
                        </x-ts-button>
                    </div>
                @else
                    <div class="mt-3 space-y-3">
                        @foreach ($galleries as $gallery)
                            @php
                                $cover = $gallery->coverPhoto?->cover_image_url ?? $gallery->firstImagePhoto?->cover_image_url;
                            @endphp

                            <a
                                href="{{ route('galleries.show', ['gallery' => $gallery]) }}"
                                wire:navigate
                                class="border-brand-green/10 hover:border-brand-green/25 dark:border-white/10 dark:hover:border-white/20 grid grid-cols-[112px_minmax(0,1fr)] gap-4 rounded-2xl border bg-white p-3 shadow-xs transition dark:bg-white/5"
                            >
                                <span class="bg-brand-sage/20 block h-[84px] overflow-hidden rounded-lg">
                                    @if ($cover)
                                        <img src="{{ $cover }}" alt="" class="size-full object-cover" />
                                    @endif
                                </span>

                                <span class="min-w-0 self-center">
                                    <span class="flex items-center justify-between gap-2">
                                        <span class="text-brand-ink dark:text-brand-cream truncate text-[13.5px] font-medium">
                                            {{ $gallery->name }}
                                        </span>
                                        <span class="bg-brand-sage/30 text-brand-green dark:bg-brand-sage/10 dark:text-brand-sage shrink-0 rounded-full px-2 py-0.5 text-[10.5px] font-medium">
                                            {{ $gallery->is_shared ? __('Shared') : __('Draft') }}
                                        </span>
                                    </span>
                                    <span class="text-brand-ink/60 dark:text-brand-sage/70 mt-1 block text-xs">
                                        {{ __(':count photos', ['count' => $gallery->photos_count]) }}
                                    </span>
                                    <span class="text-brand-green dark:text-brand-sage mt-2 block text-xs font-medium">
                                        {{ __('Open gallery') }}
                                    </span>
                                </span>
                            </a>
                        @endforeach
                    </div>
                @endif
            </section>
        </div>

        <aside class="space-y-5">
            @include('partials.year-in-review-card')

            @if ($this->incompleteSteps->count())
                <section class="border-brand-green/10 dark:border-white/10 dark:bg-white/5 rounded-2xl border bg-white p-5 shadow-xs">
                    <div class="flex items-center gap-3">
                        <h2 class="text-brand-ink dark:text-brand-cream text-sm font-semibold">
                            {{ __('Complete Your Account Setup') }}
                        </h2>
                        <span class="bg-brand-green/10 dark:bg-white/10 h-px flex-1"></span>
                        <span class="text-brand-ink/50 dark:text-brand-sage/60 text-xs tabular-nums">
                            {{ $this->setupProgress['completed'] }}/{{ $this->setupProgress['total'] }}
                        </span>
                    </div>

                    <div class="mt-3 grid grid-cols-5 gap-1">
                        @for ($i = 0; $i < $this->setupProgress['total']; $i++)
                            <span
                                @class([
                                    'h-[3px] rounded-full',
                                    'bg-brand-green dark:bg-brand-sage' => $i < $this->setupProgress['completed'],
                                    'bg-brand-sage/30 dark:bg-white/10' => $i >= $this->setupProgress['completed'],
                                ])
                            ></span>
                        @endfor
                    </div>

                    <ul class="divide-brand-green/10 dark:divide-white/10 mt-2 divide-y">
                        @foreach ($this->incompleteSteps as $step)
                            <li class="py-3 first:pt-2 last:pb-0" wire:key="setup-{{ $step['key'] }}">
                                <div class="flex items-start justify-between gap-2">
                                    <div class="min-w-0">
                                        <p class="text-brand-ink dark:text-brand-cream text-[13px] font-medium">
                                            {{ $step['label'] }}
                                        </p>
                                        <p class="text-brand-ink/60 dark:text-brand-sage/70 mt-0.5 text-xs">
                                            {{ $step['desc'] }}
                                        </p>
                                    </div>

                                    <div class="flex shrink-0 items-start gap-1">
                                        <x-ts-button
                                            size="sm"
                                            variant="ghost"
                                            :href="$step['route']"
                                            :title="$step['action']"
                                            class="text-brand-green! dark:text-brand-sage!"
                                        >
                                            {{ $step['short'] }}
                                        </x-ts-button>

                                        <x-ts-button
                                            icon="x-mark"
                                            variant="subtle"
                                            size="sm"
                                            wire:click="dismissStep('{{ $step['key'] }}')"
                                            :aria-label="__('Dismiss')"
                                        />
                                    </div>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif

            @php
                $money = $this->moneySummary;
            @endphp

            <section class="bg-brand-night dark:border dark:border-white/10 dark:bg-white/5 rounded-2xl px-5 py-5 text-brand-cream">
                <p class="text-brand-sage/80 text-[11.5px] font-medium">{{ __('Money') }}</p>

                @if ($money['has_pending'])
                    <p class="text-brand-sage/70 mt-2 text-[11.5px]">{{ __('Pending') }}</p>
                    <p class="mt-0.5 text-3xl leading-none font-semibold tracking-tight tabular-nums">
                        {{ $money['pending'] }}
                    </p>

                    @if ($money['has_overdue'])
                        <p class="text-brand-coral mt-1 text-xs font-medium">
                            {{ __('Overdue') }} {{ $money['overdue'] }}
                        </p>
                    @endif

                    <div class="mt-4 flex items-center justify-between gap-2 border-t border-white/10 pt-3">
                        <a href="{{ route('finance') }}" wire:navigate class="text-brand-sage hover:text-brand-cream text-[11px] font-medium">
                            {{ __('Collected, last 30 days') }}: {{ $this->revenue30Days }}
                        </a>
                        <a href="{{ route('invoices') }}" wire:navigate class="text-brand-sage hover:text-brand-cream text-xs font-medium">
                            {{ __('Invoices') }}
                        </a>
                    </div>
                @elseif ($this->pendingBookings->isNotEmpty())
                    <p class="mt-2 text-base font-semibold">
                        {{ trans_choice(':count booking awaiting payment|:count bookings awaiting payment', $this->pendingBookings->count()) }}
                    </p>
                    <div class="mt-4 flex items-center justify-between gap-2 border-t border-white/10 pt-3">
                        <a href="{{ route('finance') }}" wire:navigate class="text-brand-sage hover:text-brand-cream text-[11px] font-medium">
                            {{ __('Collected, last 30 days') }}: {{ $this->revenue30Days }}
                        </a>
                        <a href="{{ route('bookings', ['view' => 'agenda']) }}" wire:navigate class="text-brand-sage hover:text-brand-cream text-xs font-medium">
                            {{ __('Open agenda') }}
                        </a>
                    </div>
                @else
                    <p class="mt-2 text-base font-semibold">{{ __('No pending invoices') }}</p>
                    <p class="text-brand-sage/70 mt-1 text-xs leading-relaxed">
                        {{ __('When you issue an invoice, the pending balance appears here.') }}
                    </p>
                    <a
                        href="{{ route('invoices.create') }}"
                        wire:navigate
                        class="mt-4 grid h-8 place-items-center rounded-lg border border-white/15 text-xs font-medium text-brand-cream transition hover:bg-white/10"
                    >
                        {{ __('Create invoice') }}
                    </a>
                    <a href="{{ route('finance') }}" wire:navigate class="text-brand-sage/70 hover:text-brand-cream mt-3 block text-[11px] font-medium">
                        {{ __('Collected, last 30 days') }}: {{ $this->revenue30Days }}
                    </a>
                @endif
            </section>

            @php
                $activity = $this->clientActivity;
                $activityFavorites = $activity ? $activity->favoritePhotoIds()->count() : 0;
                $activityComments = $activity ? $activity->commentsCount() : 0;
                $activityCover = $activity?->coverPhoto?->cover_image_url ?? $activity?->firstImagePhoto?->cover_image_url;
            @endphp

            <section class="border-brand-green/10 dark:border-white/10 dark:bg-white/5 rounded-2xl border bg-white p-5 shadow-xs">
                <div class="flex items-center gap-3">
                    <h2 class="text-brand-ink dark:text-brand-cream text-sm font-semibold">
                        {{ __('Client activity') }}
                    </h2>
                    <span class="bg-brand-green/10 dark:bg-white/10 h-px flex-1"></span>
                </div>

                @if ($activity && ($activityFavorites > 0 || $activityComments > 0))
                    <div class="mt-3 flex items-center gap-3">
                        <span class="bg-brand-sage/20 size-10 shrink-0 overflow-hidden rounded-lg">
                            @if ($activityCover)
                                <img src="{{ $activityCover }}" alt="" class="size-full object-cover" />
                            @endif
                        </span>
                        <div class="min-w-0">
                            <p class="text-brand-ink dark:text-brand-cream truncate text-[13px] font-medium">
                                {{ $activity->name }}
                            </p>
                            <p class="text-brand-ink/60 dark:text-brand-sage/70 text-[11.5px]">
                                {{ trans_choice(':count favorite|:count favorites', $activityFavorites) }}
                                · {{ trans_choice(':count comment|:count comments', $activityComments) }}
                            </p>
                        </div>
                    </div>

                    <a
                        href="{{ route('galleries.show', ['gallery' => $activity]) }}"
                        wire:navigate
                        class="text-brand-green dark:text-brand-sage mt-3 inline-block text-xs font-medium"
                    >
                        {{ __('Open gallery') }}
                    </a>
                @else
                    <p class="text-brand-ink/60 dark:text-brand-sage/70 mt-2 text-xs">
                        {{ __('No favorites or comments yet. Share a gallery to start collecting them.') }}
                    </p>
                    <a href="{{ route('galleries') }}" wire:navigate class="text-brand-green dark:text-brand-sage mt-2 inline-block text-xs font-medium">
                        {{ __('Share a gallery') }}
                    </a>
                @endif
            </section>

            <section class="border-brand-green/10 dark:border-white/10 dark:bg-white/5 rounded-2xl border bg-white p-5 shadow-xs">
                <div class="flex items-center gap-3">
                    <h2 class="text-brand-ink dark:text-brand-cream text-sm font-semibold">
                        {{ __('Quick actions') }}
                    </h2>
                    <span class="bg-brand-green/10 dark:bg-white/10 h-px flex-1"></span>
                </div>

                <div class="mt-3">
                    <a href="{{ route('galleries', ['create' => 1]) }}" wire:navigate class="text-brand-ink dark:text-brand-cream border-brand-green/10 dark:border-white/10 flex items-center justify-between gap-2 border-t py-2 text-xs font-medium first:border-t-0">
                        {{ __('New gallery') }} <span class="text-brand-green dark:text-brand-sage">+</span>
                    </a>
                    <a href="{{ route('photoshoots', ['create' => 1]) }}" wire:navigate class="text-brand-ink dark:text-brand-cream border-brand-green/10 dark:border-white/10 flex items-center justify-between gap-2 border-t py-2 text-xs font-medium">
                        {{ __('Schedule a shoot') }} <span class="text-brand-green dark:text-brand-sage">+</span>
                    </a>
                    <a href="{{ route('invoices.create') }}" wire:navigate class="text-brand-ink dark:text-brand-cream border-brand-green/10 dark:border-white/10 flex items-center justify-between gap-2 border-t py-2 text-xs font-medium">
                        {{ __('Create invoice') }} <span class="text-brand-green dark:text-brand-sage">+</span>
                    </a>
                    <a href="{{ route('public-profile') }}" wire:navigate class="text-brand-ink dark:text-brand-cream border-brand-green/10 dark:border-white/10 flex items-center justify-between gap-2 border-t py-2 text-xs font-medium">
                        {{ __('Share your portfolio') }} <span class="text-brand-green dark:text-brand-sage">+</span>
                    </a>
                </div>
            </section>

            <section class="border-brand-green/10 dark:border-white/10 dark:bg-white/5 rounded-2xl border bg-white p-5 shadow-xs">
                <div class="flex items-center gap-3">
                    <h2 class="text-brand-ink dark:text-brand-cream text-sm font-semibold">
                        {{ __('Studio') }}
                    </h2>
                    <span class="bg-brand-green/10 dark:bg-white/10 h-px flex-1"></span>
                </div>

                @if (filled($this->team->handle))
                    <div class="mt-3 flex items-baseline justify-between gap-2">
                        <span class="text-brand-ink/50 dark:text-brand-sage/60 text-[11.5px]">{{ __('Public profile') }}</span>
                        <a
                            href="{{ route('handle.show', ['handle' => $this->team->handle]) }}"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="text-brand-ink dark:text-brand-cream hover:text-brand-green dark:hover:text-brand-sage text-[13px] font-medium tabular-nums"
                        >
                            {{ '@'.$this->team->handle }}
                        </a>
                    </div>
                    <a
                        href="{{ route('public-profile') }}"
                        wire:navigate
                        class="text-brand-green dark:text-brand-sage mt-2 inline-block text-xs font-medium"
                    >
                        {{ __('Edit') }}
                    </a>
                @else
                    <p class="text-brand-ink/60 dark:text-brand-sage/70 mt-2 text-xs">
                        {{ __('Set up your public profile to share your work.') }}
                    </p>
                    <a href="{{ route('public-profile') }}" wire:navigate class="text-brand-green dark:text-brand-sage mt-2 inline-block text-xs font-medium">
                        {{ __('Set up your public profile') }}
                    </a>
                @endif
            </section>
        </aside>
    </div>
</div>
