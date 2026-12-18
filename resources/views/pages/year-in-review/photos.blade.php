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
    class="yir-slide yir-slide-photos"
    data-yir-slide
    data-theme="{{ $slide['theme'] }}"
    data-duration="{{ $slide['duration'] }}"
    data-index="{{ $index }}"
    @if ($index === 0) data-active="true" aria-hidden="false" @else aria-hidden="true" @endif
>
    <p class="yir-eyebrow text-brand-ink/60 yir-anim">{{ $slide['eyebrow'] }}</p>

    <div class="yir-photos-head">
        <p
            class="yir-number yir-anim"
            data-countup
            data-count="{{ $slide['count'] }}"
            style="--yir-number-size: {{ $numberSize }}cqw; --yir-delay: 170ms"
        >{{ $slide['formatted'] }}</p>

        <p class="yir-serif yir-photos-unit yir-anim" style="--yir-delay: 300ms">
            {{ $slide['unit'] }}
        </p>

        <p class="yir-photos-sub yir-anim" style="--yir-delay: 410ms">
            {{ $slide['subtitle'] }}
        </p>
    </div>

    <div class="yir-collage" aria-hidden="true">
        @for ($i = 0; $i < 3; $i++)
            <figure
                class="yir-photo-card yir-photo-card-{{ $i + 1 }} yir-anim"
                style="--yir-delay: {{ 600 + $i * 150 }}ms; --rot: {{ [-7, 6, -2][$i] }}deg;"
            >
                @if (! empty($slide['photos'][$i]))
                    <img
                        src="{{ $slide['photos'][$i] }}"
                        alt=""
                        loading="eager"
                        decoding="async"
                        draggable="false"
                    />
                @else
                    <span class="yir-photo-placeholder">
                        <x-icon name="photo" />
                    </span>
                @endif
            </figure>
        @endfor
    </div>
</article>
