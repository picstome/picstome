{{--
    The subscription page serves two audiences: guests see the public pricing
    page in the guest layout; authenticated users see the same plans inside the
    app shell. Keep both paths here so the URL stays /subscribe.
--}}
@if (auth()->check())
    @include('layouts.app', ['slot' => $slot])
@else
    @include('layouts.guest', ['slot' => $slot])
@endif
