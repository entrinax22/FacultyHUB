<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * Builds Gemini API requests. By default they go straight to Google. When
 * GEMINI_BASE_URL points at the relay (servers whose location Google does
 * not support), the shared relay secret is sent with each request.
 */
class GeminiRequest
{
    public const GOOGLE_BASE_URL = 'https://generativelanguage.googleapis.com';

    /** Full URL for an API path such as "v1beta/models/x:generateContent". */
    public static function url(string $path): string
    {
        return self::baseUrl().'/'.ltrim($path, '/');
    }

    public static function client(string $apiKey, int $timeoutSeconds): PendingRequest
    {
        $headers = ['x-goog-api-key' => $apiKey];
        $secret = trim((string) config('services.gemini.relay_secret'));

        if (self::usesRelay() && $secret !== '') {
            $headers['X-Relay-Secret'] = $secret;
        }

        return Http::timeout($timeoutSeconds)->withHeaders($headers);
    }

    public static function usesRelay(): bool
    {
        return self::baseUrl() !== self::GOOGLE_BASE_URL;
    }

    private static function baseUrl(): string
    {
        $configured = rtrim((string) config('services.gemini.base_url'), '/');

        return $configured !== '' ? $configured : self::GOOGLE_BASE_URL;
    }
}
