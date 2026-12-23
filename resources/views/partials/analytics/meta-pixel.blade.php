@php
    $metaPixel = app(\App\Services\MetaPixelService::class)->payload(request());
@endphp

{{-- The Meta Pixel only loads after marketing consent; no script or pixel ID is rendered before that. --}}
@if ($metaPixel !== null && $metaPixel['consent'] === true)
    <script>
        !function(f,b,e,v,n,t,s)
        {if(f.fbq)return;n=f.fbq=function(){n.callMethod?
        n.callMethod.apply(n,arguments):n.queue.push(arguments)};
        if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version='2.0';
        n.queue=[];t=b.createElement(e);t.async=!0;
        t.src=v;s=b.getElementsByTagName(e)[0];
        s.parentNode.insertBefore(t,s)}(window,document,'script',
        'https://connect.facebook.net/en_US/fbevents.js');
        fbq('init', @js($metaPixel['pixel_id']));
        fbq('track', 'PageView');

        @foreach ($metaPixel['events'] as $event)
            @php
                $eventParams = $event['params'] === [] ? (object) [] : $event['params'];
            @endphp
            @if ($event['event_id'] !== null)
                fbq('track', @js($event['name']), @js($eventParams), @js(['eventID' => $event['event_id']]));
            @else
                fbq('track', @js($event['name']), @js($eventParams));
            @endif
        @endforeach
    </script>
    <noscript>
        <img
            height="1"
            width="1"
            style="display: none"
            alt=""
            src="https://www.facebook.com/tr?id={{ $metaPixel['pixel_id'] }}&ev=PageView&noscript=1"
        />
    </noscript>
@endif
