<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Desk;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Modules\Core\Models\City;
use Throwable;

/**
 * The weather now in a city, for the clock and weather card (hr-glance),
 * ported from hc-hr's WeatherFeed. Open-Meteo (free, no key) first, MET
 * Norway when it does not answer; at most one answer per city every
 * CacheMinutes, asked by the server only. The only thing sent is the city's
 * coordinates, never anything about the person. Both failing is null, and
 * the card says so quietly. Both ask to be credited where their data is shown.
 */
final class WeatherFeed
{
    public const int CacheMinutes = 30;

    public const int TimeoutSeconds = 3;

    /**
     * A host that cannot be reached usually refuses at once; this caps one that hangs instead.
     */
    public const int ConnectTimeoutSeconds = 2;

    /**
     * How long a failure of both sources is remembered before they are asked again.
     */
    public const int FailureCacheMinutes = 10;

    /**
     * Whose weather a viewer with no work city sees: Damascus, the national office's.
     */
    public const string FallbackPlace = 'DMS';

    /**
     * City slug => [latitude, longitude]. The national office (SYR) is Damascus.
     *
     * @var array<string, array{0: float, 1: float}>
     */
    public const array Places = [
        'SYR' => [33.5138, 36.2765],
        'DMS' => [33.5138, 36.2765],
        'ALP' => [36.2021, 37.1343],
        'HMS' => [34.7324, 36.7137],
        'LAT' => [35.5317, 35.7914],
        'TAR' => [34.8890, 35.8866],
        'HAM' => [35.1318, 36.7578],
        'DAR' => [32.6189, 36.1021],
        'SWD' => [32.7090, 36.5695],
        'QNT' => [33.1255, 35.8243],
    ];

    /**
     * @return array{temp: int, kind: string, day: bool, source: string}|null kind: clear | partly | cloudy | fog | drizzle | rain | snow | storm; source: open-meteo | met-norway
     */
    public function now(?City $city): ?array
    {
        return $this->at((string) $city?->slug);
    }

    /**
     * The weather now at one of Places by its slug, as now() gives it; null for a slug not in Places.
     *
     * @return array{temp: int, kind: string, day: bool, source: string}|null
     */
    public function at(string $slug): ?array
    {
        $slug = strtoupper(trim($slug));
        $place = self::Places[$slug] ?? null;

        if ($place === null) {
            return null;
        }

        $key = 'desk.weather.'.$slug;
        $cached = Cache::get($key);

        if (is_array($cached) && isset($cached['source'], $cached['kind']) && is_int($cached['temp'] ?? null)) {
            return ['temp' => $cached['temp'], 'kind' => (string) $cached['kind'], 'day' => (bool) ($cached['day'] ?? true), 'source' => (string) $cached['source']];
        }

        // Both sources failed a moment ago: no dashboard in the city waits out both timeouts again.
        if (is_array($cached) && ($cached['failed'] ?? false)) {
            return null;
        }

        $weather = $this->openMeteo($place) ?? $this->metNorway($place);

        Cache::put(
            $key,
            $weather ?? ['failed' => true],
            now()->addMinutes($weather !== null ? self::CacheMinutes : self::FailureCacheMinutes),
        );

        return $weather;
    }

    /**
     * MET Norway's symbol code ("partlycloudy_day", "lightrainshowers_night", …) as one of the eight kinds.
     */
    public static function kindOfSymbol(string $symbol): string
    {
        $name = (string) preg_replace('/_(day|night|polartwilight)$/', '', $symbol);

        return match (true) {
            $name === 'clearsky' => 'clear',
            $name === 'fair' || $name === 'partlycloudy' => 'partly',
            $name === 'fog' => 'fog',
            str_contains($name, 'thunder') => 'storm',
            str_contains($name, 'snow') || str_contains($name, 'sleet') => 'snow',
            str_starts_with($name, 'light') && str_contains($name, 'rain') => 'drizzle',
            str_contains($name, 'rain') => 'rain',
            default => 'cloudy',
        };
    }

    /**
     * The WMO weather code (Open-Meteo's weather_code) as one of eight kinds.
     */
    public static function kind(int $code): string
    {
        return match (true) {
            $code === 0 => 'clear',
            $code <= 2 => 'partly',
            $code === 3 => 'cloudy',
            $code === 45 || $code === 48 => 'fog',
            $code >= 51 && $code <= 57 => 'drizzle',
            ($code >= 61 && $code <= 67) || ($code >= 80 && $code <= 82) => 'rain',
            ($code >= 71 && $code <= 77) || $code === 85 || $code === 86 => 'snow',
            $code >= 95 => 'storm',
            default => 'cloudy',
        };
    }

    /**
     * @param  array{0: float, 1: float}  $place
     * @return array{temp: int, kind: string, day: bool, source: string}|null
     */
    private function openMeteo(array $place): ?array
    {
        try {
            $current = Http::timeout(self::TimeoutSeconds)->connectTimeout(self::ConnectTimeoutSeconds)
                ->get('https://api.open-meteo.com/v1/forecast', [
                    'latitude' => $place[0],
                    'longitude' => $place[1],
                    'current' => 'temperature_2m,weather_code,is_day',
                    'timezone' => 'Asia/Damascus',
                ])
                ->throw()
                ->json('current');
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        if (! is_array($current) || ! is_numeric($current['temperature_2m'] ?? null) || ! is_numeric($current['weather_code'] ?? null)) {
            return null;
        }

        return [
            'temp' => (int) round((float) $current['temperature_2m']),
            'kind' => self::kind((int) $current['weather_code']),
            'day' => (bool) ($current['is_day'] ?? true),
            'source' => 'open-meteo',
        ];
    }

    /**
     * MET Norway's Locationforecast (compact). Its terms ask every caller to
     * name itself in the User-Agent and for coordinates of at most four decimals.
     *
     * @param  array{0: float, 1: float}  $place
     * @return array{temp: int, kind: string, day: bool, source: string}|null
     */
    private function metNorway(array $place): ?array
    {
        try {
            $now = Http::timeout(self::TimeoutSeconds)->connectTimeout(self::ConnectTimeoutSeconds)
                ->withUserAgent('HopeHub/1.0 (+'.config('app.url').')')
                ->get('https://api.met.no/weatherapi/locationforecast/2.0/compact', [
                    'lat' => round($place[0], 4),
                    'lon' => round($place[1], 4),
                ])
                ->throw()
                ->json('properties.timeseries.0.data');
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        $temp = $now['instant']['details']['air_temperature'] ?? null;
        $symbol = $now['next_1_hours']['summary']['symbol_code'] ?? $now['next_6_hours']['summary']['symbol_code'] ?? null;

        if (! is_numeric($temp) || ! is_string($symbol)) {
            return null;
        }

        return [
            'temp' => (int) round((float) $temp),
            'kind' => self::kindOfSymbol($symbol),
            'day' => ! str_ends_with($symbol, '_night'),
            'source' => 'met-norway',
        ];
    }
}
