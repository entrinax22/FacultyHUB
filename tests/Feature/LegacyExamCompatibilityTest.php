<?php

use App\Models\Assignment;
use App\Models\Submission;
use App\Services\ExamAttemptService;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\AssessmentFixtures as F;

/*
 * Exams created before the time-limit rule may have no duration. They run as
 * timed exam attempts (start, autosave, one submission) without a timer; a
 * due date, when set, is their deadline. New Exams still need a time limit.
 */

beforeEach(function () {
    $this->room = F::classroom('LX');
});

function legacyExam(array $room, array $overrides = []): Assignment
{
    // Inserted directly: the current validation would refuse this record.
    return Assignment::create(array_merge([
        'section_id' => $room['section']->id, 'title' => 'Legacy exam', 'instructions' => 'Answer.',
        'type' => 'essay', 'category' => 'exam', 'max_score' => 20, 'is_published' => true,
        'proctoring_enabled' => false, 'duration_minutes' => null,
    ], $overrides));
}

function legacyAttempt(Assignment $exam, array $room): ?Submission
{
    return Submission::where('assignment_id', $exam->id)->where('student_id', $room['student']->id)->first();
}

function legacyStart($test, Assignment $exam)
{
    return $test->postJson(route('assignments.start', F::enc($exam->id)), ['terms_accepted' => true]);
}

test('a legacy exam without a time limit or due date can be started, resumed, autosaved, and submitted', function () {
    $exam = legacyExam($this->room);
    $this->actingAs($this->room['studentUser']);

    legacyStart($this, $exam)->assertOk()->assertJsonPath('message', 'Exam started.');
    $attempt = legacyAttempt($exam, $this->room);
    expect($attempt->started_at)->not->toBeNull()
        ->and($attempt->expires_at)->toBeNull();

    // Reload/resume: the attempt is started, with no invented end time.
    $this->get(route('assignments.submit', F::enc($exam->id)))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('exam.started_at', $attempt->started_at->toIso8601String())
            ->where('exam.expires_at', null)
            ->where('exam.proctoring_enabled', false));

    $this->postJson(route('assignments.draft', F::enc($exam->id)), ['content' => 'Draft answer text.'])->assertOk();

    // Time passing alone never closes it.
    $this->travel(3)->days();
    expect(app(ExamAttemptService::class)->finalizeExpired())->toBe(0);

    $this->postJson(route('assignments.submit.store', F::enc($exam->id)), ['content' => 'Final legacy answer.'])->assertOk();

    $attempt->refresh();
    expect($attempt->finalized_at)->not->toBeNull()
        ->and($attempt->content)->toBe('Final legacy answer.');

    // One attempt.
    $this->postJson(route('assignments.submit.store', F::enc($exam->id)), ['content' => 'A second try.'])
        ->assertUnprocessable();
    expect($attempt->fresh()->content)->toBe('Final legacy answer.');
});

test('repeated start requests reuse the same legacy attempt', function () {
    $exam = legacyExam($this->room);
    $this->actingAs($this->room['studentUser']);

    legacyStart($this, $exam)->assertOk();
    $startedAt = legacyAttempt($exam, $this->room)->started_at;
    $this->travel(5)->minutes();
    legacyStart($this, $exam)->assertOk();

    expect(Submission::where('assignment_id', $exam->id)->count())->toBe(1)
        ->and(legacyAttempt($exam, $this->room)->started_at->equalTo($startedAt))->toBeTrue();
});

test('a legacy exam with a due date uses the due date as its deadline', function () {
    $exam = legacyExam($this->room, ['due_date' => now()->addHour()]);
    $this->actingAs($this->room['studentUser']);

    legacyStart($this, $exam)->assertOk();
    $attempt = legacyAttempt($exam, $this->room);
    expect($attempt->expires_at)->toBeNull();

    $this->get(route('assignments.submit', F::enc($exam->id)))
        ->assertInertia(fn (Assert $page) => $page->where('exam.expires_at', null));

    $this->postJson(route('assignments.draft', F::enc($exam->id)), ['content' => 'Saved before the due date.'])->assertOk();

    $this->travel(61)->minutes();

    $this->postJson(route('assignments.draft', F::enc($exam->id)), ['content' => 'Too late.'])
        ->assertStatus(409);

    // A late submit hands in what the server last saved, dated at the due date.
    $this->postJson(route('assignments.submit.store', F::enc($exam->id)), ['content' => 'New text after the due date.'])
        ->assertOk();

    $attempt->refresh();
    expect($attempt->content)->toBe('Saved before the due date.')
        ->and($attempt->submitted_at->equalTo($exam->due_date))->toBeTrue();
});

