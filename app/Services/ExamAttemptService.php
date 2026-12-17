<?php

namespace App\Services;

use App\Models\AiGradingRunSubmission;
use App\Models\AssessmentSession;
use App\Models\Assignment;
use App\Models\AssignmentQuestion;
use App\Models\Grade;
use App\Models\Student;
use App\Models\Submission;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Submission, autosave, and expiry handling for student attempts.
 *
 * The server clock is authoritative. A started attempt closes at its
 * deadline: the earlier of expires_at (start + duration, capped at the due
 * date) and the assignment's current due date. Drafts and final answers are
 * accepted until the deadline plus a short network grace period. After that,
 * the last draft the server accepted becomes the submission (once), and any
 * later answers from the client are refused.
 *
 * A finalized attempt is closed for good: drafts are refused (409) and the
 * draft finalizer never touches it again. Mixed assessments and monitored
 * exams also refuse a second final submission. Legacy essay and code
 * assignments that are not exams keep their resubmit-until-graded rule.
 * Approved or graded submissions are never overwritten.
 *
 * Payload shape (also stored as submissions.draft):
 *   ['content' => string]   essay / code
 *   ['answers' => array]    mcq: {question_id: choice_id}
 *                           mixed: {"version": 2, "answers": {question_id: value}}
 */
class ExamAttemptService
{
    /** Seconds after expires_at during which in-flight requests are still accepted. */
    public const GRACE_SECONDS = 20;

    public const MAX_CONTENT_LENGTH = 65535;

    /** Least time a reopened attempt gets back. */
    public const MIN_REOPEN_MINUTES = 5;

    /** How long a reopened attempt waits for the student to come back. */
    public const REOPEN_WAIT_HOURS = 24;

    public function __construct(private MixedAssessmentGrader $mixed) {}

    /*
    |--------------------------------------------------------------------------
    | Payload parsing
    |--------------------------------------------------------------------------
    */

    /**
     * Final-submission payload with the same rules as before for legacy
     * types. Mixed submissions need at least one answered question.
     *
     * @param  callable(string): ?int  $decrypt
     */
    public function parseSubmission(Assignment $assignment, Request $request, callable $decrypt): array
    {
        return match ($assignment->type) {
            'essay' => ['content' => $request->validate([
                'content' => ['required', 'string', 'min:10'],
            ])['content']],
            'code' => ['content' => $request->validate([
                'content' => ['required', 'string', 'min:1', 'max:'.self::MAX_CONTENT_LENGTH],
            ])['content']],
            'mcq' => ['answers' => $this->parseMcqAnswers(
                $assignment,
                $request->validate([
                    'answers' => ['required', 'array'],
                    'answers.*' => ['required', 'string'],
                ])['answers'],
                $decrypt,
                true
            )],
            'mixed' => $this->parseMixedSubmission($assignment, $request, $decrypt, true),
            default => throw new \InvalidArgumentException('Unsupported assignment type.'),
        };
    }

    /**
     * Draft payload: same formats, but partial and empty answers are fine.
     *
     * @param  callable(string): ?int  $decrypt
     */
    public function parseDraft(Assignment $assignment, Request $request, callable $decrypt): array
    {
        return match ($assignment->type) {
            'essay', 'code' => ['content' => (string) ($request->validate([
                'content' => ['nullable', 'string', 'max:'.self::MAX_CONTENT_LENGTH],
            ])['content'] ?? '')],
            'mcq' => ['answers' => $this->parseMcqAnswers(
                $assignment,
                array_filter(
                    (array) ($request->validate([
                        'answers' => ['nullable', 'array'],
                        'answers.*' => ['nullable', 'string'],
                    ])['answers'] ?? []),
                    fn ($value) => $value !== null && $value !== ''
                ),
                $decrypt,
                false
            )],
            'mixed' => $this->parseMixedSubmission($assignment, $request, $decrypt, false),
            default => throw new \InvalidArgumentException('Unsupported assignment type.'),
        };
    }

