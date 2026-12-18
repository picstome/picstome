<article
    class="yir-slide yir-slide-finale"
    data-yir-slide
    data-theme="{{ $slide['theme'] }}"
    data-duration="{{ $slide['duration'] }}"
    data-index="{{ $index }}"
    @if ($index === 0) data-active="true" aria-hidden="false" @else aria-hidden="true" @endif
>
    <div class="yir-finale-top">
        <img
            src="/app-logo.png"
            alt="Picstome"
            class="yir-brand-logo yir-anim"
            style="--yir-delay: 60ms"
        />
        <p class="yir-eyebrow text-right text-brand-green-deep/70 yir-anim" style="--yir-delay: 140ms">
            {{ $slide['eyebrow'] }}
        </p>
    </div>

    <div class="mt-[5.5cqw]">
        <p class="yir-number yir-finale-year yir-anim" style="--yir-delay: 180ms">
            {{ $slide['year'] }}
        </p>
        <p class="yir-serif yir-finale-serif yir-anim" style="--yir-delay: 320ms">
            {{ $slide['title_serif'] }}
        </p>
    </div>

    <div class="yir-finale-grid">
        @foreach ($slide['summary'] as $i => $item)
            <div class="yir-finale-item yir-anim" style="--yir-delay: {{ 480 + $i * 80 }}ms">
                <p class="yir-finale-label">{{ $item['label'] }}</p>
                @if ($item['count'] !== null)
                    <p class="yir-finale-value" data-countup data-count="{{ $item['count'] }}">
                        {{ $item['value'] }}
                    </p>
                @else
                    <p class="yir-finale-value yir-finale-value-text">{{ $item['value'] }}</p>
                @endif
            </div>
        @endforeach
    </div>

    <p class="yir-serif yir-finale-thanks yir-anim" style="--yir-delay: {{ 560 + count($slide['summary']) * 80 }}ms">
        {{ $slide['thank_you'] }}
    </p>

    @if (! empty($slide['note']))
        <p class="yir-serif yir-finale-note yir-anim" style="--yir-delay: {{ 640 + count($slide['summary']) * 80 }}ms">
            {{ $slide['note'] }}
        </p>
    @endif

    <div class="yir-finale-footer">
        <div class="yir-rule yir-anim" style="--yir-delay: 1000ms"></div>
        <div class="yir-finale-footer-row">
            <div class="min-w-0 yir-anim" style="--yir-delay: 1060ms">
                <p class="yir-finale-name">{{ $slide['name'] }}</p>
                <p class="yir-finale-studio">{{ $slide['studio'] }}</p>
                <p class="yir-finale-member">
                    {{ $slide['member_since'] }} · {{ $slide['days_together'] }}
                </p>
            </div>
            <p class="yir-finale-tagline yir-anim" style="--yir-delay: 1120ms">
                {{ $slide['tagline'] }}
            </p>
        </div>
    </div>
</article>
