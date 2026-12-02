<?php

use App\Models\Assignment;
use App\Models\Grade;
use App\Models\Submission;
use App\Services\ExamAttemptService;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\AssessmentFixtures as F;

beforeEach(function () {
    $this->room = F::classroom('EX');
    $this->exam = F::legacyMcq($this->room['section'], [
        'title' => 'Timed exam', 'category' => 'exam',
        'proctoring_enabled' => true, 'duration_minutes' => 30,
    ]);
    $this->actingAs($this->room['studentUser']);
});

function startAttempt($test, Assignment $exam)
{
    return $test->postJson(route('assignments.start', F::enc($exam->id)), ['terms_accepted' => true]);
}

function answersFor(Assignment $exam, bool $allCorrect = true): array
{
    return $exam->questions->mapWithKeys(fn ($q) => [
        F::enc($q->id) => F::enc($q->choices->firstWhere('is_correct', $allCorrect)->id),
    ])->all();
}

function attemptOf(Assignment $exam, $student): ?Submission
{
    return Submission::where('assignment_id', $exam->id)->where('student_id', $student->id)->first();
}

test('drafts are refused before the exam is started', function () {
    $this->postJson(route('assignments.draft', F::enc($this->exam->id)), ['answers' => answersFor($this->exam)])
        ->assertStatus(422);

    expect(attemptOf($this->exam, $this->room['student']))->toBeNull();
});

test('a started attempt saves drafts without submitting', function () {
    startAttempt($this, $this->exam)->assertOk()->assertJsonStructure(['data' => ['server_now', 'expires_at']]);

    $this->postJson(route('assignments.draft', F::enc($this->exam->id)), ['answers' => answersFor($this->exam)])
        ->assertOk()
        ->assertJsonPath('success', true);

    $attempt = attemptOf($this->exam, $this->room['student']);
    expect($attempt->draft['answers'])->toHaveCount(2)
        ->and($attempt->draft_saved_at)->not->toBeNull()
        ->and($attempt->finalized_at)->toBeNull()
        ->and($attempt->status)->toBe('pending')
        ->and(Grade::count())->toBe(0);
});

test('drafts reject answers that do not belong to the exam', function () {
    startAttempt($this, $this->exam)->assertOk();
    $other = F::legacyMcq($this->room['section'], ['title' => 'Other']);
    $foreign = [F::enc($other->questions[0]->id) => F::enc($other->questions[0]->choices[0]->id)];

    $this->postJson(route('assignments.draft', F::enc($this->exam->id)), ['answers' => $foreign])->assertStatus(422);
});

test('a student who is not enrolled cannot save drafts or submit', function () {
    $outsider = F::classroom('OUT');
    $this->actingAs($outsider['studentUser']);

    $this->postJson(route('assignments.draft', F::enc($this->exam->id)), ['answers' => []])->assertForbidden();
    $this->postJson(route('assignments.submit.store', F::enc($this->exam->id)), ['answers' => answersFor($this->exam)])->assertForbidden();
});

test('legacy MCQ scoring is unchanged and allows a partially answered submission', function () {
    startAttempt($this, $this->exam)->assertOk();
    $first = $this->exam->questions[0];

    $this->postJson(route('assignments.submit.store', F::enc($this->exam->id)), [
        'answers' => [F::enc($first->id) => F::enc($first->choices->firstWhere('is_correct', true)->id)],
    ])->assertOk();

    $attempt = attemptOf($this->exam, $this->room['student']);
    expect($attempt->status)->toBe('approved')
        ->and($attempt->finalized_at)->not->toBeNull()
        ->and($attempt->answers)->toBe([$first->id => $first->choices->firstWhere('is_correct', true)->id])
        ->and((float) $attempt->grade->raw_score)->toBe(5.0)
        ->and($attempt->grade->remarks)->toBe('1/2 correct answers')
        ->and((bool) $attempt->grade->is_released)->toBeFalse();
});

test('a second submission after approval is refused and creates no second grade', function () {
    startAttempt($this, $this->exam)->assertOk();
    $this->postJson(route('assignments.submit.store', F::enc($this->exam->id)), ['answers' => answersFor($this->exam)])->assertOk();
    $this->postJson(route('assignments.submit.store', F::enc($this->exam->id)), ['answers' => answersFor($this->exam, false)])
        ->assertStatus(422);

    expect(Submission::where('assignment_id', $this->exam->id)->count())->toBe(1)
        ->and(Grade::count())->toBe(1)
        ->and((float) Grade::first()->raw_score)->toBe(10.0);
});

test('a submission that arrives within the network grace period is accepted', function () {
    startAttempt($this, $this->exam)->assertOk();
    $this->travelTo(attemptOf($this->exam, $this->room['student'])->expires_at->addSeconds(ExamAttemptService::GRACE_SECONDS - 5));

    $this->postJson(route('assignments.submit.store', F::enc($this->exam->id)), ['answers' => answersFor($this->exam)])->assertOk();
    expect(attemptOf($this->exam, $this->room['student'])->status)->toBe('approved');
});

