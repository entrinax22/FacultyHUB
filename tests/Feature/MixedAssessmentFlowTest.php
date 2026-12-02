<?php

use App\Models\Assignment;
use App\Models\GradingComponent;
use App\Models\GradingItem;
use App\Models\Submission;
use App\Models\SubmissionQuestionResult;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\AssessmentFixtures as F;

beforeEach(function () {
    $this->room = F::classroom('MX');
});

function createMixed($test, array $room, array $overrides = []): Assignment
{
    $test->actingAs($room['faculty'])
        ->postJson(route('sections.assignments.store', F::enc($room['section']->id)), F::mixedPayload($overrides))
        ->assertCreated();

    return Assignment::where('type', 'mixed')->latest('id')->firstOrFail()->load('questions.choices');
}

/** Student answers in the client format (encrypted ids). */
function mixedAnswers(Assignment $mixed, array $byIndex): array
{
    $answers = [];

    foreach ($byIndex as $index => $value) {
        $question = $mixed->questions[$index];
        $answers[F::enc($question->id)] = $question->questionType() === 'multiple_choice'
            ? array_map(fn (string $text) => F::enc($question->choices->firstWhere('choice_text', $text)->id), $value)
            : $value;
    }

    return $answers;
}

function submitMixed($test, array $room, Assignment $mixed, array $answers)
{
    return $test->actingAs($room['studentUser'])
        ->postJson(route('assignments.submit.store', F::enc($mixed->id)), ['answers' => $answers]);
}

test('creating a mixed assessment stores each question type and derives the maximum score', function () {
    $componentId = GradingComponent::where('section_id', $this->room['section']->id)->value('id');
    $mixed = createMixed($this, $this->room, ['max_score' => 999, 'component_id' => F::enc($componentId)]);

    expect((float) $mixed->max_score)->toBe(14.0)
        ->and($mixed->questions->map->questionType()->all())->toBe(['multiple_choice', 'identification', 'enumeration', 'essay'])
        ->and($mixed->questions[0]->choices)->toHaveCount(3)
        ->and($mixed->questions[1]->choices)->toHaveCount(0)
        ->and($mixed->questions[1]->answer_config['accepted_answers'])->toBe(['Manila', 'City of Manila'])
        ->and((float) GradingItem::where('assignment_id', $mixed->id)->value('max_score'))->toBe(14.0);
});

test('mixed question validation reports clear per-question errors', function (array $question, string $errorKey) {
    $this->actingAs($this->room['faculty'])
        ->postJson(route('sections.assignments.store', F::enc($this->room['section']->id)), F::mixedPayload(['questions' => [$question]]))
        ->assertStatus(422)
        ->assertJsonValidationErrors($errorKey);

    expect(Assignment::count())->toBe(0);
})->with([
    'unknown type' => [['type' => 'matching', 'question' => 'Q', 'points' => 1], 'questions.0.type'],
    'missing text' => [['type' => 'essay', 'question' => '  ', 'points' => 1], 'questions.0.question'],
    'points too low' => [['type' => 'essay', 'question' => 'Q', 'points' => 0], 'questions.0.points'],
    'one choice' => [['type' => 'multiple_choice', 'question' => 'Q', 'points' => 1, 'choices' => [['choice_text' => 'A', 'is_correct' => true]]], 'questions.0.choices'],
    'no correct choice' => [['type' => 'multiple_choice', 'question' => 'Q', 'points' => 1, 'choices' => [['choice_text' => 'A'], ['choice_text' => 'B']]], 'questions.0.choices'],
    'two correct in single-answer' => [['type' => 'multiple_choice', 'question' => 'Q', 'points' => 1, 'answer_config' => ['multiple_answers' => false], 'choices' => [['choice_text' => 'A', 'is_correct' => true], ['choice_text' => 'B', 'is_correct' => true]]], 'questions.0.choices'],
    'duplicate choices' => [['type' => 'multiple_choice', 'question' => 'Q', 'points' => 1, 'choices' => [['choice_text' => 'A', 'is_correct' => true], ['choice_text' => ' a ']]], 'questions.0.choices.1.choice_text'],
    'no accepted answers' => [['type' => 'identification', 'question' => 'Q', 'points' => 1, 'answer_config' => ['accepted_answers' => ['  ']]], 'questions.0.answer_config.accepted_answers'],
    'no enumeration items' => [['type' => 'enumeration', 'question' => 'Q', 'points' => 1, 'answer_config' => ['items' => []]], 'questions.0.answer_config.items'],
    'empty enumeration item' => [['type' => 'enumeration', 'question' => 'Q', 'points' => 1, 'answer_config' => ['items' => [['accepted_answers' => ['x']], ['accepted_answers' => []]]]], 'questions.0.answer_config.items.1'],
]);