    /** @return array<int, int> */
    private function parseMcqAnswers(Assignment $assignment, array $raw, callable $decrypt, bool $legacyAbort): array
    {
        $assignment->loadMissing('questions.choices');
        $questions = $assignment->questions->keyBy('id');
        $answers = [];

        foreach ($raw as $encryptedQuestionId => $encryptedChoiceId) {
            $question = $questions->get($decrypt((string) $encryptedQuestionId));

            if (! $question) {
                $legacyAbort ? abort(422, 'Invalid question.') : throw ValidationException::withMessages(['answers' => 'Invalid question.']);
            }

            $choiceId = $decrypt((string) $encryptedChoiceId);

            if ($choiceId === null || ! $question->choices->contains('id', $choiceId)) {
                $legacyAbort ? abort(422, 'Invalid choice.') : throw ValidationException::withMessages(['answers' => 'Invalid choice.']);
            }

            $answers[$question->id] = $choiceId;
        }

        return $answers;
    }

    private function parseMixedSubmission(Assignment $assignment, Request $request, callable $decrypt, bool $final): array
    {
        $raw = $request->validate(['answers' => ['nullable', 'array']])['answers'] ?? [];
        $assignment->loadMissing('questions.choices');
        $answers = $this->mixed->parseAnswers($assignment, $raw, $decrypt);

        if ($final && $answers === []) {
            throw ValidationException::withMessages([
                'answers' => 'Answer at least one question before submitting.',
            ]);
        }

        return ['answers' => [
            'version' => Submission::ANSWER_FORMAT_VERSION,
            'answers' => $answers,
        ]];
    }

    /*
    |--------------------------------------------------------------------------
    | Clock rules
    |--------------------------------------------------------------------------
    */

    /**
     * When a started attempt closes: the earlier of its expires_at and the
     * assignment's current due date (null when neither is set).
     */
    public function deadline(Submission $submission, Assignment $assignment): ?CarbonInterface
    {
        $expiresAt = $submission->expires_at;
        $dueDate = $assignment->due_date;

        if ($expiresAt === null || $dueDate === null) {
            return $expiresAt ?? $dueDate;
        }

        return $dueDate->lessThan($expiresAt) ? $dueDate : $expiresAt;
    }

    /**
     * expires_at for an attempt started now: start + duration, never later
     * than the due date. Untimed attempts keep a null expires_at (their
     * deadline is the due date itself, see deadline()).
     */
    public function expiryFor(Assignment $assignment, CarbonInterface $startedAt, ?AssessmentSession $lobby = null): ?CarbonInterface
    {
        // A lobby attempt ends with everyone else's, however late it starts.
        $sharedEnd = $lobby?->ends_at;

        if (! $sharedEnd && ! $assignment->duration_minutes) {
            return null;
        }

        $expiresAt = $sharedEnd?->copy() ?? $startedAt->copy()->addMinutes($assignment->duration_minutes);

        return $assignment->due_date && $assignment->due_date->lessThan($expiresAt)
            ? $assignment->due_date
            : $expiresAt;
    }

    public function isPastGrace(Submission $submission, Assignment $assignment): bool
    {
        $deadline = $this->deadline($submission, $assignment);

        return $deadline !== null
            && now()->greaterThan($deadline->copy()->addSeconds(self::GRACE_SECONDS));
    }

    /**
     * The end of an open attempt that still has time left. The browser asks to
     * submit "because time is up"; its clock is not trusted for that.
     */
    public function unexpiredDeadline(Assignment $assignment, Student $student): ?CarbonInterface
    {
        $submission = Submission::query()
            ->where('assignment_id', $assignment->id)
            ->where('student_id', $student->id)
            ->whereNotNull('started_at')
            ->whereNull('finalized_at')
            ->first();

        $deadline = $submission ? $this->deadline($submission, $assignment) : null;

        return $deadline?->greaterThan(now()->addSeconds(5)) ? $deadline : null;
    }

