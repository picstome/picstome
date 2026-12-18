<article
    class="yir-slide yir-slide-beginning"
    data-yir-slide
    data-theme="{{ $slide['theme'] }}"
    data-duration="{{ $slide['duration'] }}"
    data-index="{{ $index }}"
    @if ($index === 0) data-active="true" aria-hidden="false" @else aria-hidden="true" @endif
>
    <div class="yir-beginning-art" aria-hidden="true">
        <span>{{ $slide['year'] }}</span>
    </div>

    <div class="yir-beginning-body">
        <div class="flex items-start justify-between gap-4">
            <img
                src="/app-logo-dark.png"
                alt="Picstome"
                class="yir-brand-logo yir-anim"
                style="--yir-delay: 60ms"
            />
        </div>

        <p class="yir-eyebrow mt-[8cqw] text-brand-sage yir-anim" style="--yir-delay: 130ms">
            {{ $slide['kicker'] }}
        </p>

        <p class="yir-serif mt-[5cqw] text-[15cqw] leading-none text-brand-sage yir-anim" style="--yir-delay: 220ms">
            {{ $slide['year'] }}
        </p>

        <h2 class="yir-display yir-beginning-title">
            <span class="block yir-anim" style="--yir-delay: 320ms">{{ $slide['title_line1'] }}</span>
            <span class="yir-serif yir-anim" style="--yir-delay: 440ms">{{ $slide['title_line2'] }}</span>
        </h2>

        <p class="yir-beginning-text yir-anim" style="--yir-delay: 580ms">
            {{ $slide['body'] }}
        </p>

        <div class="mt-auto">
            <div class="yir-rule yir-anim" style="--yir-delay: 760ms"></div>
            <p class="mt-[3cqw] text-[2.7cqw] text-brand-cream/80 yir-anim" style="--yir-delay: 820ms">
                {{ $slide['member_since'] }}
            </p>
            <p class="mt-[0.8cqw] text-[2.5cqw] text-brand-cream/55 yir-anim" style="--yir-delay: 880ms">
                {{ $slide['studio'] }}
            </p>
        </div>
    </div>
</article>