test('a mixed assessment requires at least one question', function () {
    $this->actingAs($this->room['faculty'])
        ->postJson(route('sections.assignments.store', F::enc($this->room['section']->id)), F::mixedPayload(['questions' => []]))
        ->assertStatus(422)
        ->assertJsonValidationErrors('questions');
});

test('the student player never receives answer keys', function () {
    $mixed = createMixed($this, $this->room);

    $this->actingAs($this->room['studentUser'])
        ->get(route('assignments.submit', F::enc($mixed->id)))
        ->assertOk()
        ->assertInertia(function (Assert $page) {
            $questions = $page->toArray()['props']['assignment']['questions'];
            $json = json_encode($questions);

            expect($questions)->toHaveCount(4)
                ->and(array_column($questions, 'type'))->toBe(['multiple_choice', 'identification', 'enumeration', 'essay'])
                ->and($questions[0]['multiple_answers'])->toBeTrue()
                ->and($questions[2]['expected_count'])->toBe(3)
                ->and($json)->not->toContain('is_correct')
                ->and($json)->not->toContain('accepted_answers')
                ->and($json)->not->toContain('Manila')
                ->and($json)->not->toContain('guidelines');
        });
});

test('submitting scores automatic questions and leaves essays for faculty', function () {
    $mixed = createMixed($this, $this->room);

    submitMixed($this, $this->room, $mixed, mixedAnswers($mixed, [
        0 => ['2', '3'],
        1 => ' MANILA ',
        2 => ['blue', 'Red', 'green'],
        3 => 'Plants use light, water, and carbon dioxide.',
    ]))->assertOk();

    $submission = Submission::where('assignment_id', $mixed->id)->firstOrFail();
    $results = SubmissionQuestionResult::where('submission_id', $submission->id)->get()->keyBy('question_id');

    expect($submission->status)->toBe('pending')
        ->and($submission->answers['version'])->toBe(2)
        ->and($submission->grade)->toBeNull()
        ->and((float) $results[$mixed->questions[0]->id]->auto_score)->toBe(4.0)
        ->and((float) $results[$mixed->questions[1]->id]->auto_score)->toBe(2.0)
        ->and((float) $results[$mixed->questions[2]->id]->auto_score)->toBe(2.0)
        ->and($results[$mixed->questions[3]->id]->auto_score)->toBeNull()
        ->and($results[$mixed->questions[3]->id]->requires_manual_grading)->toBeTrue();
});

test('a mixed assessment without essays is graded and approved immediately but not released', function () {
    $payload = F::mixedPayload();
    array_pop($payload['questions']);
    $mixed = createMixed($this, $this->room, ['questions' => $payload['questions']]);

    submitMixed($this, $this->room, $mixed, mixedAnswers($mixed, [0 => ['2'], 1 => 'Manila']))->assertOk();

    $submission = Submission::where('assignment_id', $mixed->id)->firstOrFail();
    expect($submission->status)->toBe('approved')
        ->and((float) $submission->grade->raw_score)->toBe(2.0)
        ->and((float) $submission->grade->max_score)->toBe(9.0)
        ->and((bool) $submission->grade->is_released)->toBeFalse();
});