    /** A student asks to take a submitted attempt again. Returns an error, or null. */
    public function requestRetake(Submission $submission, string $reason): ?string
    {
        return DB::transaction(function () use ($submission, $reason) {
            $assignment = Assignment::query()->whereKey($submission->assignment_id)->sharedLock()->firstOrFail();
            $locked = Submission::query()->whereKey($submission->id)->lockForUpdate()->firstOrFail();

            if ($error = $this->retakeBlockedReason($locked, $assignment)) {
                return $error;
            }

            $locked->proctoringEvents()->create([
                'event_type' => 'retake_requested',
                'metadata' => ['reason' => $reason],
            ]);

            return null;
        });
    }

    public function retakeBlockedReason(Submission $submission, Assignment $assignment): ?string
    {
        return match (true) {
            $submission->finalized_at === null || ! $this->isClosed($submission, $assignment) => 'There is nothing to retake yet.',
            ! $assignment->is_published || $assignment->isPastDue() => 'This assessment is closed.',
            $submission->retakeStatus() === 'pending' => 'Your request is already with your teacher.',
            $submission->retakeStatus() === 'declined' => 'Your teacher declined the request.',
            default => null,
        };
    }

    public function declineRetake(Submission $submission, int $teacherId): ?string
    {
        return DB::transaction(function () use ($submission, $teacherId) {
            $locked = Submission::query()->whereKey($submission->id)->lockForUpdate()->firstOrFail();

            if ($locked->retakeStatus() !== 'pending') {
                return 'There is no pending retake request.';
            }

            $locked->proctoringEvents()->create([
                'event_type' => 'retake_declined',
                'metadata' => ['by' => $teacherId],
            ]);

            return null;
        });
    }

    /** Saved answers of an attempt that has not been finalized yet. */
    public function hasUnsubmittedDraft(Submission $submission): bool
    {
        return $submission->finalized_at === null
            && $submission->draft_saved_at !== null
            && is_array($submission->draft);
    }

    /** Approved or graded results are never replaced. */
    public function hasResult(Submission $submission): bool
    {
        return in_array($submission->status, ['approved', 'graded'], true);
    }

    /**
     * Whether this submission can no longer change through the student:
     * graded, or finalized for an assessment that allows one submission.
     */
    public function isClosed(Submission $submission, Assignment $assignment): bool
    {
        return $this->hasResult($submission)
            || ($submission->finalized_at !== null && ($assignment->isMixed() || $assignment->isTimedExam()));
    }

    private function deadlineMessage(Submission $submission, Assignment $assignment): string
    {
        return $assignment->due_date
            && ($submission->expires_at === null || ! $submission->expires_at->lessThan($assignment->due_date))
            ? 'This assignment is past its due date.'
            : 'Your exam time has expired.';
    }

    /*
    |--------------------------------------------------------------------------
    | Submit
    |--------------------------------------------------------------------------
    */

