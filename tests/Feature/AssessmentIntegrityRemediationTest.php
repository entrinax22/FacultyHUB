<?php

use App\Models\Assignment;
use App\Models\Grade;
use App\Models\Student;
use App\Models\Submission;
use App\Services\ExamAttemptService;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\AssessmentFixtures as F;

/*
 * Remediation of the final audit: M-A (grading unsubmitted attempts),
 * M-B (exam settings after attempts), M-C (timing rule), L-a (re-approval
 * and release), L-b (attempts without a draft), L-c (late monitoring
 * events), L-d (updates read the locked row).
 */

beforeEach(function () {
    $this->room = F::classroom('RM');
});

function remediationAttempt(Assignment $assignment, Student $student): ?Submission
{
    return Submission::where('assignment_id', $assignment->id)->where('student_id', $student->id)->first();
}

function remediationTextAssignment(array $room, array $overrides = []): Assignment
{
    return Assignment::create(array_merge([
        'section_id' => $room['section']->id, 'title' => 'Essay', 'instructions' => 'Answer.',
        'type' => 'essay', 'category' => 'exam', 'max_score' => 20, 'is_published' => true,
        'proctoring_enabled' => true, 'duration_minutes' => 30,
    ], $overrides));
}

function remediationStart($test, Assignment $assignment)
{
    return $test->postJson(route('assignments.start', F::enc($assignment->id)), ['terms_accepted' => true]);
}

/** Store payload for a new assignment in the room's section. */
function remediationStore($test, array $room, array $overrides = [])
{
    return $test->postJson(route('sections.assignments.store', F::enc($room['section']->id)), array_merge([
        'title' => 'New assessment', 'instructions' => 'Answer every question.', 'type' => 'essay',
        'category' => 'activity', 'max_score' => 20, 'is_published' => true,
        'proctoring_enabled' => false, 'duration_minutes' => null,
    ], $overrides));
}

/*
|--------------------------------------------------------------------------
| M-A — only submitted work can be graded
|--------------------------------------------------------------------------
*/

test('faculty cannot approve a legacy exam attempt that is still in progress', function (string $type) {
    $exam = remediationTextAssignment($this->room, ['type' => $type, 'language' => $type === 'code' ? 'python' : null]);
    $this->actingAs($this->room['studentUser']);
    remediationStart($this, $exam)->assertOk();
    $attempt = remediationAttempt($exam, $this->room['student']);

    $this->actingAs($this->room['faculty'])
        ->postJson(route('submissions.approve', F::enc($attempt->id)), ['raw_score' => 15])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('submission');

    expect($attempt->fresh()->status)->toBe('pending')
        ->and($attempt->fresh()->finalized_at)->toBeNull()
        ->and(Grade::where('submission_id', $attempt->id)->exists())->toBeFalse();

    // The student can still submit their own attempt afterwards.
    $this->actingAs($this->room['studentUser'])
        ->postJson(route('assignments.submit.store', F::enc($exam->id)), ['content' => 'My finished answer text.'])
        ->assertOk();
})->with(['essay', 'code']);

test('submitted legacy essay and code work remains gradable', function (string $type) {
    $assignment = remediationTextAssignment($this->room, [
        'type' => $type, 'category' => 'activity', 'proctoring_enabled' => false, 'duration_minutes' => null,
        'language' => $type === 'code' ? 'python' : null,
    ]);

    $this->actingAs($this->room['studentUser'])
        ->postJson(route('assignments.submit.store', F::enc($assignment->id)), ['content' => 'print("submitted work")'])
        ->assertOk();
    $submission = remediationAttempt($assignment, $this->room['student']);

    $this->actingAs($this->room['faculty'])
        ->postJson(route('submissions.approve', F::enc($submission->id)), ['raw_score' => 17, 'remarks' => 'Good.'])
        ->assertOk()
        ->assertJsonPath('data.status', 'approved');

    expect((float) Grade::where('submission_id', $submission->id)->value('raw_score'))->toBe(17.0);
})->with(['essay', 'code']);

