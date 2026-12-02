<?php

use App\Models\Assignment;
use App\Models\Grade;
use App\Models\Student;
use App\Models\Submission;
use App\Models\SubmissionQuestionResult;
use App\Services\ExamAttemptService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\AssessmentFixtures as F;

/*
 * Audit hardening: finalized attempts are closed (H1), deadlines follow the
 * due date (M1), release policy (M3/L2), structure fingerprint (M2),
 * rollback guard (M4), index (L3), scheduler (H2), locked state (L6).
 */

beforeEach(function () {
    $this->room = F::classroom('AI');
});

function integrityAttempt(Assignment $assignment, Student $student): ?Submission
{
    return Submission::where('assignment_id', $assignment->id)->where('student_id', $student->id)->first();
}

/** Everything a late request must not change. */
function integritySnapshot(Submission $submission): array
{
    $submission->refresh();

    return [
        'row' => collect($submission->getAttributes())->except('updated_at')->all(),
        'results' => SubmissionQuestionResult::where('submission_id', $submission->id)
            ->orderBy('question_id')->get()->map(fn ($result) => collect($result->getAttributes())->except('updated_at')->all())->all(),
        'grades' => Grade::where('submission_id', $submission->id)->get()->map->getAttributes()->all(),
        'events' => $submission->proctoringEvents()->count(),
    ];
}

function legacyTextExam(array $room, string $type): Assignment
{
    return Assignment::create([
        'section_id' => $room['section']->id, 'title' => ucfirst($type).' exam', 'instructions' => 'Answer.',
        'type' => $type, 'category' => 'exam', 'max_score' => 20, 'is_published' => true,
        'proctoring_enabled' => true, 'duration_minutes' => 30,
        'language' => $type === 'code' ? 'python' : null,
    ]);
}

function startIntegrityExam($test, Assignment $assignment)
{
    return $test->postJson(route('assignments.start', F::enc($assignment->id)), ['terms_accepted' => true]);
}

/*
|--------------------------------------------------------------------------
| H1 — finalized attempts are closed
|--------------------------------------------------------------------------
*/

test('a late autosave after a mixed exam was submitted is refused and changes nothing', function () {
    $mixed = F::createMixed($this, $this->room, ['category' => 'exam', 'proctoring_enabled' => true, 'duration_minutes' => 30]);
    $this->actingAs($this->room['studentUser']);
    startIntegrityExam($this, $mixed)->assertOk();

    $this->postJson(route('assignments.submit.store', F::enc($mixed->id)), [
        'answers' => F::mixedAnswers($mixed, [1 => 'Manila', 3 => 'Final essay answer.']),
    ])->assertOk();

    $attempt = integrityAttempt($mixed, $this->room['student']);
    $before = integritySnapshot($attempt);

    // A debounced autosave (or a second tab) arriving after the submission.
    $this->postJson(route('assignments.draft', F::enc($mixed->id)), [
        'answers' => F::mixedAnswers($mixed, [1 => 'Cebu', 3 => 'Stale tab essay.']),
    ])->assertStatus(409)
        ->assertJsonPath('data.finalized', true)
        ->assertJsonPath('data.expired', true);

    // A second submission is refused too.
    $this->postJson(route('assignments.submit.store', F::enc($mixed->id)), [
        'answers' => F::mixedAnswers($mixed, [1 => 'Cebu']),
    ])->assertStatus(422)->assertJsonPath('message', 'You have already submitted this assessment.');

    // After expiry nothing re-finalizes the attempt.
    $this->travelTo(now()->addHour());
    expect(app(ExamAttemptService::class)->finalizeExpired())->toBe(0);
    $this->get(route('assignments.submit', F::enc($mixed->id)))->assertOk();

    expect(integritySnapshot($attempt))->toEqual($before)
        ->and(Submission::versionedAnswers($attempt->fresh()->answers)[$mixed->questions[1]->id])->toBe('Manila');
});