    /**
     * Final submission. Returns ['submission' => ?Submission, 'error' => ?string, 'message' => ?string].
     * Runs in one transaction holding a shared lock on the assignment (so a
     * concurrent structural edit waits) and a row lock on the attempt (so two
     * submits, or a submit and an autosave, cannot interleave).
     *
     * Every rule uses the assignment as re-read under the lock, never the
     * caller's copy. The request payload is parsed (against that locked
     * assignment) only when it is used: once an attempt is past its grace
     * period the saved draft is submitted instead.
     *
     * @param  callable(Assignment): array  $parsePayload
     */
    public function submit(Assignment $assignment, Student $student, callable $parsePayload): array
    {
        return $this->retryOnDuplicate(fn () => DB::transaction(function () use ($assignment, $student, $parsePayload) {
            $assignment = Assignment::query()->whereKey($assignment->id)->sharedLock()->first();

            if (! $assignment || ! $assignment->is_published) {
                return $this->failure('This assessment is no longer available.');
            }

            $existing = Submission::query()
                ->where('assignment_id', $assignment->id)
                ->where('student_id', $student->id)
                ->lockForUpdate()
                ->first();

            if ($existing?->isApproved()) {
                return $this->failure('Your submission has already been graded and approved.');
            }

            if ($existing && $this->hasResult($existing)) {
                return $this->failure('Your submission has already been graded.');
            }

            if ($existing && $this->isClosed($existing, $assignment)) {
                return $this->failure('You have already submitted this assessment.');
            }

            if ($existing) {
                $this->startReopenedClock($existing);
            }

            // A locked student waits for the teacher, unless time is up.
            if ($existing && $existing->lobby?->isLocked($student->id)
                && $this->deadline($existing, $assignment)?->isFuture()) {
                return $this->failure('Your attempt is locked. Wait for your teacher.');
            }

            $message = null;
            $submittedAt = null;
            $payload = null;

            if ($assignment->isTimedExam()) {
                if (! $existing?->started_at) {
                    return $this->failure($assignment->isPastDue()
                        ? 'This assignment is past its due date.'
                        : 'Start the exam before submitting your answers.');
                }

                // A started attempt follows its own deadline (which already
                // includes the due date) plus the network grace period.
                if ($this->isPastGrace($existing, $assignment)) {
                    if (! $this->hasUnsubmittedDraft($existing)) {
                        return $this->failure($this->deadlineMessage($existing, $assignment));
                    }

                    // Too late for new answers: submit what the server last saved.
                    $payload = $existing->draft;
                    $submittedAt = $this->deadline($existing, $assignment);
                    $message = 'Time is up. Your last saved answers were submitted.';
                }
            } elseif ($assignment->isPastDue()) {
                return $this->failure('This assignment is past its due date.');
            }

            $payload ??= $parsePayload($assignment);

            $submission = $existing ?? new Submission([
                'assignment_id' => $assignment->id,
                'student_id' => $student->id,
            ]);

            $this->finalize($submission, $assignment, $payload, $submittedAt);

            if ($message !== null) {
                $submission->proctoringEvents()->create([
                    'event_type' => 'auto_submitted',
                    'metadata' => ['reason' => 'submitted_after_expiry_using_saved_draft'],
                ]);
            }

            return ['submission' => $submission, 'error' => null, 'message' => $message];
        }));
    }

    /*
    |--------------------------------------------------------------------------
    | Drafts
    |--------------------------------------------------------------------------
    */

    /**
     * Save the latest answers of a started, still-open attempt.
     * Returns ['submission' => ?Submission, 'error' => ?string, 'expired' => bool, 'finalized' => bool].
     *
     * Holds the same locks as submit(), so a draft can never land after the
     * attempt was finalized: once finalized (or graded) every draft is
     * refused, even inside the time limit (e.g. a delayed request or a
     * second browser tab). The payload is parsed against the locked
     * assignment, and only after the attempt is known to be open.
     *
     * @param  callable(Assignment): array  $parsePayload
     */
    public function saveDraft(Assignment $assignment, Student $student, callable $parsePayload): array
    {
        return DB::transaction(function () use ($assignment, $student, $parsePayload) {
            $assignment = Assignment::query()->whereKey($assignment->id)->sharedLock()->first();

            $submission = $assignment
                ? Submission::query()
                    ->where('assignment_id', $assignment->id)
                    ->where('student_id', $student->id)
                    ->lockForUpdate()
                    ->first()
                : null;

            if (! $assignment || ! $assignment->is_published || ! $assignment->isTimedExam() || ! $submission?->started_at) {
                return $this->draftFailure('Start the exam before saving answers.');
            }

            if ($submission->finalized_at !== null || $this->hasResult($submission)) {
                return $this->draftFailure('This attempt has already been submitted. Later changes were not saved.', expired: true, finalized: true);
            }

            $this->startReopenedClock($submission);

            if ($this->isPastGrace($submission, $assignment)) {
                return $this->draftFailure($this->deadlineMessage($submission, $assignment), expired: true);
            }

            if ($submission->lobby?->isLocked($student->id)) {
                return $this->draftFailure('Your attempt is locked. Wait for your teacher.');
            }

            $submission->forceFill([
                'draft' => $parsePayload($assignment),
                'draft_saved_at' => now(),
            ])->save();

            // Saving answers shows the student is there, even if pings are lost.
            $submission->lobby?->participants()
                ->where('student_id', $student->id)
                ->update(['last_seen_at' => now()]);

            return ['submission' => $submission, 'error' => null, 'expired' => false, 'finalized' => false];
        });
    }

