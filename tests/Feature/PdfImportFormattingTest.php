<?php

use App\Http\Controllers\AssignmentController;
use App\Models\AiProviderConfig;
use App\Services\AIGraderService;
use App\Services\PdfCodeLayout;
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

test('option letters are dropped from imported choices only when in order', function () {
    $import = fn (array $choices) => (new ReflectionMethod(AssignmentController::class, 'importedQuestion'))
        ->invoke(app(AssignmentController::class), ['question' => 'Q', 'choices' => $choices]);

    expect(array_column($import(["A.\n```\nx\n```", "B.\n```\ny\n```"])['choices'], 'choice_text'))
        ->toBe(["```\nx\n```", "```\ny\n```"])
        ->and(array_column($import(['A. Base class', 'B. Subclass'])['choices'], 'choice_text'))
        ->toBe(['Base class', 'Subclass'])
        ->and(array_column($import(['A. Smith', 'C. Jones'])['choices'], 'choice_text'))
        ->toBe(['A. Smith', 'C. Jones']);
});

test('flattened code gets its layout back from the PDF line positions', function () {
    $lines = [
        ['x' => 69.0, 'text' => 'Which class is right?'],
        ['x' => 69.0, 'text' => 'B. It runs while the program'],
        ['x' => 69.0, 'text' => 'is open (always)'],
        ['x' => 77.8, 'text' => 'class Welder(Equipment): '],
        ['x' => 103.0, 'text' => 'def activate(self): '],
        ['x' => 128.2, 'text' => 'self.on = True'],
    ];
    $restore = fn (string $text) => app(PdfCodeLayout::class)->restore($text, $lines);

    expect($restore('class Welder(Equipment): def activate(self): self.on = True'))
        ->toBe("```\nclass Welder(Equipment):\n    def activate(self):\n        self.on = True\n```")
        ->and($restore('B. It runs while the program is open (always)'))
        ->toBe('B. It runs while the program is open (always)')
        ->and($restore('class Grinder: pass'))->toBe('class Grinder: pass');
});

test('wrong indentation is corrected and wrapped sentences are joined', function () {
    $layout = app(PdfCodeLayout::class);
    $lines = [
        ['x' => 69.0, 'text' => 'Which one?'],
        ['x' => 69.0, 'text' => 'Pick one.'],
        ['x' => 77.8, 'text' => 'with open(p) as f: '],
        ['x' => 103.0, 'text' => 'print(f.read())'],
    ];
    $correct = "```\nwith open(p) as f:\n    print(f.read())\n```";

    expect($layout->restore("```\n    with open(p) as f:\n        print(f.read())\n```", $lines))->toBe($correct)
        ->and($layout->restore($correct, $lines))->toBe($correct)
        // The same lines nested under "try:" must not lend their indentation.
        ->and($layout->restore('with open(p) as f: print(f.read())', [
            ['x' => 77.8, 'text' => 'try:'],
            ['x' => 103.0, 'text' => 'with open(p) as f:'],
            ['x' => 128.2, 'text' => 'print(f.read())'],
            ...$lines,
        ]))->toBe($correct)
        ->and($layout->unwrap("What happens when you write g = \nGrinder()?"))
        ->toBe('What happens when you write g = Grinder()?')
        ->and($layout->unwrap("Refer to the rows.\nx = 1\ny = 2"))->toBe("Refer to the rows.\nx = 1\ny = 2")
        ->and($layout->repairQuestion("Read the\ncode:\n".$correct, $lines))->toBe("Read the code:\n".$correct);
});
