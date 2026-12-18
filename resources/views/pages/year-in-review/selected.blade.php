@php
    $length = mb_strlen($slide['formatted']);
    $numberSize = match (true) {
        $length <= 2 => 28,
        $length <= 3 => 24,
        $length <= 4 => 20,
        $length <= 6 => 16,
        default => 12.5,
    };
@endphp

<article
    class="yir-slide yir-slide-selected"
    data-yir-slide
    data-theme="{{ $slide['theme'] }}"
    data-duration="{{ $slide['duration'] }}"
    data-index="{{ $index }}"
    @if ($index === 0) data-active="true" aria-hidden="false" @else aria-hidden="true" @endif
>
    <div class="yir-heart-glow" aria-hidden="true"></div>

    <svg
        class="yir-heart yir-anim"
        viewBox="0 0 24 24"
        fill="currentColor"
        aria-hidden="true"
        style="--yir-delay: 120ms"
    >
        <path d="M21 8.25c0-2.485-2.099-4.5-4.688-4.5-1.935 0-3.597 1.126-4.312 2.733-.715-1.607-2.377-2.733-4.313-2.733C5.1 3.75 3 5.765 3 8.25c0 7.22 9 12 9 12s9-4.78 9-12Z" />
    </svg>

    <p class="yir-eyebrow text-brand-coral yir-anim">{{ $slide['eyebrow'] }}</p>

    <div class="yir-selected-head">
        <p
            class="yir-number yir-selected-number yir-anim"
            data-countup
            data-count="{{ $slide['count'] }}"
            style="--yir-number-size: {{ $numberSize }}cqw; --yir-delay: 180ms"
        >{{ $slide['formatted'] }}</p>

        <p class="yir-serif yir-selected-unit yir-anim" style="--yir-delay: 320ms">
            {{ $slide['unit'] }}
        </p>
    </div>

    <p class="yir-selected-body yir-anim" style="--yir-delay: 460ms">
        {{ $slide['body'] }}
    </p>

    <div class="yir-fav-collage" aria-hidden="true">
        @php
            $favoritePhotos = $slide['photos'];
        @endphp

        @if (count($favoritePhotos) >= 2)
            @foreach (array_slice($favoritePhotos, 0, 2) as $i => $photoUrl)
                <figure
                    class="yir-photo-card yir-fav-card-{{ $i + 1 }} yir-anim"
                    style="--yir-delay: {{ 660 + $i * 160 }}ms; --rot: {{ $i === 0 ? -7 : 6 }}deg;"
                >
                    <img
                        src="{{ $photoUrl }}"
                        alt=""
                        loading="eager"
                        decoding="async"
                        draggable="false"
                    />
                </figure>
            @endforeach
        @elseif (count($favoritePhotos) === 1)
            <figure
                class="yir-photo-card yir-fav-card-single yir-anim"
                style="--yir-delay: 680ms; --rot: -3deg;"
            >
                <img
                    src="{{ $favoritePhotos[0] }}"
                    alt=""
                    loading="eager"
                    decoding="async"
                    draggable="false"
                />
            </figure>
        @else
            <figure
                class="yir-photo-card yir-fav-card-single yir-anim"
                style="--yir-delay: 680ms; --rot: -3deg;"
            >
                <span class="yir-fav-placeholder-heart">
                    <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                        <path d="M21 8.25c0-2.485-2.099-4.5-4.688-4.5-1.935 0-3.597 1.126-4.312 2.733-.715-1.607-2.377-2.733-4.313-2.733C5.1 3.75 3 5.765 3 8.25c0 7.22 9 12 9 12s9-4.78 9-12Z" />
                    </svg>
                </span>
            </figure>
        @endif
    </div>
</article>
