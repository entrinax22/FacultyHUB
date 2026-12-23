<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AiProviderConfig extends Model
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_INACTIVE = 'inactive';
    public const STATUS_EXHAUSTED = 'exhausted';

    /** Providers the grader can call. Others can only store credentials. */
    public const CONNECTED_PROVIDERS = ['gemini'];

    /** Models their provider has shut down; removed from saved lists. */
    private const RETIRED_MODELS = [
        'gemini-2.0-flash',
        'claude-3-5-haiku-latest',
        'claude-3-5-sonnet-latest',
    ];

    protected $fillable = [
        'name',
        'provider',
        'api_key',
        'models',
        'selected_model',
        'enabled',
        'status',
        'status_message',
        'status_checked_at',
        'quota_exhausted_at',
    ];

    protected $hidden = ['api_key'];

    protected $casts = [
        'api_key' => 'encrypted',
        'models' => 'array',
        'enabled' => 'boolean',
        'status_checked_at' => 'datetime',
        'quota_exhausted_at' => 'datetime',
    ];

    public static function defaultProviders(): array
    {
        return [
            [
                'name' => 'Google Gemini',
                'provider' => 'gemini',
                'models' => ['gemini-3-flash-preview', 'gemini-3.1-flash-lite', 'gemini-3.5-flash-lite', 'gemini-3.6-flash'],
                'selected_model' => config('services.gemini.model', 'gemini-3-flash-preview'),
            ],
            [
                'name' => 'OpenAI',
                'provider' => 'openai',
                'models' => ['gpt-4.1-mini', 'gpt-4.1', 'gpt-5-mini'],
                'selected_model' => 'gpt-4.1-mini',
            ],
            [
                'name' => 'Anthropic Claude',
                'provider' => 'anthropic',
                'models' => ['claude-haiku-5-5', 'claude-sonnet-5-6'],
                'selected_model' => 'claude-haiku-5-5',
            ],
        ];
    }

    public static function ensureDefaults(): void
    {
        foreach (self::defaultProviders() as $provider) {
            $config = static::query()->firstOrCreate(
                ['provider' => $provider['provider']],
                array_merge($provider, [
                    'enabled' => $provider['provider'] === 'gemini',
                    'status' => self::STATUS_INACTIVE,
                ])
            );

            // Saved lists belong to the admin: only retired models are taken
            // out, and removed defaults are not added back.
            $saved = $config->models ?? [];
            $models = array_values(array_diff($saved, self::RETIRED_MODELS)) ?: $provider['models'];

            $updates = [];

            if (in_array($config->selected_model, self::RETIRED_MODELS, true)) {
                $updates['selected_model'] = $models[0];
                $updates['status'] = self::STATUS_INACTIVE;
                $updates['status_message'] = 'The previous model was retired. Run a status check.';
            }

            if ($models !== $saved) {
                $updates['models'] = $models;
            }

            if ($updates !== []) {
                $config->update($updates);
            }
        }
    }

    public static function active(): ?self
    {
        self::ensureDefaults();

        return static::query()
            ->where('enabled', true)
            ->where('status', self::STATUS_ACTIVE)
            ->first()
            ?? static::query()->where('enabled', true)->first();
    }

    public function isConnected(): bool
    {
        return in_array($this->provider, self::CONNECTED_PROVIDERS, true);
    }

    public function hasStoredOrEnvKey(): bool
    {
        return filled($this->api_key) || filled($this->envApiKey());
    }

    /** Last four characters of the key in use, or null without a key. */
    public function apiKeyHint(): ?string
    {
        $key = $this->resolvedApiKey();

        return strlen($key) >= 12 ? substr($key, -4) : null;
    }

    /** Where the key in use comes from: 'saved', 'environment', or null. */
    public function apiKeySource(): ?string
    {
        return match (true) {
            filled($this->api_key) => 'saved',
            filled($this->envApiKey()) => 'environment',
            default => null,
        };
    }

    public function resolvedApiKey(): string
    {
        return trim($this->api_key ?: $this->envApiKey());
    }

    private function envApiKey(): string
    {
        return match ($this->provider) {
            'gemini' => (string) config('services.gemini.key'),
            default => '',
        };
    }
}