test('an expired attempt is submitted from its draft before faculty grade it', function () {
    $exam = remediationTextAssignment($this->room);
    $this->actingAs($this->room['studentUser']);
    remediationStart($this, $exam)->assertOk();
    $this->postJson(route('assignments.draft', F::enc($exam->id)), ['content' => 'Saved before time ran out.'])->assertOk();
    $attempt = remediationAttempt($exam, $this->room['student']);

    $this->travel(31)->minutes();

    $this->actingAs($this->room['faculty'])
        ->postJson(route('submissions.approve', F::enc($attempt->id)), ['raw_score' => 12])
        ->assertOk();

    $attempt->refresh();
    expect($attempt->finalized_at)->not->toBeNull()
        ->and($attempt->content)->toBe('Saved before time ran out.')
        ->and($attempt->status)->toBe('approved');
});

/*
|--------------------------------------------------------------------------
| M-B — exam settings are fixed once attempts exist
|--------------------------------------------------------------------------
*/

test('protected exam settings cannot change after an attempt starts', function (array $change, string $field) {
    $exam = F::legacyMcq($this->room['section'], [
        'category' => 'exam', 'proctoring_enabled' => true, 'duration_minutes' => 30, 'allow_question_skipping' => false,
    ]);
    $this->actingAs($this->room['studentUser']);
    remediationStart($this, $exam)->assertOk();
    $before = $exam->fresh()->only(['category', 'proctoring_enabled', 'duration_minutes', 'allow_question_skipping']);

    $this->actingAs($this->room['faculty'])
        ->putJson(route('assignments.update', F::enc($exam->id)), F::payloadFromStored($exam, $change))
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);

    expect($exam->fresh()->only(array_keys($before)))->toBe($before);
})->with([
    'monitoring off' => [['proctoring_enabled' => false], 'proctoring_enabled'],
    'time limit' => [['duration_minutes' => 45], 'duration_minutes'],
    'question skipping' => [['allow_question_skipping' => true], 'allow_question_skipping'],
    'question shuffling' => [['shuffle_questions' => true], 'shuffle_questions'],
]);