test('legacy essay and code exam attempts are closed once submitted', function (string $type) {
    $exam = legacyTextExam($this->room, $type);
    $this->actingAs($this->room['studentUser']);
    startIntegrityExam($this, $exam)->assertOk();

    $this->postJson(route('assignments.submit.store', F::enc($exam->id)), ['content' => 'The submitted answer text.'])->assertOk();
    $attempt = integrityAttempt($exam, $this->room['student']);
    $before = integritySnapshot($attempt);

    $this->postJson(route('assignments.draft', F::enc($exam->id)), ['content' => 'A late draft from another tab.'])
        ->assertStatus(409)->assertJsonPath('data.finalized', true);
    $this->postJson(route('assignments.submit.store', F::enc($exam->id)), ['content' => 'A second submission attempt.'])
        ->assertStatus(422)->assertJsonPath('message', 'You have already submitted this assessment.');

    $this->travelTo(now()->addHour());
    expect(app(ExamAttemptService::class)->finalizeExpired())->toBe(0)
        ->and(integritySnapshot($attempt))->toEqual($before)
        ->and($attempt->fresh()->content)->toBe('The submitted answer text.');
})->with(['essay', 'code']);

test('a draft saved before the submission is superseded by the submitted answers', function () {
    $mixed = F::createMixed($this, $this->room, ['category' => 'exam', 'proctoring_enabled' => true, 'duration_minutes' => 30]);
    $this->actingAs($this->room['studentUser']);
    startIntegrityExam($this, $mixed)->assertOk();

    // Save and submit interleave: the draft lands first, the submit wins.
    $this->postJson(route('assignments.draft', F::enc($mixed->id)), ['answers' => F::mixedAnswers($mixed, [1 => 'Cebu'])])->assertOk();
    $this->postJson(route('assignments.submit.store', F::enc($mixed->id)), [
        'answers' => F::mixedAnswers($mixed, [1 => 'Manila', 3 => 'Essay.']),
    ])->assertOk();

    $attempt = integrityAttempt($mixed, $this->room['student']);
    expect(app(ExamAttemptService::class)->hasUnsubmittedDraft($attempt))->toBeFalse();

    $this->travelTo(now()->addHour());
    app(ExamAttemptService::class)->finalizeExpired();

    expect(Submission::versionedAnswers($attempt->fresh()->answers)[$mixed->questions[1]->id])->toBe('Manila')
        ->and($attempt->fresh()->proctoringEvents()->where('event_type', 'auto_submitted')->count())->toBe(0);
});

test('a repeated MCQ exam submission is refused and keeps one grade', function () {
    $exam = F::legacyMcq($this->room['section'], ['category' => 'exam', 'proctoring_enabled' => true, 'duration_minutes' => 30]);
    $this->actingAs($this->room['studentUser']);
    startIntegrityExam($this, $exam)->assertOk();

    $answers = $exam->questions->mapWithKeys(fn ($q) => [F::enc($q->id) => F::enc($q->choices->firstWhere('is_correct', true)->id)])->all();

    $this->postJson(route('assignments.submit.store', F::enc($exam->id)), ['answers' => $answers])->assertOk();
    $this->postJson(route('assignments.submit.store', F::enc($exam->id)), ['answers' => $answers])->assertStatus(422);

    expect(Grade::count())->toBe(1);
});

test('finalization never overwrites an approved or graded result', function (string $status) {
    $exam = legacyTextExam($this->room, 'essay');
    $this->actingAs($this->room['studentUser']);
    startIntegrityExam($this, $exam)->assertOk();
    $this->postJson(route('assignments.draft', F::enc($exam->id)), ['content' => 'Draft that must stay a draft.'])->assertOk();

    // Graded (e.g. by AI) while the attempt was still unsubmitted.
    $attempt = integrityAttempt($exam, $this->room['student']);
    $attempt->forceFill(['status' => $status])->save();
    $before = integritySnapshot($attempt);

    $this->travelTo(now()->addHour());
    $service = app(ExamAttemptService::class);

    expect($service->finalizeExpired())->toBe(0)
        ->and($service->finalizeIfExpired($attempt->fresh()))->toBeFalse();

    $this->postJson(route('assignments.submit.store', F::enc($exam->id)), ['content' => 'Trying to replace it.'])->assertStatus(422);
    $this->postJson(route('assignments.draft', F::enc($exam->id)), ['content' => 'Late draft.'])->assertStatus(409);

    expect(integritySnapshot($attempt))->toEqual($before);
})->with(['approved', 'graded']);