test('a legacy exam past its due date is finalized by the scheduler', function () {
    $exam = legacyExam($this->room, ['due_date' => now()->addHour()]);
    $this->actingAs($this->room['studentUser']);
    legacyStart($this, $exam)->assertOk();

    $this->travel(61)->minutes();

    expect(app(ExamAttemptService::class)->finalizeExpired())->toBe(1)
        ->and(legacyAttempt($exam, $this->room)->finalized_at)->not->toBeNull();
});

test('a timed exam keeps its time limit and expiry', function () {
    $exam = legacyExam($this->room, ['duration_minutes' => 30, 'proctoring_enabled' => true]);
    $this->actingAs($this->room['studentUser']);

    legacyStart($this, $exam)->assertOk()->assertJsonPath('message', 'Exam started. Your attempt is being monitored.');
    $attempt = legacyAttempt($exam, $this->room);
    expect($attempt->expires_at->equalTo($attempt->started_at->copy()->addMinutes(30)))->toBeTrue();

    $this->get(route('assignments.submit', F::enc($exam->id)))
        ->assertInertia(fn (Assert $page) => $page
            ->where('exam.expires_at', $attempt->expires_at->toIso8601String())
            ->where('exam.proctoring_enabled', true));

    $this->travel(31)->minutes();

    $this->postJson(route('assignments.draft', F::enc($exam->id)), ['content' => 'After time ran out.'])
        ->assertStatus(409);
    $this->postJson(route('assignments.submit.store', F::enc($exam->id)), ['content' => 'After time ran out.'])
        ->assertUnprocessable();
});

test('an unmonitored timed exam does not claim monitoring', function () {
    $exam = legacyExam($this->room, ['duration_minutes' => 30]);
    $this->actingAs($this->room['studentUser']);

    legacyStart($this, $exam)->assertOk()->assertJsonPath('message', 'Exam started.');
});

test('with attempts, a legacy exam keeps safe edits and locks timing', function () {
    $exam = legacyExam($this->room, ['due_date' => now()->addDay()]);
    $this->actingAs($this->room['studentUser']);
    legacyStart($this, $exam)->assertOk();
    $this->actingAs($this->room['faculty']);
    $newDue = now()->addDays(3)->startOfMinute();

    $this->putJson(route('assignments.update', F::enc($exam->id)), F::payloadFromStored($exam, [
        'title' => 'Renamed legacy exam', 'due_date' => $newDue->toIso8601String(),
    ]))->assertOk();

    $fresh = $exam->fresh();
    expect($fresh->title)->toBe('Renamed legacy exam')
        ->and($fresh->due_date->equalTo($newDue))->toBeTrue()
        ->and($fresh->duration_minutes)->toBeNull();

    $this->putJson(route('assignments.update', F::enc($exam->id)), F::payloadFromStored($exam, ['duration_minutes' => 30]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('duration_minutes');
    $this->putJson(route('assignments.update', F::enc($exam->id)), F::payloadFromStored($exam, ['proctoring_enabled' => true]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('proctoring_enabled');

    expect($exam->fresh()->only(['duration_minutes', 'proctoring_enabled']))
        ->toBe(['duration_minutes' => null, 'proctoring_enabled' => false]);
});

test('without attempts, editing a legacy exam still requires a time limit', function () {
    $exam = legacyExam($this->room);

    $this->actingAs($this->room['faculty'])
        ->putJson(route('assignments.update', F::enc($exam->id)), F::payloadFromStored($exam, ['title' => 'Renamed']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('duration_minutes');

    $this->putJson(route('assignments.update', F::enc($exam->id)), F::payloadFromStored($exam, ['duration_minutes' => 45]))
        ->assertOk();
    expect($exam->fresh()->duration_minutes)->toBe(45);
});

test('a new exam still requires a time limit', function () {
    $this->actingAs($this->room['faculty'])
        ->postJson(route('sections.assignments.store', F::enc($this->room['section']->id)), [
            'title' => 'New exam', 'instructions' => 'Answer.', 'type' => 'essay', 'category' => 'exam',
            'max_score' => 20, 'is_published' => true, 'proctoring_enabled' => false,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('duration_minutes');
});