    private function draftFailure(string $message, bool $expired = false, bool $finalized = false): array
    {
        return ['submission' => null, 'error' => $message, 'expired' => $expired, 'finalized' => $finalized];
    }

    /*
    |--------------------------------------------------------------------------
    | Expiry finalization
    |--------------------------------------------------------------------------
    */

    /**
     * Submit the saved draft of an attempt whose deadline (plus grace) is
     * over; an attempt that never saved a draft is submitted with no answers.
     * Safe to call repeatedly and concurrently: it finalizes at most once,
     * and never touches a finalized, approved, or graded submission.
     */
    public function finalizeIfExpired(Submission $submission): bool
    {
        return $this->closeFromDraft($submission);
    }

    /** Submit the saved draft before time is up (violation limit, teacher). */
    public function submitNow(Submission $submission, string $reason, ?CarbonInterface $submittedAt = null): bool
    {
        return $this->closeFromDraft($submission, $reason, $submittedAt);
    }

    private function closeFromDraft(Submission $submission, ?string $reason = null, ?CarbonInterface $submittedAt = null): bool
    {
        if (! $submission->started_at || $submission->finalized_at !== null || $this->hasResult($submission)) {
            return false;
        }

        return DB::transaction(function () use ($submission, $reason, $submittedAt) {
            // Same lock order as submit() and saveDraft(): assignment, then attempt.
            $assignment = Assignment::query()->whereKey($submission->assignment_id)->sharedLock()->first();
            $locked = Submission::query()->whereKey($submission->id)->lockForUpdate()->first();

            if (
                ! $assignment
                || ! $locked
                || ! $locked->started_at
                || $locked->finalized_at !== null
                || $this->hasResult($locked)
                || ($reason === null && ! $this->isPastGrace($locked, $assignment))
            ) {
                return false;
            }

            $assignment->load('questions.choices');

            // An attempt that never autosaved is still closed at its deadline,
            // with no answers, so it cannot stay open forever.
            $hasDraft = $this->hasUnsubmittedDraft($locked);

            $this->finalize(
                $locked,
                $assignment,
                $hasDraft ? $locked->draft : $this->emptyPayload($assignment),
                $reason === null ? $this->deadline($locked, $assignment) : $submittedAt
            );

            $locked->proctoringEvents()->create([
                'event_type' => 'auto_submitted',
                'metadata' => ['reason' => $reason ?? ($hasDraft
                    ? 'time_expired_using_saved_draft'
                    : 'time_expired_without_saved_answers')],
            ]);

            $submission->setRawAttributes($locked->getAttributes(), true);

            return true;
        });
    }

