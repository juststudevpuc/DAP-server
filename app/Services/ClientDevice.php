<?php

namespace App\Services;

use Illuminate\Http\Request;

class ClientDevice
{
    public static function fromRequest(Request $request): array
    {
        $userAgent = $request->userAgent() ?? '';

        return [
            'ip_address' => $request->ip(),
            'user_agent' => $userAgent !== '' ? mb_substr($userAgent, 0, 4000) : null,
            'device_type' => self::deviceType($userAgent),
            'browser' => self::browser($userAgent),
            'operating_system' => self::operatingSystem($userAgent),
        ];
    }

    private static function deviceType(string $userAgent): string
    {
        if (preg_match('/iPad|Tablet|PlayBook|Silk/i', $userAgent)) {
            return 'tablet';
        }

        if (preg_match('/Mobile|Android|iPhone|iPod/i', $userAgent)) {
            return 'mobile';
        }

        return $userAgent === '' ? 'unknown' : 'desktop';
    }

    private static function browser(string $userAgent): string
    {
        foreach ([
            '/Edg(?:e|A|iOS)?\/[\d.]+/i' => 'Microsoft Edge',
            '/OPR\/[\d.]+/i' => 'Opera',
            '/Firefox\/[\d.]+/i' => 'Firefox',
            '/Chrome\/[\d.]+/i' => 'Chrome',
            '/Version\/[\d.]+.*Safari|Safari\//i' => 'Safari',
        ] as $pattern => $name) {
            if (preg_match($pattern, $userAgent)) {
                return $name;
            }
        }

        return $userAgent === '' ? 'Unknown' : 'Other';
    }

    private static function operatingSystem(string $userAgent): string
    {
        foreach ([
            '/Android/i' => 'Android',
            '/iPhone|iPad|iPod/i' => 'iOS',
            '/Windows/i' => 'Windows',
            '/Macintosh|Mac OS X/i' => 'macOS',
            '/Linux/i' => 'Linux',
        ] as $pattern => $name) {
            if (preg_match($pattern, $userAgent)) {
                return $name;
            }
        }

        return $userAgent === '' ? 'Unknown' : 'Other';
    }
}
