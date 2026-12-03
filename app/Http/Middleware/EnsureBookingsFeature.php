<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gate the booking tool behind the kill switch.
 *
 * When bookings are disabled, everyone is sent to the unavailable page.
 */
class EnsureBookingsFeature
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()?->canSeeBookingsFeature()) {
            return redirect()->route('bookings.coming-soon');
        }

        return $next($request);
    }
}