    /**
     * Teacher undo of a submission made by accident: the answers go back to
     * being the saved draft, the score is removed, and a timed attempt gets
     * the time it had left (at least MIN_REOPEN_MINUTES), counted from when
     * the student opens it again (see resumeReopened()). The teacher may give
     * a number of minutes instead. The removed result is kept in the activity
     * log. Returns an error message, or null.
     */
    public function reopen(Submission $submission, int $teacherId, ?int $minutes = null): ?string
    {
        return DB::transaction(function () use ($submission, $teacherId, $minutes) {
            // Same lock order as submit() and saveDraft(): assignment, then attempt.
            $assignment = Assignment::query()->whereKey($submission->assignment_id)->sharedLock()->firstOrFail();
            $locked = Submission::query()->whereKey($submission->id)->lockForUpdate()->firstOrFail();

            if ($locked->finalized_at === null) {
                return 'This attempt has not been submitted.';
            }

            if (! $assignment->is_published) {
                return 'Publish the assessment before reopening an attempt.';
            }

            if ($assignment->isPastDue()) {
                return 'Extend the due date before reopening an attempt.';
            }

            if (AiGradingRunSubmission::query()
                ->where('submission_id', $locked->id)
                ->whereIn('status', [AiGradingRunSubmission::STATUS_PENDING, AiGradingRunSubmission::STATUS_PROCESSING])
                ->exists()) {
                return 'AI grading is running for this submission. Cancel it or wait for it to finish.';
            }

            $expiresAt = null;
            $left = null;

            if ($locked->expires_at !== null) {
                $left = $minutes !== null ? $minutes * 60 : max(
                    self::MIN_REOPEN_MINUTES * 60,
                    (int) $locked->submitted_at->diffInSeconds($locked->expires_at)
                );
                $expiresAt = now()->addHours(self::REOPEN_WAIT_HOURS);

                if ($assignment->due_date?->lessThan($expiresAt)) {
                    $expiresAt = $assignment->due_date;
                }
            }

            $locked->proctoringEvents()->create([
                'event_type' => 'attempt_reopened',
                'metadata' => [
                    'by' => $teacherId,
                    'seconds_left' => $left,
                    'submitted_at' => $locked->submitted_at?->toIso8601String(),
                    'answers' => $locked->answers,
                    'content' => $locked->content,
                    'raw_score' => $locked->grade?->raw_score,
                ],
            ]);

            $locked->grade()->delete();
            $locked->aiFeedback()->delete();
            $locked->questionResults()->delete();

            $locked->forceFill([
                'status' => 'pending',
                'finalized_at' => null,
                'expires_at' => $expiresAt,
                'draft' => in_array($assignment->type, ['essay', 'code'], true)
                    ? ['content' => (string) $locked->content]
                    : ['answers' => $locked->answers ?? []],
                'draft_saved_at' => now(),
            ])->save();

            // A lobby lock is lifted and earlier violations are forgiven, so
            // the limit does not submit the attempt again straight away.
            $locked->lobby?->participants()
                ->where('student_id', $locked->student_id)
                ->update([
                    'locked_at' => null,
                    'forgiven_violations' => app(LobbyService::class)->violations($locked),
                ]);

            $submission->setRawAttributes($locked->getAttributes(), true);

            return null;
        });
    }

    /**
     * Starts the clock of a reopened attempt when the student opens it, so it
     * cannot run out (and be submitted) before they know it was reopened.
     */
    public function resumeReopened(Submission $submission): void
    {
        if ($submission->finalized_at !== null || $submission->reopenedSeconds() === null) {
            return;
        }

        DB::transaction(function () use ($submission) {
            $locked = Submission::query()->whereKey($submission->id)->lockForUpdate()->firstOrFail();
            $this->startReopenedClock($locked);

            $submission->setRawAttributes($locked->getAttributes(), true);
        });
    }

    /** Does nothing unless the attempt was reopened and its clock still waits. Needs the row lock. */
    private function startReopenedClock(Submission $locked): void
    {
        if ($locked->finalized_at !== null || $locked->expires_at === null) {
            return;
        }

        $left = $locked->reopenedSeconds();

        if ($left === null) {
            return;
        }

        $expiresAt = now()->addSeconds($left);

        if ($expiresAt->lessThan($locked->expires_at)) {
            $locked->forceFill(['expires_at' => $expiresAt])->save();
        }

        $locked->proctoringEvents()->create(['event_type' => 'attempt_resumed']);
    }

