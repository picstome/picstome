<?php

use App\Services\AccountSummaryService;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

new class extends Component
{
    /** @var array<string, mixed> */
    public array $summary = [];

    public function mount(): void
    {
        $this->summary = app(AccountSummaryService::class)->forTeam(Auth::user()->currentTeam);
    }
}; ?>

<div>
    <a
        href="{{ $summary['subscription_url'] }}"
        data-test="account-summary"
        class="group border-brand-green/15 hover:border-brand-green/35 bg-white hover:bg-brand-sage-soft/70 dark:border-white/10 dark:bg-white/5 dark:hover:border-white/25 dark:hover:bg-white/10 focus-visible:outline-brand-green dark:focus-visible:outline-brand-sage block rounded-xl border px-3 py-2.5 shadow-xs transition focus-visible:outline-2 focus-visible:outline-offset-2"
    >
        <span class="flex items-center justify-between gap-2">
            <span class="text-brand-ink dark:text-brand-cream block min-w-0 truncate text-xs font-semibold">
                {{ __('Plan :plan', ['plan' => $summary['plan_label']]) }}
            </span>
            <x-icon
                name="chevron-right"
                class="text-brand-green dark:text-brand-sage size-3.5 shrink-0 transition group-hover:translate-x-0.5"
            />
        </span>

        <span class="text-brand-ink/65 dark:text-brand-sage/75 mt-2 block text-[11px] font-medium">
            {{ $summary['storage_used'] }} / {{ $summary['storage_total'] }}
            @unless ($summary['has_unlimited_storage'])
                · {{ $summary['storage_percent'] }}%
            @endunless
        </span>

        @unless ($summary['has_unlimited_storage'])
            <span class="bg-brand-sage/30 dark:bg-white/10 mt-2 block h-[3px] w-full overflow-hidden rounded-full">
                <span
                    class="{{ (float) $summary['storage_percent'] > 90 ? 'bg-brand-coral' : ((float) $summary['storage_percent'] > 75 ? 'bg-amber-400' : 'bg-brand-green dark:bg-brand-sage') }} block h-full rounded-full transition-[width] duration-300"
                    style="width: {{ min((float) $summary['storage_percent'], 100) }}%"
                ></span>
            </span>
        @endunless

        @if ($summary['renews_at_label'])
            <span class="text-brand-ink/50 dark:text-brand-sage/60 mt-2 block text-[11px]">
                {{ $summary['renews_at_label'] }}
            </span>
        @endif

        @if ($summary['is_free'])
            <span class="text-brand-green dark:text-brand-sage mt-2 flex items-center gap-1 text-[11px] font-semibold">
                <x-icon name="arrow-up-right" class="size-3" />
                {{ __('Upgrade to Pro') }}
            </span>
        @endif

        <span class="sr-only">{{ __('Subscription') }}</span>
    </a>
</div>
