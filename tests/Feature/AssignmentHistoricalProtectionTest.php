<?php

use App\Models\Assignment;
use App\Models\AssignmentChoice;
use App\Models\AssignmentQuestion;
use App\Models\Grade;
use App\Models\Submission;
use Tests\Support\AssessmentFixtures as F;

beforeEach(function () {
    $this->room = F::classroom('HP');
    $this->actingAs($this->room['faculty']);
    $this->assignment = F::legacyMcq($this->room['section']);
});

function submitFor(Assignment $assignment, $student): Submission
{
    $submission = Submission::create([
        'assignment_id' => $assignment->id,
        'student_id' => $student->id,
        'answers' => [],
        'status' => 'approved',
        'finalized_at' => now(),
    ]);
    Grade::create([
        'submission_id' => $submission->id, 'student_id' => $student->id,
        'section_id' => $assignment->section_id, 'assignment_id' => $assignment->id,
        'raw_score' => 7, 'max_score' => $assignment->max_score, 'is_released' => true,
    ]);

    return $submission;
}

function updateAssignment($test, Assignment $assignment, array $payload)
{
    return $test->putJson(route('assignments.update', F::enc($assignment->id)), $payload);
}

function questionSnapshot(Assignment $assignment): array
{
    return AssignmentQuestion::where('assignment_id', $assignment->id)->orderBy('id')
        ->with('choices')->get()
        ->map(fn ($q) => [$q->id, $q->question, (float) $q->points, $q->choices->map(fn ($c) => [$c->id, $c->choice_text, (bool) $c->is_correct])->all()])
        ->all();
}

test('type cannot change after a submission exists', function () {
    submitFor($this->assignment, $this->room['student']);
    $before = questionSnapshot($this->assignment);

    updateAssignment($this, $this->assignment, F::payloadFromStored($this->assignment, ['type' => 'essay', 'questions' => []]))
        ->assertStatus(422)
        ->assertJsonValidationErrors('type');

    expect($this->assignment->fresh()->type)->toBe('mcq')
        ->and(questionSnapshot($this->assignment))->toBe($before);
});

test('questions cannot be deleted after a submission exists', function () {
    submitFor($this->assignment, $this->room['student']);
    $payload = F::payloadFromStored($this->assignment);
    array_pop($payload['questions']);

    updateAssignment($this, $this->assignment, $payload)
        ->assertStatus(422)
        ->assertJsonValidationErrors('questions');

    expect(AssignmentQuestion::where('assignment_id', $this->assignment->id)->count())->toBe(2);
});

test('choices cannot be deleted or added after a submission exists', function () {
    submitFor($this->assignment, $this->room['student']);

    // Removing one of two choices is already rejected by the minimum-choices rule.
    $removed = F::payloadFromStored($this->assignment);
    array_pop($removed['questions'][0]['choices']);
    updateAssignment($this, $this->assignment, $removed)->assertStatus(422);

    // Replacing a choice (delete + create) is rejected by the structure guard.
    $replaced = F::payloadFromStored($this->assignment);
    $replaced['questions'][0]['choices'][1] = ['choice_text' => 'Rome', 'is_correct' => false];
    updateAssignment($this, $this->assignment, $replaced)->assertStatus(422)->assertJsonValidationErrors('questions');

    $added = F::payloadFromStored($this->assignment);
    $added['questions'][0]['choices'][] = ['choice_text' => 'Berlin', 'is_correct' => false];
    updateAssignment($this, $this->assignment, $added)->assertStatus(422);

    expect(AssignmentChoice::whereIn('question_id', $this->assignment->questions->pluck('id'))->count())->toBe(4);
});

test('question text, points, answer keys, and maximum score cannot change after a submission exists', function (Closure $mutate) {
    submitFor($this->assignment, $this->room['student']);
    $before = questionSnapshot($this->assignment);
    $payload = F::payloadFromStored($this->assignment);
    $mutate($payload);

    updateAssignment($this, $this->assignment, $payload)->assertStatus(422);

    expect(questionSnapshot($this->assignment))->toBe($before)
        ->and((float) $this->assignment->fresh()->max_score)->toBe(10.0);
})->with([
    'question text' => [function (array &$p) {
        $p['questions'][0]['question'] = 'Capital of Italy?';
    }],
    'points' => [function (array &$p) {
        $p['questions'][0]['points'] = 5;
    }],
    'answer key' => [function (array &$p) {
        $p['questions'][0]['choices'][0]['is_correct'] = false;
        $p['questions'][0]['choices'][1]['is_correct'] = true;
    }],
    'choice text' => [function (array &$p) {
        $p['questions'][1]['choices'][0]['choice_text'] = 'Four';
    }],
    'question order' => [function (array &$p) {
        $p['questions'] = array_reverse($p['questions']);
    }],
    'maximum score' => [function (array &$p) {
        $p['max_score'] = 20;
    }],
]);