test('malformed answers are rejected', function (Closure $answers) {
    $mixed = createMixed($this, $this->room);
    $other = createMixed($this, $this->room, ['title' => 'Other']);

    submitMixed($this, $this->room, $mixed, $answers($mixed, $other))->assertStatus(422);
    expect(Submission::where('assignment_id', $mixed->id)->count())->toBe(0);
})->with([
    'nothing answered' => [fn ($m) => []],
    'choice from another question' => [fn ($m, $o) => [F::enc($m->questions[0]->id) => [F::enc($o->questions[0]->choices[0]->id)]]],
    'question from another assessment' => [fn ($m, $o) => [F::enc($o->questions[1]->id) => 'Manila']],
    'text answer given as array' => [fn ($m) => [F::enc($m->questions[1]->id) => ['Manila']]],
    'too many enumeration answers' => [fn ($m) => [F::enc($m->questions[2]->id) => ['a', 'b', 'c', 'd']]],
    'two choices on a single-answer question' => [function ($m) {
        $m->questions[0]->update(['answer_config' => ['multiple_answers' => false]]);

        return [F::enc($m->questions[0]->id) => [F::enc($m->questions[0]->choices[0]->id), F::enc($m->questions[0]->choices[1]->id)]];
    }],
]);

test('faculty grade essays per question and the total updates the grade', function () {
    $mixed = createMixed($this, $this->room);
    submitMixed($this, $this->room, $mixed, mixedAnswers($mixed, [0 => ['2', '3'], 1 => 'Quezon', 2 => ['red'], 3 => 'Answer text.']))->assertOk();
    $submission = Submission::where('assignment_id', $mixed->id)->firstOrFail();
    $essay = $mixed->questions[3];

    $this->actingAs($this->room['faculty']);

    // Essay score is required and limited to its points.
    $this->postJson(route('submissions.approve', F::enc($submission->id)), ['question_scores' => []])
        ->assertStatus(422)->assertJsonValidationErrors('questions.3.score');
    $this->postJson(route('submissions.approve', F::enc($submission->id)), [
        'question_scores' => [F::enc($essay->id) => ['score' => 6]],
    ])->assertStatus(422);
    expect($submission->fresh()->grade)->toBeNull();

    $this->postJson(route('submissions.approve', F::enc($submission->id)), [
        'question_scores' => [
            F::enc($essay->id) => ['score' => 3.5, 'feedback' => 'Mention chlorophyll.'],
            F::enc($mixed->questions[1]->id) => ['feedback' => 'The capital is Manila.'],
        ],
        'remarks' => 'Good effort.',
    ])->assertOk()->assertJsonPath('data.grade.raw_score', 8.5);

    $submission->refresh();
    // 4 (MC) + 0 (identification) + 1 (1 of 3 items) + 3.5 (essay)
    expect((float) $submission->grade->raw_score)->toBe(8.5)
        ->and($submission->status)->toBe('approved')
        ->and(SubmissionQuestionResult::where('question_id', $essay->id)->value('feedback'))->toBe('Mention chlorophyll.')
        ->and((float) SubmissionQuestionResult::where('question_id', $mixed->questions[1]->id)->value('auto_score'))->toBe(0.0);

    // Re-grading the essay updates the same grade row; it never duplicates.
    $this->postJson(route('submissions.approve', F::enc($submission->id)), [
        'question_scores' => [F::enc($essay->id) => ['score' => 5]],
    ])->assertOk();
    expect($submission->grade()->count())->toBe(1)
        ->and((float) $submission->fresh()->grade->raw_score)->toBe(10.0);
});

test('the faculty grading view includes answers and per-question results', function () {
    $mixed = createMixed($this, $this->room);
    submitMixed($this, $this->room, $mixed, mixedAnswers($mixed, [0 => ['2'], 1 => 'Manila', 3 => 'Essay']))->assertOk();
    $submission = Submission::where('assignment_id', $mixed->id)->firstOrFail();

    $questions = $this->actingAs($this->room['faculty'])
        ->getJson(route('submissions.grade.data', F::enc($submission->id)))
        ->assertOk()
        ->json('data.submission.questions');

    expect($questions[0]['type'])->toBe('multiple_choice')
        ->and(collect($questions[0]['choices'])->where('is_selected', true)->pluck('choice_text')->all())->toBe(['2'])
        ->and($questions[1]['answer'])->toBe('Manila')
        ->and($questions[1]['result']['score'])->toEqual(2)
        ->and($questions[3]['result']['requires_manual_grading'])->toBeTrue()
        ->and($questions[2]['answer'])->toBeNull();
});

