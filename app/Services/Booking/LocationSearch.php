<?php

namespace App\Services\Booking;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Turns a place name into coordinates.
 *
 * Photon (OpenStreetMap) is free and needs no API key. It only accepts the
 * languages `default`, `de`, `en` and `fr`, so unsupported locales fall back
 * to `default` instead of sending `lang=es` (which Photon answers with a
 * validation object instead of features).
 */
class LocationSearch
{
    /**
     * Languages accepted by the Photon API.
     *
     * @var list<string>
     */
    private const SUPPORTED_LANGUAGES = ['default', 'de', 'en', 'fr'];

    /**
     * @return array<int, array{label: string, latitude: float, longitude: float}>
     */
    public function search(string $query): array
    {
        $query = trim($query);

        if (mb_strlen($query) < 3) {
            return [];
        }

        $language = $this->language();
        $key = 'geocode:v2:'.$language.':search:'.md5(mb_strtolower($query));

        $cached = Cache::get($key);

        if (is_array($cached)) {
            return $cached;
        }

        $response = Http::timeout(10)
            ->withHeaders(['User-Agent' => config('app.name').' booking location search'])
            ->get((string) config('bookings.geocoding_url'), [
                'q' => $query,
                'limit' => 5,
                'lang' => $language,
            ]);

        if (! $response->successful()) {
            Log::warning('Photon search failed', [
                'status' => $response->status(),
                'language' => $language,
                'query' => $query,
            ]);

            return [];
        }

        $payload = $response->json();

        if (! is_array($payload) || isset($payload['lang'])) {
            Log::warning('Photon search rejected the language', [
                'language' => $language,
                'query' => $query,
                'error' => $payload['lang'] ?? null,
            ]);

            return [];
        }

        $results = collect($payload['features'] ?? [])
            ->filter(fn (mixed $feature): bool => is_array($feature))
            ->map(fn (array $feature) => $this->fromFeature($feature))
            ->filter()
            ->values()
            ->all();

        // A valid empty result is cached briefly: the next search is likely a
        // typo or a different spelling, while a successful search is stable.
        Cache::put(
            $key,
            $results,
            $results === [] ? now()->addMinutes(5) : now()->addDay(),
        );

        return $results;
    }

    /**
     * Label of the place at some coordinates, used by "use my location".
     *
     * @return array{label: string, latitude: float, longitude: float}|null
     */
    public function reverse(float $latitude, float $longitude): ?array
    {
        $language = $this->language();
        $key = 'geocode:v2:'.$language.':reverse:'.md5($latitude.','.$longitude);

        $cached = Cache::get($key);

        if (is_array($cached)) {
            return $cached;
        }

        $response = Http::timeout(10)
            ->withHeaders(['User-Agent' => config('app.name').' booking location search'])
            ->get((string) config('bookings.geocoding_reverse_url'), [
                'lat' => $latitude,
                'lon' => $longitude,
                'lang' => $language,
            ]);

        if (! $response->successful()) {
            Log::warning('Photon reverse search failed', [
                'status' => $response->status(),
                'language' => $language,
            ]);

            return null;
        }

        $payload = $response->json();

        if (! is_array($payload) || isset($payload['lang'])) {
            Log::warning('Photon reverse search rejected the language', [
                'language' => $language,
                'error' => $payload['lang'] ?? null,
            ]);

            return null;
        }

        $feature = $payload['features'][0] ?? null;

        if (! is_array($feature)) {
            return null;
        }

        $result = $this->fromFeature($feature);

        if ($result !== null) {
            Cache::put($key, $result, now()->addDay());
        }

        return $result;
    }

    /**
     * Photon accepts only a small set of languages. Unsupported locales use
     * the default response so Spanish/Catalan users still get local names.
     */
    private function language(): string
    {
        $locale = strtolower(app()->getLocale());

        return in_array($locale, self::SUPPORTED_LANGUAGES, true) ? $locale : 'default';
    }

    /**
     * @param  array<string, mixed>  $feature
     * @return array{label: string, latitude: float, longitude: float}|null
     */
    private function fromFeature(array $feature): ?array
    {
        $coordinates = $feature['geometry']['coordinates'] ?? null;

        if (! is_array($coordinates) || count($coordinates) < 2) {
            return null;
        }

        $properties = $feature['properties'] ?? [];

        $label = collect([
            $properties['name'] ?? null,
            $properties['city'] ?? null,
            $properties['country'] ?? null,
        ])->filter()->unique()->implode(', ');

        if ($label === '') {
            return null;
        }

        return [
            'label' => $label,
            'latitude' => (float) $coordinates[1],
            'longitude' => (float) $coordinates[0],
        ];
    }
}
