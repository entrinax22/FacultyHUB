<?php

use App\Models\AiProviderConfig;
use App\Models\User;
use App\Services\AIGraderService;
use App\Services\GeminiRequest;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config()->set('auth.require_admin_2fa', false);
    config()->set('services.gemini.base_url', null);
    config()->set('services.gemini.key', '');
    AiProviderConfig::ensureDefaults();
    aiProvider('gemini')->update(['api_key' => 'saved-test-key-1234', 'selected_model' => 'gemini-3.1-flash-lite']);
    $this->actingAs(User::factory()->create(['role' => 'admin']));
});

function aiProvider(string $name): AiProviderConfig
{
    return AiProviderConfig::where('provider', $name)->firstOrFail();
}

function aiProviderUrl(string $name, string $action = ''): string
{
    return '/admin/ai-settings/providers/'.Crypt::encryptString((string) aiProvider($name)->id).$action;
}

test('each model family gets a thinking setting it accepts', function (string $model, array $expected) {
    expect(GeminiRequest::thinkingConfig($model))->toBe($expected);
})->with([
    ['gemini-2.5-pro', ['thinkingConfig' => ['thinkingBudget' => 128]]],
    ['gemini-2.5-flash', ['thinkingConfig' => ['thinkingBudget' => 0]]],
    ['gemini-3-flash-preview', ['thinkingConfig' => ['thinkingLevel' => 'minimal']]],
    ['gemini-3.1-flash-lite', ['thinkingConfig' => ['thinkingLevel' => 'minimal']]],
    ['gemini-3.5-flash-lite', ['thinkingConfig' => ['thinkingLevel' => 'minimal']]],
    ['gemini-3.6-flash', ['thinkingConfig' => ['thinkingLevel' => 'minimal']]],
    ['gemini-3.1-pro-preview', ['thinkingConfig' => ['thinkingLevel' => 'low']]],
    ['gemini-3.8-flash', ['thinkingConfig' => ['thinkingLevel' => 'low']]],
    ['gemini-4-argon', ['thinkingConfig' => ['thinkingLevel' => 'low']]],
    ['gemini-flash-latest', []],
]);

test('the status check and the grader send the same thinking setting', function () {
    aiProvider('gemini')->update(['selected_model' => 'gemini-2.5-pro']);
    Http::fake(['*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => '{"ok":true}']]]]]])]);

    $this->postJson(aiProviderUrl('gemini', '/check'))->assertJsonPath('data.provider.status', 'active');
    app(AIGraderService::class)->gradeEssay('t', 'i', 'r', 'e', 10);

    $sent = Http::recorded()->map(fn ($pair) => [$pair[0]->url(), $pair[0]['generationConfig']['thinkingConfig']]);
    expect($sent)->toHaveCount(2)
        ->and($sent[0])->toBe($sent[1]);
});

test('a refused model is not blamed on the API key', function () {
    Http::fake(['*' => Http::response(['error' => ['status' => 'INVALID_ARGUMENT', 'message' => 'Bad setting.']], 400)]);

    expect(app(AIGraderService::class)->gradeEssay('t', 'i', 'r', 'e', 10)['error'])
        ->toContain('selected model')->not->toContain('API key');
});

test('an invalid key is still reported as a key problem by the grader', function () {
    Http::fake(['*' => Http::response(['error' => ['details' => [['reason' => 'API_KEY_INVALID']]]], 400)]);

    expect(app(AIGraderService::class)->gradeEssay('t', 'i', 'r', 'e', 10)['error'])
        ->toContain('rejected the API key');
});

test('a provider the grader cannot call cannot be enabled', function () {
    $this->putJson(aiProviderUrl('openai', '/toggle'))->assertUnprocessable()->assertJsonPath('success', false);

    expect(aiProvider('gemini')->enabled)->toBeTrue()
        ->and(aiProvider('openai')->enabled)->toBeFalse();
});

test('an unsupported provider that is already enabled can still be disabled', function () {
    aiProvider('openai')->update(['enabled' => true]);

    $this->putJson(aiProviderUrl('openai', '/toggle'))->assertOk();
    expect(aiProvider('openai')->enabled)->toBeFalse();
});

test('settings load without any configured key', function () {
    aiProvider('gemini')->update(['api_key' => null]);
    config()->set('services.gemini.key', null);

    $this->getJson('/admin/ai-settings/data')->assertOk()->assertJsonPath('data.providers.0.has_api_key', false);
    expect(app(AIGraderService::class)->gradeEssay('t', 'i', 'r', 'e', 10)['error'])->toContain('not configured');
});

test('invalid settings return field errors', function () {
    $this->putJson('/admin/ai-settings', ['temperature' => 5])->assertJsonValidationErrors(['temperature', 'enabled']);
    $this->putJson(aiProviderUrl('gemini'), ['clear_api_key' => false, 'models' => '', 'selected_model' => 'x'])
        ->assertJsonValidationErrors(['models']);
});

test('a long provider error fits the status column', function () {
    Http::fake(['*' => Http::response(['error' => ['status' => 'PERMISSION_DENIED', 'message' => str_repeat('x', 400)]], 403)]);

    $message = $this->postJson(aiProviderUrl('gemini', '/check'))->assertOk()->json('data.provider.status_message');
    expect(mb_strlen($message))->toBeLessThanOrEqual(255);
});

test('changing the model clears the old status and keeping it does not', function () {
    aiProvider('gemini')->update(['status' => 'active']);
    $save = fn (string $model) => $this->putJson(aiProviderUrl('gemini'), [
        'api_key' => '', 'clear_api_key' => false, 'models' => $model, 'selected_model' => $model,
    ])->assertOk();

    $save('gemini-3.1-flash-lite')->assertJsonPath('data.provider.status', 'active');
    $save('gemini-3.6-flash')->assertJsonPath('data.provider.status', 'inactive');
});

test('removed models stay removed and retired ones are replaced', function () {
    aiProvider('gemini')->update(['models' => ['my-model'], 'selected_model' => 'my-model']);
    aiProvider('anthropic')->update(['models' => ['claude-3-5-haiku-latest'], 'selected_model' => 'claude-3-5-haiku-latest']);

    AiProviderConfig::ensureDefaults();

    expect(aiProvider('gemini')->models)->toBe(['my-model'])
        ->and(aiProvider('gemini')->selected_model)->toBe('my-model')
        ->and(aiProvider('anthropic')->models)->toBe(['claude-haiku-5-5', 'claude-sonnet-5-6'])
        ->and(aiProvider('anthropic')->selected_model)->toBe('claude-haiku-5-5');
});
