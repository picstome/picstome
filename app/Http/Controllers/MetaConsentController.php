<?php

namespace App\Http\Controllers;

use App\Services\MetaPixelService;
use App\Support\SafeRedirect;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Stores the Meta marketing cookie choice on the shared .picstome.com cookie
 * so the funnel screens can reload with the pixel enabled or suppressed.
 */
class MetaConsentController extends Controller
{
    public function __invoke(Request $request, MetaPixelService $metaPixel): RedirectResponse
    {
        $choice = (string) $request->input('choice');
        $accepted = $choice === 'accepted' || ($choice === '' && $request->boolean('accepted'));

        $redirect = SafeRedirect::sanitize($request->string('redirect')->toString())
            ?? route('home', absolute: false);

        return redirect($redirect)
            ->withCookie($metaPixel->consentCookie($request, $accepted));
    }
}