test('after the grace period new answers are refused and the saved draft is submitted instead', function () {
    startAttempt($this, $this->exam)->assertOk();
    $this->postJson(route('assignments.draft', F::enc($this->exam->id)), ['answers' => answersFor($this->exam, false)])->assertOk();
    $expiresAt = attemptOf($this->exam, $this->room['student'])->expires_at;
    $this->travelTo($expiresAt->copy()->addMinutes(5));

    // Late request with different (all correct) answers: ignored.
    $this->postJson(route('assignments.submit.store', F::enc($this->exam->id)), ['answers' => answersFor($this->exam)])
        ->assertOk()
        ->assertJsonPath('message', 'Time is up. Your last saved answers were submitted.');

    $attempt = attemptOf($this->exam, $this->room['student']);
    expect((float) $attempt->grade->raw_score)->toBe(0.0)
        ->and($attempt->submitted_at->equalTo($expiresAt))->toBeTrue()
        ->and($attempt->proctoringEvents()->where('event_type', 'auto_submitted')->count())->toBe(1);
});

test('after the grace period an attempt without a draft keeps the legacy expired response', function () {
    startAttempt($this, $this->exam)->assertOk();
    $this->travelTo(now()->addHour());

    $this->postJson(route('assignments.submit.store', F::enc($this->exam->id)), ['answers' => answersFor($this->exam)])
        ->assertStatus(422)
        ->assertJsonPath('message', 'Your exam time has expired.');
    expect(attemptOf($this->exam, $this->room['student'])->finalized_at)->toBeNull();
});

test('drafts are refused once time and grace are over', function () {
    startAttempt($this, $this->exam)->assertOk();
    $this->travelTo(now()->addHour());

    $this->postJson(route('assignments.draft', F::enc($this->exam->id)), ['answers' => answersFor($this->exam)])
        ->assertStatus(409)
        ->assertJsonPath('data.expired', true);
});

test('an attempt abandoned at expiry is finalized once when the student returns', function () {
    startAttempt($this, $this->exam)->assertOk();
    $this->postJson(route('assignments.draft', F::enc($this->exam->id)), ['answers' => answersFor($this->exam)])->assertOk();
    $this->travelTo(now()->addHour());

    $this->get(route('assignments.submit', F::enc($this->exam->id)))->assertOk();
    $this->get(route('assignments.submit', F::enc($this->exam->id)))->assertOk();

    $attempt = attemptOf($this->exam, $this->room['student']);
    expect($attempt->status)->toBe('approved')
        ->and((float) $attempt->grade->raw_score)->toBe(10.0)
        ->and(Grade::count())->toBe(1)
        ->and($attempt->proctoringEvents()->where('event_type', 'auto_submitted')->count())->toBe(1);
});

test('the scheduled command finalizes expired drafts exactly once', function () {
    startAttempt($this, $this->exam)->assertOk();
    $this->postJson(route('assignments.draft', F::enc($this->exam->id)), ['answers' => answersFor($this->exam)])->assertOk();

    // Still running: nothing to do.
    Artisan::call('assessments:finalize-expired');
    expect(attemptOf($this->exam, $this->room['student'])->finalized_at)->toBeNull();

    $this->travelTo(now()->addHour());
    expect(app(ExamAttemptService::class)->finalizeExpired())->toBe(1)
        ->and(app(ExamAttemptService::class)->finalizeExpired())->toBe(0)
        ->and(Grade::count())->toBe(1);
});

test('the student page restores the unsubmitted draft and reports server time', function () {
    startAttempt($this, $this->exam)->assertOk();
    $this->postJson(route('assignments.draft', F::enc($this->exam->id)), ['answers' => answersFor($this->exam)])->assertOk();

    $response = $this->get(route('assignments.submit', F::enc($this->exam->id)))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('existing.draft.answers', 2)
            ->has('exam.server_now')
            ->where('exam.grace_seconds', ExamAttemptService::GRACE_SECONDS));

    // The restored answers must use the same encrypted ids as the questions
    // and choices in this response, or the page cannot show them.
    $props = $response->viewData('page')['props'];
    $answers = $props['existing']['draft']['answers'];

    foreach ($props['assignment']['questions'] as $question) {
        expect($answers)->toHaveKey($question['id'])
            ->and(array_column($question['choices'], 'id'))->toContain($answers[$question['id']]);
    }
});

test('essay and code workflows still submit as before', function () {
    $essay = Assignment::create([
        'section_id' => $this->room['section']->id, 'title' => 'Essay', 'instructions' => 'Write.',
        'type' => 'essay', 'category' => 'activity', 'max_score' => 20, 'is_published' => true,
    ]);
    $code = Assignment::create([
        'section_id' => $this->room['section']->id, 'title' => 'Code', 'instructions' => 'Code.',
        'type' => 'code', 'category' => 'activity', 'max_score' => 20, 'is_published' => true, 'language' => 'python',
    ]);

    $this->postJson(route('assignments.submit.store', F::enc($essay->id)), ['content' => 'short'])->assertStatus(422);
    $this->postJson(route('assignments.submit.store', F::enc($essay->id)), ['content' => 'A sufficiently long essay answer.'])->assertOk();
    $this->postJson(route('assignments.submit.store', F::enc($code->id)), ['content' => 'print(1)'])->assertOk();

    expect(attemptOf($essay, $this->room['student'])->status)->toBe('pending')
        ->and(attemptOf($essay, $this->room['student'])->finalized_at)->not->toBeNull()
        ->and(attemptOf($code, $this->room['student'])->content)->toBe('print(1)')
        ->and(Grade::count())->toBe(0);
});
