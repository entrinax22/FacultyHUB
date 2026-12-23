<?php

use App\Models\AiProviderConfig;
use App\Models\User;
use App\Services\AIGraderService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;

/*
 * GEMINI_BASE_URL routes Gemini calls through relay/gemini, for servers whose
 * location Google refuses. The relay secret goes only to the relay.
 */

const RELAY_URL = 'https://gemini-relay.example.run.app';
const RELAY_SECRET = 'relay-secret-0123456789abcdef0123';

function relayProvider(): AiProviderConfig
{
    AiProviderConfig::ensureDefaults();
    $provider = AiProviderConfig::where('provider', 'gemini')->firstOrFail();
    $provider->update(['api_key' => 'relay-test-key', 'enabled' => true, 'selected_model' => 'gemini-3.1-flash-lite']);

    return $provider;
}

function relayCheckStatus(AiProviderConfig $provider)
{
    config()->set('auth.require_admin_2fa', false);

    return test()->actingAs(User::factory()->create(['role' => 'admin']))
        ->postJson('/admin/ai-settings/providers/'.Crypt::encryptString((string) $provider->id).'/check');
}

function fakeGemini(): void
{
    Http::fake(['*' => Http::response(['candidates' => [
        ['content' => ['parts' => [['text' => json_encode(['score' => 8, 'overall_comment' => 'Good.', 'criterion_feedback' => []])]]]],
    ]])]);
}

test('without a relay, calls go to Google and never carry the relay secret', function () {
    config()->set('services.gemini.base_url', null);
    config()->set('services.gemini.relay_secret', RELAY_SECRET);
    $provider = relayProvider();
    fakeGemini();

    relayCheckStatus($provider)->assertOk()->assertJsonPath('data.provider.status', 'active');

    Http::assertSent(fn (Request $request) => $request->url() === 'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.1-flash-lite:generateContent'
        && $request->header('x-goog-api-key') === ['relay-test-key']
        && ! $request->hasHeader('X-Relay-Secret'));
});

test('with a relay, the status check goes through it with the secret and key', function () {
    config()->set('services.gemini.base_url', RELAY_URL.'/');
    config()->set('services.gemini.relay_secret', RELAY_SECRET);
    $provider = relayProvider();
    fakeGemini();

    relayCheckStatus($provider)->assertOk()->assertJsonPath('data.provider.status', 'active');

    Http::assertSent(fn (Request $request) => $request->url() === RELAY_URL.'/v1beta/models/gemini-3.1-flash-lite:generateContent'
        && $request->header('X-Relay-Secret') === [RELAY_SECRET]
        && $request->header('x-goog-api-key') === ['relay-test-key']);
    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'generativelanguage.googleapis.com'));
});

test('with a relay, AI grading goes through it', function () {
    config()->set('services.gemini.base_url', RELAY_URL);
    config()->set('services.gemini.relay_secret', RELAY_SECRET);
    relayProvider();
    fakeGemini();

    $result = app(AIGraderService::class)->gradeEssay('Essay', 'Write.', 'Clarity', 'An essay.', 10);

    expect($result)->not->toHaveKey('error');
    Http::assertSent(fn (Request $request) => $request->url() === RELAY_URL.'/v1beta/models/gemini-3.1-flash-lite:generateContent'
        && $request->header('X-Relay-Secret') === [RELAY_SECRET]);
});
