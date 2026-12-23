<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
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

    /** API path that generates content with the given model. */
    public static function generatePath(string $model): string
    {
        return 'v1beta/models/'.rawurlencode($model).':generateContent';
    }

    /**
     * The least thinking each model family accepts, as the thinkingConfig
     * part of generationConfig. An unsupported value makes Google refuse the
     * whole request, so unknown models get no setting and use their default.
     *
     * @see https://ai.google.dev/gemini-api/docs/generate-content/thinking
     */
    public static function thinkingConfig(string $model): array
    {
        $config = match (true) {
            str_starts_with($model, 'gemini-2.5-pro') => ['thinkingBudget' => 128],
            str_starts_with($model, 'gemini-2.5-flash') => ['thinkingBudget' => 0],
            preg_match('/^gemini-3(\.[156])?-flash/', $model) === 1 => ['thinkingLevel' => 'minimal'],
            preg_match('/^gemini-([3-9]|\d{2,})[.-]/', $model) === 1 => ['thinkingLevel' => 'low'],
            default => null,
        };

        return $config === null ? [] : ['thinkingConfig' => $config];
    }

    /** True when Google's reply says the key itself is the problem. */
    public static function rejectedKey(Response $response): bool
    {
        $reasons = collect($response->json('error.details') ?? [])->pluck('reason');

        return in_array($response->status(), [401, 403], true)
            || $reasons->intersect(['API_KEY_INVALID', 'API_KEY_EXPIRED'])->isNotEmpty();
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
