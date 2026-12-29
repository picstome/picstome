<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Blocks the face scan/cluster API while the Gallery People feature is hidden
 * from the current user (for example during the admin-only rollout).
 */
class EnsureGalleryPeopleFeature
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()?->canSeePeopleFeature()) {
            abort(403, 'Unauthorized.');
        }

        return $next($request);
    }
}
