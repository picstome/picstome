<article
    class="yir-slide yir-slide-work"
    data-yir-slide
    data-theme="{{ $slide['theme'] }}"
    data-duration="{{ $slide['duration'] }}"
    data-index="{{ $index }}"
    @if ($index === 0) data-active="true" aria-hidden="false" @else aria-hidden="true" @endif
>
    <p class="yir-eyebrow text-brand-sage/85 yir-anim">{{ $slide['eyebrow'] }}</p>

    <h2 class="yir-display yir-work-title yir-anim" style="--yir-delay: 110ms">
        {{ $slide['title_line1'] }}
        <span class="yir-serif">{{ $slide['title_line2'] }}</span>
    </h2>

    <div class="yir-work-tiles" data-count="{{ count($slide['stats']) }}">
        @foreach ($slide['stats'] as $i => $stat)
            <div class="yir-work-tile yir-anim" style="--yir-delay: {{ 330 + $i * 140 }}ms">
                <span class="yir-work-tile-index">{{ str_pad($i + 1, 2, '0', STR_PAD_LEFT) }}</span>
                <p class="yir-work-tile-label">{{ $stat['label'] }}</p>
                <p class="yir-work-tile-number" data-countup data-count="{{ $stat['count'] }}">
                    {{ $stat['formatted'] }}
                </p>
            </div>
        @endforeach
    </div>
</article>