    /** Finalize every expired attempt with an unsubmitted draft (optionally for one assignment). */
    public function finalizeExpired(?int $assignmentId = null): int
    {
        $count = 0;
        $cutoff = now()->subSeconds(self::GRACE_SECONDS);

        Submission::query()
            ->when($assignmentId, fn ($query) => $query->where('assignment_id', $assignmentId))
            ->whereNotNull('started_at')
            ->whereNull('finalized_at')
            ->whereNotIn('status', ['approved', 'graded'])
            ->where(fn ($query) => $query
                ->where('expires_at', '<', $cutoff)
                ->orWhereHas('assignment', fn ($assignment) => $assignment->where('due_date', '<', $cutoff)))
            ->orderBy('id')
            ->chunkById(100, function ($submissions) use (&$count) {
                foreach ($submissions as $submission) {
                    $count += $this->finalizeIfExpired($submission) ? 1 : 0;
                }
            });

        return $count;
    }

    /**
     * Whether a started attempt still accepts activity (monitoring events):
     * not finalized, not graded, and not past its deadline plus grace.
     */
    public function isOpenAttempt(Submission $submission, Assignment $assignment): bool
    {
        return $submission->started_at !== null
            && $submission->finalized_at === null
            && ! $this->hasResult($submission)
            && ! $this->isPastGrace($submission, $assignment);
    }

    /** What an attempt holds when time ran out before anything was saved. */
    private function emptyPayload(Assignment $assignment): array
    {
        return match ($assignment->type) {
            'essay', 'code' => ['content' => ''],
            'mixed' => ['answers' => ['version' => Submission::ANSWER_FORMAT_VERSION, 'answers' => []]],
            default => ['answers' => []],
        };
    }

    /*
    |--------------------------------------------------------------------------
    | Finalize + grade
    |--------------------------------------------------------------------------
    */

    private function finalize(Submission $submission, Assignment $assignment, array $payload, ?CarbonInterface $submittedAt): void
    {
        if ($submission->exists && $this->hasResult($submission)) {
            throw new \LogicException('A graded submission cannot be finalized again.');
        }

        $now = now();
        $attributes = [
            'status' => 'pending',
            'submitted_at' => $submittedAt ?? $now,
            'finalized_at' => $now,
        ];

        if (array_key_exists('content', $payload)) {
            $attributes['content'] = (string) $payload['content'];
        } else {
            $attributes['answers'] = $payload['answers'] ?? [];
        }

        $submission->forceFill($attributes)->save();

        if ($assignment->type === 'mcq') {
            $this->gradeLegacyMcq($submission, $assignment);
        } elseif ($assignment->type === 'mixed') {
            $this->mixed->gradeSubmission($submission, $assignment);
        }
    }

    /**
     * Legacy MCQ scoring, unchanged: correct answers / number of questions x
     * max score, one correct choice per question.
     */
    public function gradeLegacyMcq(Submission $submission, Assignment $assignment): Grade
    {
        $answers = $submission->answers ?? [];
        $questions = $assignment->questions()->with('correctChoice')->get();
        $correct = 0;
        $total = $questions->count();

        foreach ($questions as $question) {
            /** @var AssignmentQuestion $question */
            $chosen = $answers[$question->id] ?? null;

            if ($chosen && $question->correctChoice && (int) $chosen === (int) $question->correctChoice->id) {
                $correct++;
            }
        }

        $score = $total > 0 ? ($correct / $total) * $assignment->max_score : 0;

        $grade = Grade::updateOrCreate(
            ['submission_id' => $submission->id],
            [
                'student_id' => $submission->student_id,
                'section_id' => $assignment->section_id,
                'assignment_id' => $assignment->id,
                'raw_score' => round($score, 2),
                'max_score' => $assignment->max_score,
                'remarks' => "{$correct}/{$total} correct answers",
                'is_released' => false,
            ]
        );

        $submission->update(['status' => 'approved']);

        return $grade;
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */

    private function failure(string $message): array
    {
        return ['submission' => null, 'error' => $message, 'message' => null];
    }

    /**
     * Two first-time submits from the same student can race to insert the
     * row; the unique (assignment, student) index rejects one. Retry once so
     * the loser finds and locks the winner's row instead of failing with 500.
     */
    private function retryOnDuplicate(callable $work): array
    {
        try {
            return $work();
        } catch (UniqueConstraintViolationException) {
            return $work();
        }
    }
}
