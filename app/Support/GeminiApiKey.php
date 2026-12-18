<?php

namespace App\Support;

use Illuminate\Http\Request;

class GeminiApiKey
{
    public const HEADER = 'X-Gemini-Api-Key';

    /**
     * Return the user-provided Gemini API key from the request header.
     * Never log, echo, or persist the returned value.
     */
    public static function getUserGeminiKey(Request $request): ?string
    {
        $apiKey = trim((string) $request->header(self::HEADER, ''));

        return $apiKey !== '' ? $apiKey : null;
    }

    /**
     * Return the server-configured fallback Gemini API key, if any.
     */
    public static function configured(): ?string
    {
        $apiKey = trim((string) config('services.gemini.api_key', ''));

        return $apiKey !== '' ? $apiKey : null;
    }
}
