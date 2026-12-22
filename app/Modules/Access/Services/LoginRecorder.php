<?php

namespace App\Modules\Access\Services;

use App\Models\User;
use App\Modules\Access\Models\LoginEvent;
use Illuminate\Http\Request;

/**
 * Records sign-ins with the device they came from: IP address, browser,
 * system and kind of device read from the user agent, and the place when
 * the request carries one (Cloudflare's visitor headers).
 */
class LoginRecorder
{
    public function record(Request $request, string $event, ?User $user = null, ?string $email = null): LoginEvent
    {
        $agent = (string) $request->userAgent();

        return LoginEvent::create([
            'user_id' => $user?->id,
            'email' => $email ?? $user?->email,
            'event' => $event,
            'ip_address' => $request->ip(),
            'user_agent' => $agent === '' ? null : mb_substr($agent, 0, 1000),
            ...$this->device($agent),
            ...$this->place($request),
        ]);
    }

    /**
     * @return array{browser: ?string, platform: ?string, device_type: ?string}
     */
    public function device(string $agent): array
    {
        if ($agent === '') {
            return ['browser' => null, 'platform' => null, 'device_type' => null];
        }

        // Order matters: Edge and Opera also say Chrome, Chrome also says Safari.
        $browsers = [
            'Edge' => '/Edg(?:e|A|iOS)?\/([\d.]+)/', 'Opera' => '/(?:OPR|Opera)\/([\d.]+)/',
            'Samsung Internet' => '/SamsungBrowser\/([\d.]+)/', 'Firefox' => '/(?:Firefox|FxiOS)\/([\d.]+)/',
            'Chrome' => '/(?:Chrome|CriOS)\/([\d.]+)/', 'Safari' => '/Version\/([\d.]+).*Safari/',
        ];
        $browser = null;
        foreach ($browsers as $name => $pattern) {
            if (preg_match($pattern, $agent, $match)) {
                $browser = $name.' '.explode('.', $match[1])[0];
                break;
            }
        }

        $platform = match (true) {
            (bool) preg_match('/Android ([\d.]+)/', $agent, $m) => 'Android '.$m[1],
            (bool) preg_match('/(?:iPhone|iPad|iPod).*OS ([\d_]+)/', $agent, $m) => 'iOS '.str_replace('_', '.', $m[1]),
            str_contains($agent, 'Windows NT 10.0') => 'Windows 10/11',
            str_contains($agent, 'Windows') => 'Windows',
            str_contains($agent, 'Mac OS X') => 'macOS',
            str_contains($agent, 'CrOS') => 'ChromeOS',
            str_contains($agent, 'Linux') => 'Linux',
            default => null,
        };

        $deviceType = match (true) {
            (bool) preg_match('/iPad|Tablet|(Android(?!.*Mobile))/i', $agent) => 'tablet',
            (bool) preg_match('/Mobi|iPhone|iPod|Android/i', $agent) => 'mobile',
            (bool) preg_match('/bot|crawl|spider|curl|wget|python|postman/i', $agent) => 'other',
            default => 'desktop',
        };

        return ['browser' => $browser, 'platform' => $platform, 'device_type' => $deviceType];
    }

    /**
     * @return array{country: ?string, city: ?string, latitude: ?float, longitude: ?float, location_source: ?string}
     */
    private function place(Request $request): array
    {
        $country = $request->header('CF-IPCountry');

        if ($country === null || in_array($country, ['XX', 'T1'], true)) {
            return ['country' => null, 'city' => null, 'latitude' => null, 'longitude' => null, 'location_source' => null];
        }

        $latitude = $request->header('CF-IPLatitude');
        $longitude = $request->header('CF-IPLongitude');

        return [
            'country' => mb_substr($country, 0, 100),
            'city' => $request->header('CF-IPCity') ? mb_substr((string) $request->header('CF-IPCity'), 0, 100) : null,
            'latitude' => is_numeric($latitude) ? (float) $latitude : null,
            'longitude' => is_numeric($longitude) ? (float) $longitude : null,
            'location_source' => 'ip',
        ];
    }
}