test('non-exam essay assignments can be resubmitted until graded', function () {
    $essay = Assignment::create([
        'section_id' => $this->room['section']->id, 'title' => 'Essay', 'instructions' => 'Write.',
        'type' => 'essay', 'category' => 'activity', 'max_score' => 20, 'is_published' => true,
    ]);
    $this->actingAs($this->room['studentUser']);

    $this->postJson(route('assignments.submit.store', F::enc($essay->id)), ['content' => 'First version of the essay.'])->assertOk();
    $this->postJson(route('assignments.submit.store', F::enc($essay->id)), ['content' => 'Second version of the essay.'])->assertOk();
    expect(integrityAttempt($essay, $this->room['student'])->content)->toBe('Second version of the essay.');

    integrityAttempt($essay, $this->room['student'])->forceFill(['status' => 'graded'])->save();

    $this->postJson(route('assignments.submit.store', F::enc($essay->id)), ['content' => 'Third version of the essay.'])
        ->assertStatus(422)->assertJsonPath('message', 'Your submission has already been graded.');
    expect(integrityAttempt($essay, $this->room['student'])->content)->toBe('Second version of the essay.');
});

/*
|--------------------------------------------------------------------------
| M1 — due date and expiry
|--------------------------------------------------------------------------
*/

test('an attempt never expires after the due date', function (int $dueInMinutes, int $expectedMinutes) {
    $this->freezeSecond();
    $exam = F::legacyMcq($this->room['section'], [
        'category' => 'exam', 'proctoring_enabled' => true, 'duration_minutes' => 30,
        'due_date' => now()->addMinutes($dueInMinutes),
    ]);
    $this->actingAs($this->room['studentUser']);

    $start = now();
    startIntegrityExam($this, $exam)->assertOk()
        ->assertJsonPath('data.expires_at', $start->copy()->addMinutes($expectedMinutes)->toIso8601String());

    expect(integrityAttempt($exam, $this->room['student'])->expires_at->equalTo($start->copy()->addMinutes($expectedMinutes)))->toBeTrue();
})->with([
    'due before the duration ends' => [10, 10],
    'due exactly when the duration ends' => [30, 30],
    'due after the duration ends' => [90, 30],
]);

test('an exam cannot be started after its due date', function () {
    $exam = F::legacyMcq($this->room['section'], [
        'category' => 'exam', 'proctoring_enabled' => true, 'duration_minutes' => 30, 'due_date' => now()->subMinute(),
    ]);
    $this->actingAs($this->room['studentUser']);

    startIntegrityExam($this, $exam)->assertStatus(422)->assertJsonPath('message', 'This assignment is past its due date.');
    expect(integrityAttempt($exam, $this->room['student']))->toBeNull();
});

