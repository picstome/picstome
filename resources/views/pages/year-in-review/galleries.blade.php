@php
    $length = mb_strlen($slide['formatted']);
    $numberSize = match (true) {
        $length <= 2 => 27,
        $length <= 3 => 23,
        $length <= 4 => 19,
        $length <= 6 => 15.5,
        default => 12,
    };
@endphp

<article
    class="yir-slide yir-slide-galleries"
    data-yir-slide
    data-theme="{{ $slide['theme'] }}"
    data-duration="{{ $slide['duration'] }}"
    data-index="{{ $index }}"
    @if ($index === 0) data-active="true" aria-hidden="false" @else aria-hidden="true" @endif
>
    <p class="yir-eyebrow text-brand-green-deep/70 yir-anim">{{ $slide['eyebrow'] }}</p>

    <div class="yir-galleries-head">
        <p
            class="yir-number yir-anim"
            data-countup
            data-count="{{ $slide['count'] }}"
            style="--yir-number-size: {{ $numberSize }}cqw; --yir-delay: 170ms"
        >{{ $slide['formatted'] }}</p>

        <p class="yir-serif yir-galleries-unit yir-anim" style="--yir-delay: 300ms">
            {{ $slide['unit'] }}
        </p>

        <p class="yir-galleries-sub yir-anim" style="--yir-delay: 410ms">
            {{ $slide['subtitle'] }}
        </p>
    </div>

    @if (! empty($slide['names']))
        <div class="yir-gallery-cards">
            @foreach ($slide['names'] as $i => $name)
                <div class="yir-gallery-card yir-anim" style="--yir-delay: {{ 560 + $i * 130 }}ms">
                    <span class="yir-gallery-card-index">{{ str_pad($i + 1, 2, '0', STR_PAD_LEFT) }}</span>
                    <span class="yir-gallery-card-name">{{ $name }}</span>
                    <x-icon name="arrow-up-right" class="yir-gallery-card-icon" />
                </div>
            @endforeach
        </div>
    @endif
</article>
