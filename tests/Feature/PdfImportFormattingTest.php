<?php

use App\Models\AiProviderConfig;
use App\Services\AIGraderService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

test('the PDF itself is sent with the draft prompt and code layout survives', function () {
    AiProviderConfig::ensureDefaults();
    AiProviderConfig::where('provider', 'gemini')->firstOrFail()
        ->update(['api_key' => 'k', 'enabled' => true]);

    $code = "```\ndef f():\n    return 1\n```";
    Http::fake(['*' => Http::response(['candidates' => [['content' => ['parts' => [[
        'text' => json_encode(['title' => 'T', 'type' => 'mcq', 'questions' => [['question' => $code]]]),
    ]]]]]])]);

    $draft = app(AIGraderService::class)->createAssignmentDraft('flat text', '%PDF-test');

    expect($draft['questions'][0]['question'])->toBe($code);
    Http::assertSent(fn (Request $request) => data_get(
        $request->data(), 'contents.0.parts.1.inline_data.data'
    ) === base64_encode('%PDF-test'));
});
