<?php

use App\Services\QuestionShuffler;
use Tests\Support\AssessmentFixtures as F;

beforeEach(function () {
    $this->room = F::classroom('SH');
    $this->quiz = F::legacyMcq($this->room['section'], ['shuffle_questions' => true, 'shuffle_choices' => true]);
    $this->quiz->questions()->delete();
    $code = "For items 3-4, refer to the code.\n```\nx = 1\n```\n";

    foreach (['One', 'Two', $code.'Three', $code.'Four', 'Five', 'Six', 'Seven', 'Eight'] as $order => $text) {
        $question = $this->quiz->questions()->create(['question' => $text, 'order' => $order, 'points' => 1]);

        foreach (['red', 'green', 'blue', 'All of the above'] as $position => $choice) {
            $question->choices()->create(['choice_text' => $choice, 'is_correct' => $position === 0, 'order' => $position]);
        }
    }
});

/** @return array{questions: list<int>, choices: list<list<string>>} */
function orderFor($test, int $studentId): array
{
    $quiz = $test->quiz->fresh('questions.choices');
    app(QuestionShuffler::class)->apply($quiz, $studentId);

    return [
        'questions' => $quiz->questions->pluck('id')->all(),
        'choices' => $quiz->questions->map(fn ($question) => $question->choices->pluck('choice_text')->all())->all(),
    ];
}

test('each student gets a fixed order that keeps grouped items and "all of the above" in place', function () {
    $written = $this->quiz->questions()->orderBy('order')->pluck('id')->all();
    $orders = collect(range(1, 8))->map(fn ($student) => orderFor($this, $student));

    expect(orderFor($this, 1))->toBe($orders[0])
        ->and($orders->pluck('questions')->unique()->count())->toBeGreaterThan(1);

    foreach ($orders as $order) {
        expect($order['questions'])->toEqualCanonicalizing($written)
            ->and(array_slice($order['questions'], 2, 2))->toBe(array_slice($written, 2, 2));

        foreach ($order['choices'] as $choices) {
            expect($choices[3])->toBe('All of the above');
        }
    }
});

test('the student page serves that order, and the written order when shuffling is off', function () {
    $served = fn () => $this->actingAs($this->room['studentUser'])
        ->get(route('assignments.submit', F::enc($this->quiz->id)))
        ->assertOk()->viewData('page')['props']['assignment']['questions'];
    $expected = fn () => collect(orderFor($this, $this->room['student']->id)['questions'])
        ->map(fn ($id) => $this->quiz->fresh('questions')->questions->firstWhere('id', $id)->question)->all();

    expect(array_column($served(), 'question'))->toBe($expected());

    $this->quiz->update(['shuffle_questions' => false, 'shuffle_choices' => false]);

    expect(array_column($served(), 'question'))
        ->toBe($this->quiz->questions()->orderBy('order')->pluck('question')->all());
});
