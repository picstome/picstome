<?php

use App\Services\YearInReviewService;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Layout('layouts.app', ['fullScreen' => true])] class extends Component
{
    /**
     * Year being reviewed. Kept in the URL so a story can be linked, while
     * years outside the account lifetime fall back to the current year.
     */
    #[Url(as: 'year')]
    public ?int $year = null;

    public function mount(YearInReviewService $service): void
    {
        $years = $service->availableYears(Auth::user());

        if ($this->year === null || ! in_array($this->year, $years, true)) {
            $this->year = $years[0];
        }
    }

    /**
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
    #[Computed]
    public function report(): array
    {
        return app(YearInReviewService::class)->report(Auth::user(), $this->year);
    }

    public function rendering(View $view): void
    {
        $view->title(__('Year in Review').' · '.$this->year);
    }
};
?>

@php
    $report = $this->report;
    $slides = $report['slides'];
    $years = $report['available_years'];
    $config = $report['config'];
    $user = Auth::user();
    $initials = \Illuminate\Support\Str::of((string) $user->name)
        ->trim()
        ->explode(' ')
        ->filter()
        ->map(fn (string $part): string => mb_strtoupper(mb_substr($part, 0, 1)))
        ->take(2)
        ->implode('');
    $initialTone = in_array($slides[0]['theme'], ['cream', 'sage'], true) ? 'light' : 'dark';
@endphp

@push('head')
    <link href="https://fonts.bunny.net/css?family=inter:400,500,600,700,800,900&display=swap" rel="stylesheet" />
    @vite('resources/js/year-in-review.js')
@endpush

<div
    data-year-in-review
    class="yir-root relative flex min-h-dvh flex-col overflow-hidden bg-brand-night-deep text-brand-cream"
>
    <div class="yir-backdrop pointer-events-none absolute inset-0" aria-hidden="true"></div>

    <script type="application/json" data-yir-config>{!! json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) !!}</script>

    <header class="relative z-10 flex items-center justify-between gap-2 px-4 pt-4 lg:hidden">
        <a
            href="{{ route('dashboard') }}"
            class="inline-flex items-center gap-1.5 rounded-full border border-white/12 bg-white/5 px-3 py-1.5 text-xs font-medium text-brand-cream/90 transition hover:bg-white/10"
        >
            <x-icon name="arrow-left" class="size-3.5" />
            {{ __('Dashboard') }}
        </a>

        <p class="truncate text-[10px] font-semibold tracking-[0.16em] text-brand-sage/80 uppercase">
            {{ __('Year in Review') }}
        </p>

        @if (count($years) > 1)
            <select
                data-yir-year-select
                aria-label="{{ __('Choose a year') }}"
                class="rounded-full border border-white/12 bg-white/5 px-3 py-1.5 text-xs font-semibold text-brand-cream outline-none focus:border-brand-sage"
            >
                @foreach ($years as $yearOption)
                    <option
                        value="{{ route('year-in-review', ['year' => $yearOption]) }}"
                        @selected($yearOption === $report['year'])
                        class="bg-brand-night text-brand-cream"
                    >
                        {{ $yearOption }}
                    </option>
                @endforeach
            </select>
        @else
            <span class="rounded-full border border-white/12 bg-white/5 px-3 py-1.5 text-xs font-semibold tabular-nums text-brand-cream">
                {{ $report['year'] }}
            </span>
        @endif
    </header>

    <h1 class="sr-only">{{ __('Your :year, in photos', ['year' => $report['year']]) }}</h1>

    <main class="relative z-10 mx-auto flex w-full max-w-6xl flex-1 flex-col items-center justify-center gap-5 px-3 pt-3 pb-4 lg:flex-row lg:gap-16 lg:px-8 lg:py-10">
        <section class="flex w-full flex-col items-center gap-4 lg:w-auto" aria-label="{{ __('Year in Review') }}">
            <div
                class="yir-frame"
                data-yir-frame
                data-tone="{{ $initialTone }}"
                aria-roledescription="carousel"
                aria-label="{{ __('Your :year, in photos', ['year' => $report['year']]) }}"
            >
                <div class="yir-progress">
                    @foreach ($slides as $i => $slide)
                        <button
                            type="button"
                            class="yir-progress-seg"
                            data-yir-segment="{{ $i }}"
                            aria-label="{{ __('Slide :current of :total', ['current' => $i + 1, 'total' => count($slides)]) }}"
                            @if ($i === 0) aria-current="true" @endif
                        >
                            <span class="yir-progress-track">
                                <span class="yir-progress-fill"></span>
                            </span>
                        </button>
                    @endforeach
                </div>

                <button
                    type="button"
                    class="yir-tap yir-tap-prev"
                    data-yir-prev
                    aria-label="{{ __('Previous slide') }}"
                ></button>
                <button
                    type="button"
                    class="yir-tap yir-tap-next"
                    data-yir-next
                    aria-label="{{ __('Next slide') }}"
                ></button>

                @foreach ($slides as $index => $slide)
                    @include('pages.year-in-review.'.$slide['type'], ['slide' => $slide, 'index' => $index])
                @endforeach
            </div>

            <div class="yir-mobile-controls flex w-full flex-wrap items-center justify-center gap-2 lg:hidden">
                <button
                    type="button"
                    class="yir-btn yir-btn-icon"
                    data-yir-prev
                    aria-label="{{ __('Previous slide') }}"
                >
                    <x-icon name="arrow-left" class="size-4" />
                </button>
                <button
                    type="button"
                    class="yir-btn yir-btn-primary yir-btn-icon"
                    data-yir-play
                    aria-pressed="false"
                >
                    <x-icon name="play" class="size-4 yir-icon-when-paused" />
                    <x-icon name="pause" class="size-4 yir-icon-when-playing" />
                </button>
                <button
                    type="button"
                    class="yir-btn yir-btn-icon"
                    data-yir-next
                    aria-label="{{ __('Next slide') }}"
                >
                    <x-icon name="arrow-right" class="size-4" />
                </button>
                <button
                    type="button"
                    class="yir-btn yir-btn-icon"
                    data-yir-sound
                    aria-pressed="false"
                    aria-label="{{ __('Unmute') }}"
                    title="{{ __('Unmute') }}"
                >
                    <x-icon name="speaker-x-mark" class="size-4 yir-sound-off" />
                    <x-icon name="speaker-wave" class="size-4 yir-sound-on" />
                </button>
                <button
                    type="button"
                    class="yir-btn"
                    data-yir-image
                    aria-label="{{ __('Download image') }}"
                >
                    <x-icon name="photo" class="size-4" />
                    {{ __('Image') }}
                </button>
                <button
                    type="button"
                    class="yir-btn"
                    data-yir-video hidden
                    aria-label="{{ __('Download video') }}"
                >
                    <x-icon name="film" class="size-4" />
                    {{ __('Video') }}
                </button>
            </div>

            <p
                class="yir-status w-full text-center text-xs leading-relaxed text-brand-sage lg:hidden"
                data-yir-status
                role="status"
                aria-live="polite"
            ></p>
        </section>

        <aside class="hidden w-full max-w-[22rem] shrink-0 lg:block">
            <p class="text-[11px] font-semibold tracking-[0.22em] text-brand-sage/75 uppercase">
                {{ __('Picstome · Year in Review') }}
            </p>
            <h2 class="mt-3 text-4xl font-bold tracking-tight text-brand-cream">
                {{ __('Your :year, in photos', ['year' => $report['year']]) }}
            </h2>
            <p class="mt-3 text-sm leading-relaxed text-brand-cream/65">
                {{ __("Only you can see this story. It is built from your studio's real activity in :year.", ['year' => $report['year']]) }}
            </p>

            <div class="mt-6 rounded-2xl border border-white/10 bg-white/[0.04] p-4">
                <div class="flex items-center gap-3">
                    <div class="grid size-10 shrink-0 place-items-center rounded-full bg-brand-sage/15 text-sm font-semibold text-brand-sage">
                        {{ $initials }}
                    </div>
                    <div class="min-w-0">
                        <p class="truncate text-sm font-semibold text-brand-cream">{{ $user->name }}</p>
                        <p class="truncate text-xs text-brand-cream/55">{{ $report['studio'] ?: $user->email }}</p>
                    </div>
                </div>
                <div class="mt-4 space-y-1 border-t border-white/10 pt-3 text-xs text-brand-cream/60">
                    <p>{{ $report['member_since'] }}</p>
                    <p>{{ $report['days_together'] }}</p>
                </div>
            </div>

            @if (count($years) > 1)
                <div class="mt-6">
                    <p class="text-[11px] font-semibold tracking-[0.16em] text-brand-cream/45 uppercase">
                        {{ __('Choose a year') }}
                    </p>
                    <div class="mt-2 flex flex-wrap gap-2">
                        @foreach ($years as $yearOption)
                            <a
                                href="{{ route('year-in-review', ['year' => $yearOption]) }}"
                                class="yir-year-chip"
                                @if ($yearOption === $report['year']) aria-current="page" @endif
                            >
                                {{ $yearOption }}
                            </a>
                        @endforeach
                    </div>
                </div>
            @endif

            <div class="mt-7 grid gap-2">
                <div class="grid grid-cols-[minmax(0,1fr)_auto] gap-2">
                    <button type="button" class="yir-btn yir-btn-primary w-full" data-yir-play aria-pressed="false">
                        <x-icon name="play" class="size-4 yir-icon-when-paused" />
                        <x-icon name="pause" class="size-4 yir-icon-when-playing" />
                        <span data-yir-play-label>{{ __('Play') }}</span>
                    </button>
                    <button
                        type="button"
                        class="yir-btn yir-btn-icon"
                        data-yir-sound
                        aria-pressed="false"
                        aria-label="{{ __('Unmute') }}"
                        title="{{ __('Unmute') }}"
                    >
                        <x-icon name="speaker-x-mark" class="size-4 yir-sound-off" />
                        <x-icon name="speaker-wave" class="size-4 yir-sound-on" />
                    </button>
                </div>

                <div class="grid grid-cols-2 gap-2">
                    <button
                        type="button"
                        class="yir-btn w-full"
                        data-yir-prev
                        aria-label="{{ __('Previous slide') }}"
                    >
                        <x-icon name="arrow-left" class="size-4" />
                        {{ __('Previous') }}
                    </button>
                    <button
                        type="button"
                        class="yir-btn w-full"
                        data-yir-next
                        aria-label="{{ __('Next slide') }}"
                    >
                        {{ __('Next') }}
                        <x-icon name="arrow-right" class="size-4" />
                    </button>
                </div>

                <button type="button" class="yir-btn w-full" data-yir-image>
                    <x-icon name="photo" class="size-4" />
                    {{ __('Download image') }}
                </button>
                <button type="button" class="yir-btn w-full" data-yir-video hidden>
                    <x-icon name="film" class="size-4" />
                    {{ __('Download video') }}
                </button>
            </div>

            <p class="yir-status mt-3 text-xs leading-relaxed text-brand-sage" data-yir-status role="status" aria-live="polite"></p>

            <p class="mt-4 text-[11px] leading-relaxed text-brand-cream/45">
                {{ __('Download the current slide as an image or the whole story as a video.') }}
            </p>
            <p class="mt-2 text-[11px] leading-relaxed text-brand-cream/35">
                {{ __('Use ← → to move between slides and Space to play or pause.') }}
            </p>
            <p class="mt-2 text-[11px] leading-relaxed text-brand-cream/35">
                {{ __('Music') }}:
                <a
                    href="https://loyaltyfreakmusic.com/music/lofi-ambient-songs/"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="underline decoration-white/20 underline-offset-2 transition hover:text-brand-cream/60"
                >“I'm glad you are here with me”</a>
                · Loyalty Freak Music (CC0)
            </p>

            <a
                href="{{ route('dashboard') }}"
                class="mt-6 inline-flex items-center gap-1.5 text-xs font-medium text-brand-cream/60 transition hover:text-brand-cream"
            >
                <x-icon name="arrow-left" class="size-3.5" />
                {{ __('Back to dashboard') }}
            </a>
        </aside>
    </main>

    <div
        class="yir-export"
        data-yir-export
        role="dialog"
        aria-modal="true"
        aria-hidden="true"
        aria-labelledby="yir-export-title"
    >
        <div class="flex w-full max-w-sm flex-col items-center gap-5 text-center">
            <div>
                <p class="text-[11px] font-semibold tracking-[0.2em] text-brand-sage/75 uppercase">
                    {{ __('Year in Review') }}
                </p>
                <h2 id="yir-export-title" class="mt-2 text-xl font-semibold text-brand-cream" data-yir-export-title>
                    {{ __('Preparing video…') }}
                </h2>
            </div>

            <div data-yir-export-preview></div>

            <div class="w-full">
                <div class="h-1.5 w-full overflow-hidden rounded-full bg-white/10">
                    <div class="h-full w-0 rounded-full bg-brand-sage transition-[width] duration-150" data-yir-export-progress></div>
                </div>
                <p class="mt-2 text-xs tabular-nums text-brand-cream/60" data-yir-export-label></p>
                <p class="mt-2 text-[11px] leading-relaxed text-brand-cream/40">
                    {{ __('Keep this tab open while it records.') }}
                </p>
            </div>

            <button type="button" class="yir-btn" data-yir-export-cancel>
                {{ __('Cancel') }}
            </button>
        </div>
    </div>
</div>
