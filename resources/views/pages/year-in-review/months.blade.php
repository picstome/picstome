<article
    class="yir-slide yir-slide-months"
    data-yir-slide
    data-theme="{{ $slide['theme'] }}"
    data-duration="{{ $slide['duration'] }}"
    data-index="{{ $index }}"
    @if ($index === 0) data-active="true" aria-hidden="false" @else aria-hidden="true" @endif
>
    <p class="yir-eyebrow text-brand-sage/85 yir-anim">{{ $slide['eyebrow'] }}</p>

    <h2 class="yir-display yir-months-title yir-anim" style="--yir-delay: 120ms">
        {{ $slide['title_line1'] }}
        <span class="yir-serif">{{ $slide['title_line2'] }}</span>
    </h2>

    <p class="yir-serif yir-months-month yir-anim" style="--yir-delay: 260ms">
        {{ $slide['month_name'] }}
    </p>

    <p class="yir-months-foot yir-anim" style="--yir-delay: 380ms">
        {{ $slide['footnote'] }}
    </p>

    <div class="yir-bars-wrap">
        <div class="yir-bars" role="img" aria-label="{{ $slide['footnote'] }}">
            @foreach ($slide['months'] as $monthIndex => $month)
                @php
                    $isTop = (int) $month['number'] === (int) $slide['top_month'];
                @endphp

                <div class="yir-bar-col">
                    <div class="yir-bar-track">
                        <div
                            @class([
                                'yir-bar',
                                'yir-bar-top' => $isTop,
                                'yir-bar-zero' => (int) $month['count'] === 0,
                            ])
                            style="height: {{ (int) $month['percent'] }}%; --i: {{ $monthIndex }};"
                        ></div>
                    </div>
                    <span @class(['yir-bar-label', 'yir-bar-label-top' => $isTop])>
                        {{ $month['short'] }}
                    </span>
                </div>
            @endforeach
        </div>
    </div>
</article>