test('a due date moved before a running attempt ends closes it at the due date', function () {
    $exam = F::legacyMcq($this->room['section'], ['category' => 'exam', 'proctoring_enabled' => true, 'duration_minutes' => 60]);
    $this->actingAs($this->room['studentUser']);
    startIntegrityExam($this, $exam)->assertOk();

    $answers = $exam->questions->mapWithKeys(fn ($q) => [F::enc($q->id) => F::enc($q->choices->firstWhere('is_correct', true)->id)])->all();
    $this->postJson(route('assignments.draft', F::enc($exam->id)), ['answers' => $answers])->assertOk();

    // Faculty moves the due date earlier (a metadata edit) during the attempt.
    $due = now()->addMinutes(10)->startOfSecond();
    $exam->forceFill(['due_date' => $due])->save();

    // Inside the network grace after the due date: still accepted as a draft.
    $this->travelTo($due->copy()->addSeconds(ExamAttemptService::GRACE_SECONDS - 5));
    $this->postJson(route('assignments.draft', F::enc($exam->id)), ['answers' => $answers])->assertOk();

    // Past it: drafts refused, and the scheduler submits the draft at the due date.
    $this->travelTo($due->copy()->addMinutes(2));
    $this->postJson(route('assignments.draft', F::enc($exam->id)), ['answers' => $answers])
        ->assertStatus(409)->assertJsonPath('message', 'This assignment is past its due date.');

    expect(app(ExamAttemptService::class)->finalizeExpired())->toBe(1);

    $attempt = integrityAttempt($exam, $this->room['student']);
    expect($attempt->submitted_at->equalTo($due))->toBeTrue()
        ->and($attempt->status)->toBe('approved');
});

test('a submission after the due date uses the saved draft, like an expired timer', function () {
    $exam = F::legacyMcq($this->room['section'], ['category' => 'exam', 'proctoring_enabled' => true, 'duration_minutes' => 60]);
    $this->actingAs($this->room['studentUser']);
    startIntegrityExam($this, $exam)->assertOk();

    $wrong = $exam->questions->mapWithKeys(fn ($q) => [F::enc($q->id) => F::enc($q->choices->firstWhere('is_correct', false)->id)])->all();
    $right = $exam->questions->mapWithKeys(fn ($q) => [F::enc($q->id) => F::enc($q->choices->firstWhere('is_correct', true)->id)])->all();
    $this->postJson(route('assignments.draft', F::enc($exam->id)), ['answers' => $wrong])->assertOk();

    $due = now()->addMinutes(5)->startOfSecond();
    $exam->forceFill(['due_date' => $due])->save();
    $this->travelTo($due->copy()->addMinutes(1));

    $this->postJson(route('assignments.submit.store', F::enc($exam->id)), ['answers' => $right])
        ->assertOk()->assertJsonPath('message', 'Time is up. Your last saved answers were submitted.');

    $attempt = integrityAttempt($exam, $this->room['student']);
    expect($attempt->submitted_at->equalTo($due))->toBeTrue()
        ->and((float) $attempt->grade->raw_score)->toBe(0.0);
});

test('an expired attempt without a draft reports why it closed', function () {
    $exam = F::legacyMcq($this->room['section'], ['category' => 'exam', 'proctoring_enabled' => true, 'duration_minutes' => 60]);
    $this->actingAs($this->room['studentUser']);
    startIntegrityExam($this, $exam)->assertOk();
    $exam->forceFill(['due_date' => now()->addMinutes(5)])->save();
    $this->travelTo(now()->addMinutes(10));

    $this->postJson(route('assignments.submit.store', F::enc($exam->id)), ['answers' => []])
        ->assertStatus(422)->assertJsonPath('message', 'This assignment is past its due date.');
    expect(integrityAttempt($exam, $this->room['student'])->finalized_at)->toBeNull();
});

/*
|--------------------------------------------------------------------------
| M3 / L2 — release policy at the payload level
|--------------------------------------------------------------------------
*/

function automaticMixed($test, array $room): Assignment
{
    return F::createMixed($test, $room, ['questions' => array_slice(F::mixedPayload()['questions'], 0, 3)]);
}