test('metadata edits remain allowed after a submission exists and leave questions and grades untouched', function () {
    $submission = submitFor($this->assignment, $this->room['student']);
    $before = questionSnapshot($this->assignment);

    updateAssignment($this, $this->assignment, F::payloadFromStored($this->assignment, [
        'title' => 'Renamed quiz',
        'instructions' => 'Updated instructions.',
        'due_date' => now()->addWeek()->toIso8601String(),
        'category' => 'activity',
    ]))->assertOk();

    expect($this->assignment->fresh()->title)->toBe('Renamed quiz')
        ->and(questionSnapshot($this->assignment))->toBe($before)
        ->and((float) $submission->grade()->value('raw_score'))->toBe(7.0)
        ->and((bool) $submission->grade()->value('is_released'))->toBeTrue();
});

test('questions and type can be edited freely before any submission exists', function () {
    $payload = F::payloadFromStored($this->assignment);
    array_pop($payload['questions']);
    $payload['questions'][0]['question'] = 'Capital of Spain?';
    $payload['questions'][0]['choices'][] = ['choice_text' => 'Madrid', 'is_correct' => false];

    updateAssignment($this, $this->assignment, $payload)->assertOk();
    expect(AssignmentQuestion::where('assignment_id', $this->assignment->id)->count())->toBe(1)
        ->and(AssignmentQuestion::where('assignment_id', $this->assignment->id)->value('question'))->toBe('Capital of Spain?');

    updateAssignment($this, $this->assignment, F::payloadFromStored($this->assignment, ['type' => 'essay', 'questions' => []]))->assertOk();
    expect($this->assignment->fresh()->type)->toBe('essay')
        ->and(AssignmentQuestion::where('assignment_id', $this->assignment->id)->count())->toBe(0);
});

test('a started but unsubmitted exam attempt also locks the structure', function () {
    Submission::create([
        'assignment_id' => $this->assignment->id, 'student_id' => $this->room['student']->id,
        'status' => 'pending', 'started_at' => now(), 'expires_at' => now()->addHour(),
    ]);
    $payload = F::payloadFromStored($this->assignment);
    array_pop($payload['questions']);

    updateAssignment($this, $this->assignment, $payload)->assertStatus(422);
});

test('mixed answer configuration cannot change after a submission exists', function () {
    $this->postJson(route('sections.assignments.store', F::enc($this->room['section']->id)), F::mixedPayload())->assertCreated();
    $mixed = Assignment::where('type', 'mixed')->firstOrFail();
    submitFor($mixed, $this->room['student']);

    $payload = F::payloadFromStored($mixed);
    $payload['questions'][1]['answer_config']['accepted_answers'][] = 'Maynila';
    updateAssignment($this, $mixed, $payload)->assertStatus(422)->assertJsonValidationErrors('questions');

    $payload = F::payloadFromStored($mixed);
    $payload['questions'][2]['answer_config']['ordered'] = true;
    updateAssignment($this, $mixed, $payload)->assertStatus(422);

    $payload = F::payloadFromStored($mixed);
    $payload['questions'][3]['type'] = 'identification';
    $payload['questions'][3]['answer_config'] = ['accepted_answers' => ['light']];
    updateAssignment($this, $mixed, $payload)->assertStatus(422);

    // Unchanged structure with new metadata is accepted.
    updateAssignment($this, $mixed, F::payloadFromStored($mixed, ['title' => 'Mixed quiz v2']))->assertOk();
    expect($mixed->fresh()->title)->toBe('Mixed quiz v2');
});

test('an assignment with submissions cannot be deleted, but one without can', function () {
    $submission = submitFor($this->assignment, $this->room['student']);

    $this->deleteJson(route('assignments.destroy', F::enc($this->assignment->id)))
        ->assertStatus(422)
        ->assertJsonPath('success', false);
    expect(Assignment::find($this->assignment->id))->not->toBeNull()
        ->and(Submission::find($submission->id))->not->toBeNull();

    $empty = F::legacyMcq($this->room['section'], ['title' => 'Unused quiz']);
    $this->deleteJson(route('assignments.destroy', F::enc($empty->id)))->assertOk();
    expect(Assignment::find($empty->id))->toBeNull();
});

test('another faculty member cannot edit or delete the assignment', function () {
    $other = F::classroom('OT');
    $this->actingAs($other['faculty']);

    updateAssignment($this, $this->assignment, F::payloadFromStored($this->assignment, ['title' => 'Hijacked']))->assertForbidden();
    $this->deleteJson(route('assignments.destroy', F::enc($this->assignment->id)))->assertForbidden();

    expect($this->assignment->fresh()->title)->toBe('Legacy quiz');
});
