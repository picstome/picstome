@php
    $isActive = $index === 0;
@endphp

<article
    class="yir-slide yir-slide-cover"
    data-yir-slide
    data-theme="{{ $slide['theme'] }}"
    data-duration="{{ $slide['duration'] }}"
    data-index="{{ $index }}"
    @if ($isActive) data-active="true" aria-hidden="false" @else aria-hidden="true" @endif
>
    @if (! empty($slide['photo']))
        <img
            src="{{ $slide['photo'] }}"
            alt=""
            class="yir-cover-photo"
            loading="eager"
            decoding="async"
            draggable="false"
        />
    @else
        <div class="yir-cover-art" aria-hidden="true">
            <span class="yir-cover-years">{{ $slide['year'] }}</span>
            <span class="yir-cover-orb"></span>
        </div>
    @endif

    <div class="yir-cover-shade" aria-hidden="true"></div>

    <div class="yir-cover-body">
        <div class="flex items-start justify-between gap-4">
            <img
                src="/app-logo-dark.png"
                alt="Picstome"
                class="yir-brand-logo yir-anim"
                style="--yir-delay: 70ms"
            />
            <p class="yir-cover-kicker yir-anim" style="--yir-delay: 150ms">{{ $slide['kicker'] }}</p>
        </div>

        <div>
            <p class="yir-eyebrow text-brand-sage yir-anim" style="--yir-delay: 220ms">
                {{ $slide['greeting'] }}
            </p>

            <h2 class="yir-display yir-cover-title">
                <span class="block yir-anim" style="--yir-delay: 320ms">{{ $slide['title_line1'] }}</span>
                <span class="yir-serif yir-anim" style="--yir-delay: 440ms">{{ $slide['title_line2'] }}</span>
            </h2>

            <div class="yir-rule my-[5cqw] yir-anim" style="--yir-delay: 600ms"></div>

            <p class="text-[3.5cqw] font-semibold yir-anim" style="--yir-delay: 660ms">
                {{ $slide['studio'] }}
            </p>
            <p class="yir-cover-meta mt-[1.1cqw] yir-anim" style="--yir-delay: 740ms">
                <span>{{ $slide['member_since'] }}</span>
                <span class="opacity-40">·</span>
                <span>{{ $slide['days_together'] }}</span>
            </p>
        </div>
    </div>
</article>