test('scores, answer keys, and per-question results are absent before the grade is released', function () {
    $mixed = automaticMixed($this, $this->room);
    $this->actingAs($this->room['studentUser']);

    $submit = $this->postJson(route('assignments.submit.store', F::enc($mixed->id)), [
        'answers' => F::mixedAnswers($mixed, [0 => ['2', '3'], 1 => 'Manila']),
    ])->assertOk()
        ->assertJsonPath('data.grade.is_released', false)
        ->assertJsonPath('data.grade.raw_score', null)
        ->assertJsonPath('data.grade.percentage', null)
        ->assertJsonPath('data.grade.remarks', null);
    expect(Grade::firstOrFail()->raw_score)->not->toBeNull();

    $attempt = integrityAttempt($mixed, $this->room['student']);
    $props = $this->get(route('submissions.show', F::enc($attempt->id)))->assertOk()->viewData('page')['props'];
    $json = json_encode($props);

    expect($props['answersReleased'])->toBeFalse()
        ->and($props['submission']['grade']['raw_score'])->toBeNull()
        ->and($props['submission']['grade']['remarks'])->toBeNull()
        ->and(collect($props['submission']['questions'])->pluck('result')->filter()->all())->toBe([])
        ->and(collect($props['submission']['questions'])->pluck('correct_answers')->filter()->all())->toBe([])
        ->and(collect($props['submission']['questions'])->pluck('choices')->flatten(1)->pluck('is_correct')->filter(fn ($v) => $v !== null)->all())->toBe([])
        ->and($json)->not->toContain('City of Manila')
        ->and($json)->not->toContain('Automatically graded');

    $list = $this->get(route('student.submissions', F::enc($this->room['section']->id)))->assertOk()->viewData('page')['props'];
    expect(json_encode($list))->not->toContain('"raw_score":"9')->not->toContain('"raw_score":9');
});

test('a future answer release date keeps the key hidden after the grade is released', function () {
    $mixed = automaticMixed($this, $this->room);
    $mixed->forceFill(['answer_release_at' => now()->addDay()])->save();
    $this->actingAs($this->room['studentUser']);

    $this->postJson(route('assignments.submit.store', F::enc($mixed->id)), [
        'answers' => F::mixedAnswers($mixed, [0 => ['2', '3'], 1 => 'Manila']),
    ])->assertOk();
    Grade::query()->update(['is_released' => true]);

    $attempt = integrityAttempt($mixed, $this->room['student']);
    $props = fn () => $this->get(route('submissions.show', F::enc($attempt->id)))->assertOk()->viewData('page')['props'];

    $before = $props();
    expect((float) $before['submission']['grade']['raw_score'])->toBe(6.0)
        ->and($before['answersReleased'])->toBeFalse()
        ->and(collect($before['submission']['questions'])->pluck('result')->filter()->all())->toBe([])
        ->and(json_encode($before))->not->toContain('City of Manila');

    $this->travelTo(now()->addDays(2));
    $after = $props();
    expect($after['answersReleased'])->toBeTrue()
        ->and(json_encode($after))->toContain('City of Manila')
        ->and(collect($after['submission']['questions'])->pluck('result')->filter()->count())->toBe(3);
});

/*
|--------------------------------------------------------------------------
| M2 — structure fingerprint for device backups
|--------------------------------------------------------------------------
*/

test('the structure key is stable and changes when questions or choices change', function () {
    $exam = F::legacyMcq($this->room['section']);
    $this->actingAs($this->room['studentUser']);

    $key = fn () => $this->get(route('assignments.submit', F::enc($exam->id)))->assertOk()->viewData('page')['props']['structure_key'];

    $first = $key();
    expect($key())->toBe($first);

    // Allowed before any submission exists: the faculty adds a choice.
    $exam->questions[0]->choices()->create(['choice_text' => 'Berlin', 'is_correct' => false, 'order' => 2]);
    $afterChoice = $key();
    expect($afterChoice)->not->toBe($first);

    // ...or reorders questions.
    $exam->questions[0]->update(['order' => 5]);
    expect($key())->not->toBe($afterChoice);
});

/*
|--------------------------------------------------------------------------
| L6 — rules use the locked assignment, not the caller's copy
|--------------------------------------------------------------------------
*/