test('another faculty member cannot grade the submission', function () {
    $mixed = createMixed($this, $this->room);
    submitMixed($this, $this->room, $mixed, mixedAnswers($mixed, [1 => 'Manila']))->assertOk();
    $submission = Submission::where('assignment_id', $mixed->id)->firstOrFail();

    $this->actingAs(F::classroom('OT')['faculty'])
        ->postJson(route('submissions.approve', F::enc($submission->id)), [
            'question_scores' => [F::enc($mixed->questions[3]->id) => ['score' => 5]],
        ])->assertForbidden();
});

test('students see scores and answer keys only after the grade is released', function () {
    $payload = F::mixedPayload();
    array_pop($payload['questions']);
    $mixed = createMixed($this, $this->room, ['questions' => $payload['questions']]);
    submitMixed($this, $this->room, $mixed, mixedAnswers($mixed, [0 => ['2', '3'], 1 => 'Cebu', 2 => ['red']]))->assertOk();
    $submission = Submission::where('assignment_id', $mixed->id)->firstOrFail();
    $url = route('submissions.show', F::enc($submission->id));

    $this->actingAs($this->room['studentUser'])->get($url)->assertOk()->assertInertia(function (Assert $page) {
        $props = $page->toArray()['props'];
        $questions = $props['submission']['questions'];

        expect($questions[1]['answer'])->toBe('Cebu')
            ->and($questions[1]['correct_answers'])->toBeNull()
            ->and($questions[1]['result'])->toBeNull()
            ->and(collect($questions[0]['choices'])->pluck('is_correct')->unique()->all())->toBe([null])
            ->and(json_encode($props))->not->toContain('Manila');
    });

    $submission->grade->update(['is_released' => true]);

    $this->get($url)->assertOk()->assertInertia(function (Assert $page) {
        $questions = $page->toArray()['props']['submission']['questions'];

        expect($questions[1]['correct_answers'])->toBe(['Manila', 'City of Manila'])
            ->and($questions[1]['result']['score'])->toEqual(0)
            ->and($questions[2]['result']['score'])->toEqual(1)
            ->and($questions[2]['result']['answer_matches'])->toBe([true, false, false])
            ->and($questions[0]['result']['score'])->toEqual(4);
    });
});

test('a timed mixed exam autosaves and is submitted from its draft at expiry', function () {
    $mixed = createMixed($this, $this->room, ['category' => 'exam', 'proctoring_enabled' => true, 'duration_minutes' => 10]);
    $this->actingAs($this->room['studentUser']);

    $this->postJson(route('assignments.start', F::enc($mixed->id)), ['terms_accepted' => true])->assertOk();
    $this->postJson(route('assignments.draft', F::enc($mixed->id)), [
        'answers' => mixedAnswers($mixed, [1 => 'Manila', 2 => ['red', '']]),
    ])->assertOk();

    $this->get(route('assignments.submit', F::enc($mixed->id)))->assertInertia(function (Assert $page) {
        $draft = $page->toArray()['props']['existing']['draft']['answers'];

        expect(array_values($draft))->toContain('Manila')->toContain(['red', '', '']);
    });

    $this->travelTo(now()->addMinutes(30));
    $this->artisan('assessments:finalize-expired')->assertSuccessful();

    $submission = Submission::where('assignment_id', $mixed->id)->firstOrFail();
    expect($submission->finalized_at)->not->toBeNull()
        ->and($submission->status)->toBe('pending')
        ->and(SubmissionQuestionResult::where('submission_id', $submission->id)->count())->toBe(4)
        ->and((float) SubmissionQuestionResult::where('question_id', $mixed->questions[1]->id)->value('auto_score'))->toBe(2.0);
});

test('a mixed assessment accepts only one submission even while essays await grading', function () {
    $mixed = createMixed($this, $this->room);
    submitMixed($this, $this->room, $mixed, mixedAnswers($mixed, [1 => 'Cebu', 3 => 'First essay.']))->assertOk();

    submitMixed($this, $this->room, $mixed, mixedAnswers($mixed, [1 => 'Manila', 3 => 'Second essay.']))
        ->assertStatus(422)
        ->assertJsonPath('message', 'You have already submitted this assessment.');

    $submission = Submission::where('assignment_id', $mixed->id)->firstOrFail();
    expect(Submission::versionedAnswers($submission->answers)[$mixed->questions[1]->id])->toBe('Cebu');
});
