<?php

use App\Models\AiProviderConfig;
use App\Models\User;
use App\Services\AIGraderService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;

/*
 * The Gemini key is sent in the x-goog-api-key header Google documents (never
 * in the URL, so it cannot reach logs), and a failed status check shows
 * Google's own reason so production failures can be diagnosed.
 */

function geminiProvider(string $key = 'saved-auth-key'): AiProviderConfig
{
    AiProviderConfig::ensureDefaults();
    $provider = AiProviderConfig::where('provider', 'gemini')->firstOrFail();
    $provider->update(['api_key' => $key, 'enabled' => true, 'selected_model' => 'gemini-3.1-flash-lite']);

    return $provider;
}

function checkGeminiStatus(AiProviderConfig $provider)
{
    config()->set('auth.require_admin_2fa', false);

    return test()->actingAs(User::factory()->create(['role' => 'admin']))
        ->postJson('/admin/ai-settings/providers/'.Crypt::encryptString((string) $provider->id).'/check');
}

function sentKeyInHeaderOnly(Request $request, string $key): bool
{
    return $request->header('x-goog-api-key') === [$key]
        && ! str_contains($request->url(), 'key=');
}

test('the status check sends the key in the header and reports an active key', function () {
    $provider = geminiProvider();
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['name' => 'models/gemini-3.1-flash-lite'])]);

    checkGeminiStatus($provider)->assertOk()->assertJsonPath('data.provider.status', 'active');

    Http::assertSent(fn (Request $request) => sentKeyInHeaderOnly($request, 'saved-auth-key')
        && str_ends_with($request->url(), '/v1beta/models/gemini-3.1-flash-lite:generateContent'));
});

test('a rejected key is reported as a key problem without echoing the key', function () {
    $provider = geminiProvider();
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['error' => [
        'code' => 400, 'status' => 'INVALID_ARGUMENT', 'message' => 'API key not valid. Please pass a valid API key.',
        'details' => [['reason' => 'API_KEY_INVALID']],
    ]], 400)]);

    $message = checkGeminiStatus($provider)->assertOk()->json('data.provider.status_message');

    expect($message)->toContain('Gemini rejected the API key')
        ->toContain('API_KEY_INVALID')
        ->toContain('Google says: API key not valid.')
        ->not->toContain('saved-auth-key')
        ->and($provider->fresh()->status)->toBe('inactive');
});

test('a location refusal shows the reason from Google instead of blaming the key', function () {
    $provider = geminiProvider();
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['error' => [
        'code' => 400, 'status' => 'FAILED_PRECONDITION', 'message' => 'User location is not supported for the API use.',
    ]], 400)]);

    expect(checkGeminiStatus($provider)->json('data.provider.status_message'))
        ->toBe('Gemini refused the request. (HTTP 400, FAILED_PRECONDITION) Google says: User location is not supported for the API use.');
});

test('an unknown model is reported as a model problem', function () {
    $provider = geminiProvider();
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['error' => ['code' => 404]], 404)]);

    expect(checkGeminiStatus($provider)->json('data.provider.status_message'))
        ->toContain('selected model was not found');
});

test('AI grading sends the key in the header', function () {
    geminiProvider('grading-auth-key');
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['candidates' => [
        ['content' => ['parts' => [['text' => json_encode(['score' => 8, 'overall_comment' => 'Good.', 'criterion_feedback' => []])]]]],
    ]])]);

    app(AIGraderService::class)->gradeEssay('Essay', 'Write.', 'Clarity', 'An essay.', 10);

    Http::assertSent(fn (Request $request) => sentKeyInHeaderOnly($request, 'grading-auth-key')
        && str_ends_with($request->url(), ':generateContent'));
});

test('admins see only the last characters and source of the key in use', function () {
    $provider = geminiProvider('AIzaSyExampleKeyValue1234wxyz');
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['name' => 'models/gemini-3.1-flash-lite'])]);

    $response = checkGeminiStatus($provider)->assertOk()
        ->assertJsonPath('data.provider.api_key_hint', 'wxyz')
        ->assertJsonPath('data.provider.api_key_source', 'saved');

    expect($response->getContent())->not->toContain('AIzaSyExampleKeyValue');
});

test('the key hint reports an environment key and stays empty without a key', function () {
    $provider = geminiProvider();
    $provider->update(['api_key' => null]);

    config()->set('services.gemini.key', 'AIzaSyEnvironmentKeyValue9876');
    expect($provider->fresh()->apiKeyHint())->toBe('9876')
        ->and($provider->fresh()->apiKeySource())->toBe('environment');

    config()->set('services.gemini.key', '');
    expect($provider->fresh()->apiKeyHint())->toBeNull()
        ->and($provider->fresh()->apiKeySource())->toBeNull();
});