test('submission rules use the assignment as stored, not a stale copy', function () {
    $essay = Assignment::create([
        'section_id' => $this->room['section']->id, 'title' => 'Essay', 'instructions' => 'Write.',
        'type' => 'essay', 'category' => 'activity', 'max_score' => 20, 'is_published' => true,
    ]);
    $stale = Assignment::findOrFail($essay->id);
    $service = app(ExamAttemptService::class);
    $parse = fn (Assignment $locked) => ['content' => 'Answer for '.$locked->type];

    Assignment::whereKey($essay->id)->update(['due_date' => now()->subMinute()]);
    expect($service->submit($stale, $this->room['student'], $parse)['error'])->toBe('This assignment is past its due date.');

    Assignment::whereKey($essay->id)->update(['due_date' => null, 'is_published' => false]);
    expect($service->submit($stale, $this->room['student'], $parse)['error'])->toBe('This assessment is no longer available.');

    Assignment::whereKey($essay->id)->update(['is_published' => true]);
    $result = $service->submit($stale, $this->room['student'], $parse);
    expect($result['error'])->toBeNull()
        ->and($result['submission']->content)->toBe('Answer for essay');
});

test('drafts use the assignment as stored, not a stale copy', function () {
    $exam = legacyTextExam($this->room, 'essay');
    $this->actingAs($this->room['studentUser']);
    startIntegrityExam($this, $exam)->assertOk();

    $stale = Assignment::findOrFail($exam->id);
    // The stored row is no longer a timed exam (M-C: exams are timed by category).
    Assignment::whereKey($exam->id)->update(['category' => 'activity']);

    $result = app(ExamAttemptService::class)->saveDraft($stale, $this->room['student'], fn () => ['content' => 'x']);
    expect($result['error'])->not->toBeNull()
        ->and(integrityAttempt($exam, $this->room['student'])->draft)->toBeNull();
});

/*
|--------------------------------------------------------------------------
| M4 / L3 / H2 — migration guard, index, scheduler
|--------------------------------------------------------------------------
*/

test('rolling back the draft migration is refused while unsubmitted drafts exist', function () {
    $exam = legacyTextExam($this->room, 'essay');
    $this->actingAs($this->room['studentUser']);
    startIntegrityExam($this, $exam)->assertOk();
    $this->postJson(route('assignments.draft', F::enc($exam->id)), ['content' => 'Unsubmitted work in progress.'])->assertOk();

    $migration = require database_path('migrations/2026_12_02_100003_add_draft_and_finalization_to_submissions.php');

    expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'saved answers that are not submitted yet');
    expect(Schema::hasColumns('submissions', ['draft', 'draft_saved_at', 'finalized_at']))->toBeTrue()
        ->and(DB::table('submissions')->whereNotNull('draft')->count())->toBe(1);
});

test('rolling back is refused while mixed assessments exist', function (string $file) {
    F::createMixed($this, $this->room);
    $migration = require database_path("migrations/{$file}.php");

    expect(fn () => $migration->down())->toThrow(RuntimeException::class);
    expect(Schema::hasTable('submission_question_results'))->toBeTrue()
        ->and(Schema::hasColumn('assignment_questions', 'answer_config'))->toBeTrue();
})->with([
    '2026_12_02_100001_add_type_and_answer_config_to_assignment_questions',
    '2026_12_02_100002_add_mixed_type_to_assignments',
    '2026_12_02_100003_add_draft_and_finalization_to_submissions',
    '2026_12_02_100004_create_submission_question_results_table',
]);

test('per-question results are indexed by question', function () {
    $indexed = collect(Schema::getIndexes('submission_question_results'))
        ->contains(fn (array $index) => $index['columns'] === ['question_id']);

    expect($indexed)->toBeTrue();
});

test('the finalizer is scheduled every minute on one server without overlapping', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event) => str_contains((string) $event->command, 'assessments:finalize-expired'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('* * * * *')
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->onOneServer)->toBeTrue();
});