test('an essay exam cannot become untimed after an attempt starts', function () {
    $exam = remediationTextAssignment($this->room, ['proctoring_enabled' => false]);
    $this->actingAs($this->room['studentUser']);
    remediationStart($this, $exam)->assertOk();

    $this->actingAs($this->room['faculty'])
        ->putJson(route('assignments.update', F::enc($exam->id)), F::payloadFromStored($exam, ['category' => 'activity']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('category');

    expect($exam->fresh()->category)->toBe('exam');
});

test('safe fields stay editable after attempts exist', function () {
    $exam = F::legacyMcq($this->room['section'], [
        'category' => 'exam', 'proctoring_enabled' => true, 'duration_minutes' => 30, 'due_date' => now()->addDay(),
    ]);
    $this->actingAs($this->room['studentUser']);
    remediationStart($this, $exam)->assertOk();
    $newDue = now()->addDays(2)->startOfMinute();

    $this->actingAs($this->room['faculty'])
        ->putJson(route('assignments.update', F::enc($exam->id)), F::payloadFromStored($exam, [
            'title' => 'Renamed exam', 'instructions' => 'Updated instructions.', 'due_date' => $newDue->toIso8601String(),
        ]))
        ->assertOk();

    $fresh = $exam->fresh();
    expect($fresh->title)->toBe('Renamed exam')
        ->and($fresh->due_date->equalTo($newDue))->toBeTrue()
        ->and($fresh->duration_minutes)->toBe(30)
        ->and($fresh->proctoring_enabled)->toBeTrue();
});

test('a stored time limit that was never enforced does not block edits', function () {
    // Legacy row: an untimed activity that still carries a duration.
    $activity = remediationTextAssignment($this->room, ['category' => 'activity', 'proctoring_enabled' => true, 'duration_minutes' => 40]);
    Submission::create([
        'assignment_id' => $activity->id, 'student_id' => $this->room['student']->id, 'status' => 'pending',
        'content' => 'Submitted essay text.', 'submitted_at' => now(), 'finalized_at' => now(),
    ]);

    $this->actingAs($this->room['faculty'])
        ->putJson(route('assignments.update', F::enc($activity->id)), F::payloadFromStored($activity, ['title' => 'Renamed']))
        ->assertOk();

    expect($activity->fresh()->title)->toBe('Renamed');
});

test('an attempt started during the edit still blocks protected changes', function () {
    $exam = F::legacyMcq($this->room['section'], ['category' => 'exam', 'proctoring_enabled' => true, 'duration_minutes' => 30]);
    $student = $this->room['student'];
    $fired = false;

    // A student starts between the faculty loading the form and the save
    // taking its lock: the check must see the new attempt.
    Event::listen(TransactionBeginning::class, function () use (&$fired, $exam, $student) {
        if ($fired) {
            return;
        }

        $fired = true;
        Submission::create([
            'assignment_id' => $exam->id, 'student_id' => $student->id, 'status' => 'pending',
            'started_at' => now(), 'terms_accepted_at' => now(), 'expires_at' => now()->addMinutes(30),
        ]);
    });

    $this->actingAs($this->room['faculty'])
        ->putJson(route('assignments.update', F::enc($exam->id)), F::payloadFromStored($exam, ['duration_minutes' => 90]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('duration_minutes');

    expect($fired)->toBeTrue()
        ->and($exam->fresh()->duration_minutes)->toBe(30);
});

/*
|--------------------------------------------------------------------------
| L-d — updates use the locked row, not the copy loaded earlier
|--------------------------------------------------------------------------
*/

test('an update keeps values written concurrently instead of a stale copy', function () {
    $exam = F::legacyMcq($this->room['section'], [
        'category' => 'exam', 'proctoring_enabled' => true, 'duration_minutes' => 30, 'allow_question_skipping' => false,
    ]);
    $fired = false;

    Event::listen(TransactionBeginning::class, function () use (&$fired, $exam) {
        if (! $fired) {
            $fired = true;
            DB::table('assignments')->where('id', $exam->id)->update(['allow_question_skipping' => true]);
        }
    });

    // The form does not send the skipping setting, so the stored value applies.
    $this->actingAs($this->room['faculty'])
        ->putJson(route('assignments.update', F::enc($exam->id)), F::payloadFromStored($exam, ['title' => 'Edited title']))
        ->assertOk();

    $fresh = $exam->fresh();
    expect($fired)->toBeTrue()
        ->and($fresh->title)->toBe('Edited title')
        ->and($fresh->allow_question_skipping)->toBeTrue();
});

/*
|--------------------------------------------------------------------------
| M-C — one timing rule for validation, storage, runtime, and display
|--------------------------------------------------------------------------
*/

test('an exam needs a time limit even without monitoring', function () {
    $this->actingAs($this->room['faculty']);

    remediationStore($this, $this->room, ['category' => 'exam'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('duration_minutes');
});

test('timing settings are stored only where the server enforces them', function (array $input, bool $timed, ?int $duration, bool $monitoring) {
    $this->actingAs($this->room['faculty']);
    remediationStore($this, $this->room, $input)->assertSuccessful();

    $assignment = Assignment::where('title', 'New assessment')->firstOrFail();
    expect($assignment->isTimedExam())->toBe($timed)
        ->and($assignment->duration_minutes)->toBe($duration)
        ->and($assignment->proctoring_enabled)->toBe($monitoring);
})->with([
    'exam, monitored' => [['category' => 'exam', 'proctoring_enabled' => true, 'duration_minutes' => 30], true, 30, true],
    'exam, not monitored' => [['category' => 'exam', 'duration_minutes' => 25], true, 25, false],
    'activity with a stray time limit' => [['duration_minutes' => 40], false, null, false],
    'activity with stray monitoring' => [['proctoring_enabled' => true, 'duration_minutes' => 40], false, null, false],
]);

test('question-based quizzes are timed only when monitored', function (bool $monitored) {
    $quiz = F::legacyMcq($this->room['section'], ['proctoring_enabled' => $monitored, 'duration_minutes' => 20]);
    $this->actingAs($this->room['studentUser']);

    remediationStart($this, $quiz)->assertStatus($monitored ? 200 : 404);
    expect($quiz->fresh()->enforcedDurationMinutes())->toBe($monitored ? 20 : null);
})->with([true, false]);

test('an unmonitored exam is timed by the server', function () {
    $exam = remediationTextAssignment($this->room, ['proctoring_enabled' => false, 'duration_minutes' => 30]);
    $this->actingAs($this->room['studentUser']);

    // Answers are not shown or accepted before the attempt starts.
    $this->postJson(route('assignments.submit.store', F::enc($exam->id)), ['content' => 'Answer without starting.'])
        ->assertUnprocessable();

    remediationStart($this, $exam)->assertOk();
    expect(remediationAttempt($exam, $this->room['student'])->expires_at)->not->toBeNull();

    $this->travel(31)->minutes();

    $this->postJson(route('assignments.submit.store', F::enc($exam->id)), ['content' => 'Answer after time ran out.'])
        ->assertUnprocessable();
    expect(remediationAttempt($exam, $this->room['student'])->content)->toBeNull();
});

test('students see only the time limit the server enforces', function () {
    remediationTextAssignment($this->room, ['title' => 'Timed exam', 'proctoring_enabled' => false, 'duration_minutes' => 30]);
    remediationTextAssignment($this->room, ['title' => 'Plain activity', 'category' => 'activity', 'proctoring_enabled' => true, 'duration_minutes' => 40]);

    $this->actingAs($this->room['studentUser'])
        ->get(route('student.submissions', F::enc($this->room['section']->id)))
        ->assertOk()
        ->assertInertia(function (Assert $page) {
            $byTitle = collect($page->toArray()['props']['assignments'])->keyBy('title');

            expect($byTitle['Timed exam']['duration_minutes'])->toBe(30)
                ->and($byTitle['Timed exam']['is_timed'])->toBeTrue()
                ->and($byTitle['Plain activity']['duration_minutes'])->toBeNull()
                ->and($byTitle['Plain activity']['is_timed'])->toBeFalse();
        });
});

/*
|--------------------------------------------------------------------------
| L-a — a revised grade is never left released
|--------------------------------------------------------------------------
*/

test('re-approving a released grade withdraws it until it is released again', function () {
    $assignment = remediationTextAssignment($this->room, ['category' => 'activity', 'proctoring_enabled' => false, 'duration_minutes' => null]);
    $this->actingAs($this->room['studentUser'])
        ->postJson(route('assignments.submit.store', F::enc($assignment->id)), ['content' => 'Original essay text.'])
        ->assertOk();
    $submission = remediationAttempt($assignment, $this->room['student']);

    $this->actingAs($this->room['faculty']);
    $this->postJson(route('submissions.approve', F::enc($submission->id)), ['raw_score' => 10])->assertOk();
    $this->postJson(route('grades.release'), ['assignment_id' => F::enc($assignment->id)])->assertOk();
    expect(Grade::where('submission_id', $submission->id)->value('is_released'))->toBeTruthy();

    $this->postJson(route('submissions.approve', F::enc($submission->id)), ['raw_score' => 18])
        ->assertOk()
        ->assertJsonPath('data.grade.is_released', false);

    $this->actingAs($this->room['studentUser'])
        ->get(route('submissions.show', F::enc($submission->id)))
        ->assertInertia(fn (Assert $page) => $page
            ->where('submission.grade.raw_score', null)
            ->where('submission.grade.is_released', false));
});

/*
|--------------------------------------------------------------------------
| L-b — attempts that never autosaved still close
|--------------------------------------------------------------------------
*/

test('an expired attempt without a saved draft is finalized with no answers', function (string $type, string $status) {
    $exam = $type === 'mcq'
        ? F::legacyMcq($this->room['section'], ['category' => 'exam', 'proctoring_enabled' => true, 'duration_minutes' => 30])
        : remediationTextAssignment($this->room);
    $this->actingAs($this->room['studentUser']);
    remediationStart($this, $exam)->assertOk();
    $attempt = remediationAttempt($exam, $this->room['student']);

    $this->travel(31)->minutes();

    expect(app(ExamAttemptService::class)->finalizeExpired())->toBe(1)
        ->and(app(ExamAttemptService::class)->finalizeExpired())->toBe(0);

    $attempt->refresh();
    expect($attempt->finalized_at)->not->toBeNull()
        ->and($attempt->submitted_at->equalTo($attempt->expires_at))->toBeTrue()
        ->and($attempt->status)->toBe($status)
        ->and($attempt->proctoringEvents()->where('event_type', 'auto_submitted')->value('metadata'))
        ->toBe(['reason' => 'time_expired_without_saved_answers']);

    // One attempt: nothing can be submitted afterwards.
    $this->postJson(route('assignments.submit.store', F::enc($exam->id)), ['content' => 'Too late now.'])
        ->assertUnprocessable();
})->with([
    'essay' => ['essay', 'pending'],
    'legacy multiple choice' => ['mcq', 'approved'],
]);

/*
|--------------------------------------------------------------------------
| L-c — monitoring events only for open attempts
|--------------------------------------------------------------------------
*/

test('monitoring events are refused once the attempt is submitted', function () {
    $exam = remediationTextAssignment($this->room);
    $this->actingAs($this->room['studentUser']);
    remediationStart($this, $exam)->assertOk();
    $attempt = remediationAttempt($exam, $this->room['student']);
    $route = route('submissions.proctoring-events', F::enc($attempt->id));

    $this->postJson($route, ['event_type' => 'tab_hidden'])->assertCreated();
    $this->postJson(route('assignments.submit.store', F::enc($exam->id)), ['content' => 'Final answer text.'])->assertOk();
    $count = $attempt->proctoringEvents()->count();

    $this->postJson($route, ['event_type' => 'tab_visible'])->assertUnprocessable();
    expect($attempt->proctoringEvents()->count())->toBe($count);
});

test('fullscreen denial and recovery events are persisted for an open attempt', function () {
    $exam = remediationTextAssignment($this->room);
    $this->actingAs($this->room['studentUser']);
    remediationStart($this, $exam)->assertOk();
    $attempt = remediationAttempt($exam, $this->room['student']);

    $this->postJson(route('submissions.proctoring-events', F::enc($attempt->id)), [
        'events' => [
            ['event_type' => 'fullscreen_denied', 'metadata' => ['source' => 'start_button']],
            ['event_type' => 'fullscreen_recovered', 'metadata' => ['source' => 'fullscreenchange']],
        ],
    ])->assertCreated()
        ->assertJsonPath('data.stored', 2);

    expect($attempt->proctoringEvents()
        ->whereIn('event_type', ['fullscreen_denied', 'fullscreen_recovered'])
        ->orderBy('event_type')
        ->pluck('event_type')
        ->all())->toBe(['fullscreen_denied', 'fullscreen_recovered']);
});

test('pages allow the camera for this origin so exam permission checks can run', function () {
    $this->actingAs($this->room['studentUser'])
        ->get(route('student.dashboard'))
        ->assertHeader('Permissions-Policy', 'camera=(self), microphone=(), geolocation=()');
});

test('monitoring events are refused after the due date closes the attempt', function () {
    $exam = remediationTextAssignment($this->room, ['due_date' => now()->addHour()]);
    $this->actingAs($this->room['studentUser']);
    remediationStart($this, $exam)->assertOk();
    $attempt = remediationAttempt($exam, $this->room['student']);
    $count = $attempt->proctoringEvents()->count();

    // The timer still runs, but the due date moved earlier and has passed.
    Assignment::whereKey($exam->id)->update(['due_date' => now()->subMinutes(5)]);

    $this->postJson(route('submissions.proctoring-events', F::enc($attempt->id)), ['event_type' => 'tab_hidden'])
        ->assertUnprocessable();
    expect($attempt->proctoringEvents()->count())->toBe($count);
});

test('monitoring events are refused when monitoring is off', function () {
    $exam = remediationTextAssignment($this->room, ['proctoring_enabled' => false]);
    $this->actingAs($this->room['studentUser']);
    remediationStart($this, $exam)->assertOk();
    $attempt = remediationAttempt($exam, $this->room['student']);
    $count = $attempt->proctoringEvents()->count();

    $this->postJson(route('submissions.proctoring-events', F::enc($attempt->id)), ['event_type' => 'tab_hidden'])
        ->assertUnprocessable();
    expect($attempt->proctoringEvents()->count())->toBe($count);
});

test('another student cannot send monitoring events for an attempt', function () {
    $exam = remediationTextAssignment($this->room);
    $this->actingAs($this->room['studentUser']);
    remediationStart($this, $exam)->assertOk();
    $attempt = remediationAttempt($exam, $this->room['student']);
    $other = F::enrollAnotherStudent($this->room['section'], 'RM2');

    $this->actingAs($other['user'])
        ->postJson(route('submissions.proctoring-events', F::enc($attempt->id)), ['event_type' => 'tab_hidden'])
        ->assertForbidden();
});
