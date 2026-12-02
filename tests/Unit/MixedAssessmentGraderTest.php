<?php

use App\Models\AssignmentChoice;
use App\Models\AssignmentQuestion;
use App\Services\MixedAssessmentGrader;

function mixedQuestion(string $type, array $config, float $points = 4, array $choices = []): AssignmentQuestion
{
    $question = new AssignmentQuestion(['type' => $type, 'question' => 'Q', 'points' => $points, 'answer_config' => $config]);
    $question->id = 1;
    $question->setRelation('choices', collect($choices)->map(function (array $choice, int $index) {
        $model = new AssignmentChoice(['choice_text' => $choice[0], 'is_correct' => $choice[1]]);
        $model->id = $index + 10;

        return $model;
    }));

    return $question;
}

function enumeration(bool $ordered, array $items = [['red'], ['blue'], ['yellow']], float $points = 3): AssignmentQuestion
{
    return mixedQuestion('enumeration', [
        'ordered' => $ordered,
        'items' => array_map(fn ($accepted) => ['accepted_answers' => $accepted], $items),
    ], $points);
}

test('text normalization trims, collapses whitespace, ignores case, and keeps accents', function () {
    expect(MixedAssessmentGrader::normalizeText("  Mount\t  APO \n"))->toBe('mount apo')
        ->and(MixedAssessmentGrader::normalizeText('Café'))->toBe('café')
        ->and(MixedAssessmentGrader::normalizeText('Café'))->not->toBe(MixedAssessmentGrader::normalizeText('Cafe'))
        // Decomposed "e + combining acute" equals precomposed "é" after NFC.
        ->and(MixedAssessmentGrader::normalizeText("Cafe\u{0301}"))->toBe(MixedAssessmentGrader::normalizeText('Café'));
});

test('single-answer multiple choice is right only for the correct choice', function () {
    $question = mixedQuestion('multiple_choice', ['multiple_answers' => false], 2, [['A', true], ['B', false]]);
    $grader = new MixedAssessmentGrader;

    expect($grader->scoreQuestion($question, [10])['auto_score'])->toBe(2.0)
        ->and($grader->scoreQuestion($question, [11])['auto_score'])->toBe(0.0)
        ->and($grader->scoreQuestion($question, null)['auto_score'])->toBe(0.0);
});

test('multiple-answer multiple choice is all-or-nothing', function () {
    $question = mixedQuestion('multiple_choice', ['multiple_answers' => true], 4, [['2', true], ['3', true], ['4', false]]);
    $grader = new MixedAssessmentGrader;

    expect($grader->scoreQuestion($question, [11, 10])['auto_score'])->toBe(4.0)
        ->and($grader->scoreQuestion($question, [10])['auto_score'])->toBe(0.0)
        ->and($grader->scoreQuestion($question, [10, 11, 12])['auto_score'])->toBe(0.0)
        ->and($grader->scoreQuestion($question, [])['auto_score'])->toBe(0.0);
});

test('identification accepts any normalized accepted answer', function () {
    $question = mixedQuestion('identification', ['accepted_answers' => ['Manila', 'City of Manila']], 2);
    $grader = new MixedAssessmentGrader;

    expect($grader->scoreQuestion($question, '  manila ')['auto_score'])->toBe(2.0)
        ->and($grader->scoreQuestion($question, 'CITY   OF manila')['auto_score'])->toBe(2.0)
        ->and($grader->scoreQuestion($question, 'Quezon City')['auto_score'])->toBe(0.0)
        ->and($grader->scoreQuestion($question, '   ')['auto_score'])->toBe(0.0);
});

test('identification preserves accents when matching', function () {
    $question = mixedQuestion('identification', ['accepted_answers' => ['Señor']], 1);

    expect((new MixedAssessmentGrader)->scoreQuestion($question, 'señor')['auto_score'])->toBe(1.0)
        ->and((new MixedAssessmentGrader)->scoreQuestion($question, 'senor')['auto_score'])->toBe(0.0);
});

test('unordered enumeration gives proportional credit in any order', function () {
    $grader = new MixedAssessmentGrader;
    $question = enumeration(false);

    expect($grader->scoreQuestion($question, ['Yellow', 'red', 'blue'])['auto_score'])->toBe(3.0)
        ->and($grader->scoreQuestion($question, ['blue', 'green', ''])['auto_score'])->toBe(1.0)
        ->and($grader->scoreQuestion($question, ['blue', 'red', 'green'])['auto_score'])->toBe(2.0);
});

test('duplicate enumeration answers earn credit only once', function () {
    $result = (new MixedAssessmentGrader)->scoreQuestion(enumeration(false), ['red', 'RED', ' red '])['auto_score'];

    expect($result)->toBe(1.0);
});

test('unordered enumeration finds the best assignment when items share accepted answers', function () {
    // Item 1 accepts "a" or "b"; item 2 accepts only "a". A greedy match of
    // "a" to item 1 would lose a point; maximum matching gives full credit.
    $question = enumeration(false, [['a', 'b'], ['a']], 2);

    expect((new MixedAssessmentGrader)->scoreQuestion($question, ['a', 'b'])['auto_score'])->toBe(2.0);
});

test('ordered enumeration compares position by position', function () {
    $grader = new MixedAssessmentGrader;
    $question = enumeration(true, [['mercury'], ['venus'], ['earth']], 3);

    expect($grader->scoreQuestion($question, ['Mercury', 'Venus', 'Earth'])['auto_score'])->toBe(3.0)
        ->and($grader->scoreQuestion($question, ['Venus', 'Mercury', 'Earth'])['auto_score'])->toBe(1.0)
        ->and($grader->scoreQuestion($question, ['mercury', 'mercury', 'earth'])['auto_score'])->toBe(2.0);
});

test('enumeration partial credit is rounded to two decimals', function () {
    $question = enumeration(false, [['a'], ['b'], ['c']], 2);

    expect((new MixedAssessmentGrader)->scoreQuestion($question, ['a'])['auto_score'])->toBe(0.67);
});

test('essays require manual grading and receive no automatic score', function () {
    $result = (new MixedAssessmentGrader)->scoreQuestion(mixedQuestion('essay', ['guidelines' => null], 5), 'Some text');

    expect($result['auto_score'])->toBeNull()
        ->and($result['requires_manual_grading'])->toBeTrue();
});
