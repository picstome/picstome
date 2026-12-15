<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Nightwatch\Facades\Nightwatch;

/**
 * Livewire update requests fire on nearly every UI interaction. Sample them
 * sparsely so they do not consume the Nightwatch event quota; exceptions stay
 * sampled at the configured exception rate.
 */
class SampleNoisyNightwatchRequests
{
    public function handle(Request $request, Closure $next): mixed
    {
        if ($request->routeIs('*livewire.update')) {
            Nightwatch::sample(rate: 0.05);
        }

        return $next($request);
    }
}
