<?php

namespace App\Services;

use App\Models\Team;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Builds the Meta Pixel payload and consent cookie for the acquisition funnel.
 *
 * The pixel is intentionally scoped to registration, email verification and
 * checkout screens (plus the one-time landing after verification). Current
 * customers working in their galleries never load it and never see a consent
 * banner. Events contain no personal data and no advanced matching is used.
 */
class MetaPixelService
{
    private const PAYLOAD_ATTRIBUTE = 'analytics.meta_pixel.payload';

    private const PURCHASE_ATTRIBUTE = 'analytics.meta_pixel.purchase';

    public function __construct(private readonly AnalyticsService $analytics) {}

    public function pixelId(): ?string
    {
        $id = trim((string) config('analytics.meta.pixel_id'));

        return $id !== '' ? $id : null;
    }

    /**
     * Remember the verified Stripe purchase for the current request.
     *
     * The team marker is only written when the payload is built, so accepting
     * the consent banner on the same success screen can still report it.
     *
     * @param  array<string, mixed>  $purchase
     */
    public function rememberPurchase(?Team $team, array $purchase, Request $request): void
    {
        if (! $team || empty($purchase['transaction_id'])) {
            return;
        }

        $request->attributes->set(self::PURCHASE_ATTRIBUTE, [
            'team_id' => $team->getKey(),
            'value' => (float) ($purchase['value'] ?? 0),
            'currency' => strtoupper((string) ($purchase['currency'] ?? 'EUR')),
            'transaction_id' => (string) $purchase['transaction_id'],
        ]);
    }

    /**
     * Payload consumed by the head script and the consent banner.
     *
     * Cached per request because both partials are rendered in the same layout.
     * Pending events are consumed only once the visitor has a stored choice:
     * accepting on the reload fires them, rejecting discards them forever.
     *
     * @return array{
     *     pixel_id: string,
     *     consent: bool|null,
     *     needs_consent: bool,
     *     events: list<array{name: string, params: array<string, mixed>, event_id: string|null}>
     * }|null
     */
    public function payload(Request $request): ?array
    {
        if ($request->attributes->has(self::PAYLOAD_ATTRIBUTE)) {
            return $request->attributes->get(self::PAYLOAD_ATTRIBUTE);
        }

        $payload = $this->buildPayload($request);

        $request->attributes->set(self::PAYLOAD_ATTRIBUTE, $payload);

        return $payload;
    }

    /**
     * Store the visitor's marketing choice in the shared ps_consent cookie,
     * preserving any analytics preference written by WordPress.
     */
    public function consentCookie(Request $request, bool $accepted): Cookie
    {
        $consent = $this->analytics->consent($request);
        $consent['ads'] = $accepted;
        $consent['ts'] = now()->getTimestampMs();

        return cookie(
            (string) config('analytics.consent_cookie'),
            json_encode($consent, JSON_THROW_ON_ERROR),
            60 * 24 * 180,
            '/',
            $this->consentCookieDomain($request),
            app()->environment('production') || $request->isSecure(),
            false,
            false,
            'lax',
        );
    }

    private function consentCookieDomain(Request $request): ?string
    {
        $configured = trim((string) config('analytics.consent_cookie_domain'));
        $base = ltrim($configured, '.');

        if ($configured === '' || $base === '') {
            return null;
        }

        $host = strtolower($request->getHost());

        return $host === $base || str_ends_with($host, '.'.$base)
            ? $configured
            : null;
    }

    /**
     * @return array{
     *     pixel_id: string,
     *     consent: bool|null,
     *     needs_consent: bool,
     *     events: list<array{name: string, params: array<string, mixed>, event_id: string|null}>
     * }|null
     */
    private function buildPayload(Request $request): ?array
    {
        $pixelId = $this->pixelId();

        if (! $this->analytics->enabled() || $pixelId === null) {
            return null;
        }

        $user = $request->user();
        $registrationPending = $user !== null
            && $user->meta_registration_pending_at !== null
            && $user->meta_registration_completed_at === null;

        $purchase = $request->attributes->get(self::PURCHASE_ATTRIBUTE);
        $team = null;
        $purchasePending = false;

        if (is_array($purchase) && isset($purchase['team_id'])) {
            $team = Team::query()->find($purchase['team_id']);
            $purchasePending = $team !== null && $team->meta_purchase_tracked_at === null;
        }

        $eligible = $request->routeIs('register', 'verification.notice', 'subscribe')
            || $registrationPending
            || $purchasePending;

        if (! $eligible) {
            return null;
        }

        $consent = $this->analytics->marketingConsent($request);
        $events = [];

        if ($consent !== null) {
            if ($registrationPending) {
                if ($consent) {
                    $events[] = [
                        'name' => 'CompleteRegistration',
                        'params' => [],
                        'event_id' => null,
                    ];
                }

                $user->forceFill(['meta_registration_completed_at' => now()])->saveQuietly();
            }

            if ($purchasePending && $team !== null) {
                if ($consent) {
                    $events[] = [
                        'name' => 'Purchase',
                        'params' => [
                            'value' => $purchase['value'],
                            'currency' => $purchase['currency'],
                        ],
                        'event_id' => $purchase['transaction_id'],
                    ];
                }

                $team->forceFill(['meta_purchase_tracked_at' => now()])->saveQuietly();
            }
        }

        return [
            'pixel_id' => $pixelId,
            'consent' => $consent,
            'needs_consent' => $consent === null,
            'events' => $events,
        ];
    }
}
