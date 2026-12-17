<?php

namespace App\Http\Controllers;

use App\Concerns\ResolvesStudent;
use App\Models\Assignment;
use App\Models\Enrollment;
use App\Models\Grade;
use App\Models\Section;
use App\Models\Student;
use App\Models\Submission;
use App\Services\ExamAttemptService;
use App\Services\LobbyService;
use App\Services\QuestionShuffler;
use App\Services\StudentNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class SubmissionController extends Controller
{
    use ResolvesStudent;

    /** The exam page sends well under 300 bytes of details per event. */
    private const MAX_EVENT_METADATA_BYTES = 1000;

    /*
    |--------------------------------------------------------------------------
    | Submit Assignment Page
    |--------------------------------------------------------------------------
    */

    public function create(
        Request $request,
        string $assignmentId
    ): Response|RedirectResponse {
        $student = $this->resolveStudent($request);

        $assignment = $this->resolveAssignment($assignmentId);

        if (! $assignment->is_published) {
            abort(404);
        }

        $this->ensureStudentEnrolled(
            $student->id,
            $assignment->section_id
        );

        $existing = Submission::query()
            ->where('assignment_id', $assignment->id)
            ->where('student_id', $student->id)
            ->first();

        // Students who cannot start yet wait in the lobby, not at the terms.
        if (app(LobbyService::class)->waitReason($assignment, $existing, $student->id)) {
            return redirect()->route('assignments.lobby.join', $assignmentId);
        }

        // An attempt whose time ran out while the student was away is
        // submitted from its last saved draft before the page is shown.
        if ($existing) {
            app(ExamAttemptService::class)->finalizeIfExpired($existing);
            app(ExamAttemptService::class)->resumeReopened($existing);
        }

        $assignment->load([
            'section.subject',
            'section.semester',
            'questions.choices',
        ]);

        app(QuestionShuffler::class)->apply($assignment, $student->id);

        $isTimedExam = $assignment->isTimedExam();

        // Taken before the questions are withheld, so a backup made during the
        // first visit still matches after a reload.
        $structureKey = $this->structureKey($assignment);

        /*
         * For monitored exams, do not expose questions until
         * the student accepts the terms and starts the exam.
         */
        if (
            $isTimedExam &&
            ! $existing?->terms_accepted_at
        ) {
            $assignment->setRelation(
                'questions',
                collect()
            );
        }

        return Inertia::render(
            'student/SubmitAssignment',
            [
                'assignment' =>
                    $this->transformAssignmentForStudent(
                        $assignment
                    ),

                'existing' => $existing
                    ? $this->transformExistingSubmission(
                        $existing,
                        $assignment
                    )
                    : null,

                // Stable, non-reversible key for the browser-side answer
                // backup (encrypted ids change on every page load).
                'draft_key' =>
                    substr(hash_hmac(
                        'sha256',
                        "draft:{$assignment->id}:{$student->id}",
                        (string) config('app.key')
                    ), 0, 32),

                // Fingerprint of the question/choice structure the backup
                // positions refer to; a backup made against a different
                // structure is discarded instead of being mis-mapped.
                'structure_key' => $structureKey,

                'exam' => $isTimedExam
                    ? [
                        'duration_minutes' =>
                            $assignment->lobby?->duration_minutes
                                ?? $assignment->duration_minutes,

                        'lobby' => $assignment->lobby?->snapshot(),

                        'started_at' =>
                            $existing?->started_at
                                ?->toIso8601String(),

                        // Effective end of the attempt: never later than
                        // the current due date.
                        'expires_at' =>
                            $existing?->expires_at
                                ? app(ExamAttemptService::class)
                                    ->deadline($existing, $assignment)
                                    ?->toIso8601String()
                                : null,

                        'terms_accepted_at' =>
                            $existing?->terms_accepted_at
                                ?->toIso8601String(),

                        'proctoring_enabled' =>
                            (bool) $assignment->proctoring_enabled,

                        'allow_question_skipping' =>
                            (bool) $assignment->allow_question_skipping,

                        'server_now' =>
                            now()->toIso8601String(),

                        'draft_saved_at' =>
                            $existing?->draft_saved_at
                                ?->toIso8601String(),

                        'grace_seconds' =>
                            ExamAttemptService::GRACE_SECONDS,
                    ]
                    : null,
            ]
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Start Monitored Exam
    |--------------------------------------------------------------------------
    */

    public function startExam(
        Request $request,
        string $assignmentId
    ): JsonResponse {
        try {
            $student = $this->resolveStudent($request);

            $assignment = $this->resolveAssignment(
                $assignmentId
            );

            abort_unless(
                $assignment->is_published &&
                $assignment->isTimedExam(),
                404
            );

            $this->ensureStudentEnrolled(
                $student->id,
                $assignment->section_id
            );

            $request->validate([
                'terms_accepted' => [
                    'required',
                    'accepted',
                ],
            ]);

            $attempts = app(ExamAttemptService::class);

            /*
             * Shared lock on the assignment: a faculty edit to the exam
             * structure (which takes an exclusive lock) cannot interleave
             * with the creation of this attempt, and the attempt's expiry is
             * computed from the assignment as it is now (duration, due date).
             * A concurrent double start hits the unique (assignment,
             * student) index; reuse that row.
             */
            try {
                [$submission, $startedNow, $error] = DB::transaction(function () use ($assignment, $student, $attempts) {
                    $locked = Assignment::query()->whereKey($assignment->id)->sharedLock()->first();

                    if (! $locked || ! $locked->is_published || ! $locked->isTimedExam()) {
                        return [null, false, 'unavailable'];
                    }

                    $existing = Submission::query()
                        ->where('assignment_id', $locked->id)
                        ->where('student_id', $student->id)
                        ->lockForUpdate()
                        ->first();

                    if (! $existing?->started_at && $locked->isPastDue()) {
                        return [null, false, 'past_due'];
                    }

                    if ($reason = app(LobbyService::class)->waitReason($locked, $existing, $student->id)) {
                        return [null, false, 'lobby_'.$reason];
                    }

                    $submission = $existing ?? Submission::create([
                        'assignment_id' => $locked->id,
                        'student_id' => $student->id,
                        'status' => 'pending',
                    ]);

                    if ($submission->started_at || $submission->isApproved()) {
                        return [$submission, false, null];
                    }

                    $startedAt = now();

                    $submission->update([
                        'started_at' => $startedAt,
                        'expires_at' => $attempts->expiryFor($locked, $startedAt),
                        'terms_accepted_at' => $startedAt,
                    ]);

                    return [$submission, true, null];
                });
            } catch (UniqueConstraintViolationException) {
                $submission = Submission::query()
                    ->where('assignment_id', $assignment->id)
                    ->where('student_id', $student->id)
                    ->firstOrFail();
                $startedNow = false;
                $error = null;
            }

            abort_if($error === 'unavailable', 404);

            if ($error === 'past_due') {
                return response()->json([
                    'success' => false,
                    'message' =>
                        'This assignment is past its due date.',
                ], 422);
            }

            if (str_starts_with((string) $error, 'lobby_')) {
                return response()->json([
                    'success' => false,
                    'message' => match ($error) {
                        'lobby_waiting' => 'Wait in the lobby until your teacher starts the assessment.',
                        'lobby_closed' => 'Your teacher has not opened the lobby yet.',
                        'lobby_excluded' => 'You are not on the list for this make-up session.',
                        default => 'This assessment session has ended.',
                    },
                    // Tells the page to go back to the lobby.
                    'data' => ['lobby' => true],
                ], 422);
            }

            if ($submission->isApproved()) {
                return response()->json([
                    'success' => false,
                    'message' =>
                        'This exam attempt is already submitted.',
                ], 422);
            }

            if ($startedNow) {
                // Anyone who starts shows on the teacher's board.
                if ($lobby = $assignment->lobby) {
                    app(LobbyService::class)->join($lobby, $student->id)
                        ->update(['makeup_started_at' => $lobby->makeup_started_at]);
                }

                $submission
                    ->proctoringEvents()
                    ->create([
                        'event_type' => 'exam_started',

                        'metadata' => [
                            'user_agent' =>
                                substr(
                                    (string) $request->userAgent(),
                                    0,
                                    500
                                ),

                            'ip_hash' =>
                                hash(
                                    'sha256',
                                    (string) $request->ip()
                                ),
                        ],
                    ]);
            }

            $attempts->resumeReopened($submission);
            $submission->refresh();

            // Questions are intentionally withheld before consent. Return
            // them now so the student page can continue without a reload,
            // which would exit browser fullscreen.
            $assignment->load('questions.choices');
            app(QuestionShuffler::class)->apply($assignment, $student->id);
            $studentAssignment = $this->transformAssignmentForStudent($assignment);

            return response()->json([
                'success' => true,

                'message' => $assignment->proctoring_enabled
                    ? 'Exam started. Your attempt is being monitored.'
                    : 'Exam started.',

                'data' => [
                    'submission_id' =>
                        $this->encryptId(
                            $submission->id
                        ),

                    'started_at' =>
                        $submission
                            ->started_at
                            ?->toIso8601String(),

                    'expires_at' =>
                        $submission->expires_at
                            ? $attempts
                                ->deadline($submission, $assignment->fresh())
                                ?->toIso8601String()
                            : null,

                    'terms_accepted_at' =>
                        $submission
                            ->terms_accepted_at
                            ?->toIso8601String(),

                    'status' =>
                        $submission->status,

                    'questions' =>
                        $studentAssignment['questions'],

                    'server_now' =>
                        now()->toIso8601String(),

                    // The page may have been opened before the lobby was.
                    'lobby' => $assignment->lobby?->snapshot(),
                ],
            ]);

        } catch (ValidationException $e) {
            throw $e;

        } catch (
            \Symfony\Component\HttpKernel\Exception\HttpException $e
        ) {
            throw $e;

        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' =>
                    'Failed to start the exam.',
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Save Exam Draft (autosave)
    |--------------------------------------------------------------------------
    |
    | Stores the latest answers of a started, still-open timed attempt so
    | they survive refreshes, disconnects, and expiry. The server clock
    | decides whether the attempt is still open.
    */

    public function saveDraft(
        Request $request,
        string $assignmentId,
        ExamAttemptService $attempts
    ): JsonResponse {
        try {
            $student = $this->resolveStudent($request);

            $assignment = $this->resolveAssignment(
                $assignmentId
            );

            abort_unless(
                $assignment->is_published &&
                $assignment->isTimedExam(),
                404
            );

            $this->ensureStudentEnrolled(
                $student->id,
                $assignment->section_id
            );

            $result = $attempts->saveDraft(
                $assignment,
                $student,
                fn (Assignment $locked) => $attempts->parseDraft(
                    $locked,
                    $request,
                    fn (string $id) => $this->tryDecryptId($id)
                )
            );

            if ($result['error']) {
                return response()->json([
                    'success' => false,
                    'message' => $result['error'],
                    'data' => [
                        'expired' => $result['expired'],
                        'finalized' => $result['finalized'],
                        'server_now' => now()->toIso8601String(),
                    ],
                ], $result['expired'] ? 409 : 422);
            }

            return response()->json([
                'success' => true,
                'message' => 'Answers saved.',
                'data' => [
                    'draft_saved_at' =>
                        $result['submission']
                            ->draft_saved_at
                            ?->toIso8601String(),
                    'server_now' =>
                        now()->toIso8601String(),
                ],
            ]);
        } catch (ValidationException $e) {
            throw $e;
        } catch (
            \Symfony\Component\HttpKernel\Exception\HttpException $e
        ) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' =>
                    'Your answers could not be saved. They are still on this device; we will keep trying.',
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Proctoring Events
    |--------------------------------------------------------------------------
    */

    public function recordProctoringEvent(
        Request $request,
        string $id
    ): JsonResponse {
        try {
            $student = $this->resolveStudent($request);

            $submission = $this->resolveSubmission($id);

            abort_unless(
                $submission->student_id === $student->id,
                403
            );

            $attempts = app(ExamAttemptService::class);

            // Only an open, monitored attempt records activity: never after
            // its effective deadline (due date included) or once submitted.
            abort_unless(
                $submission->assignment?->proctoring_enabled
                    && $attempts->isOpenAttempt($submission, $submission->assignment),
                422,
                'This exam attempt is not active.'
            );

            $metadataRules = [
                'nullable',
                'array',
                function (string $attribute, mixed $value, \Closure $fail) {
                    if (strlen((string) json_encode($value)) > self::MAX_EVENT_METADATA_BYTES) {
                        $fail('The event details are too large.');
                    }
                },
            ];

            $validated = $request->validate([
                'events' => [
                    'nullable',
                    'array',
                    'max:20',
                ],

                'events.*.event_type' => [
                    'required_with:events',
                    'in:heartbeat,tab_hidden,tab_visible,window_resized,fullscreen_entered,fullscreen_exited,fullscreen_denied,fullscreen_recovered,copy_detected,paste_detected,cut_detected,context_menu_used,print_screen_suspected,camera_permission_denied',
                ],

                'events.*.metadata' => $metadataRules,

                'event_type' => [
                    'nullable',
                    'in:heartbeat,tab_hidden,tab_visible,window_resized,fullscreen_entered,fullscreen_exited,fullscreen_denied,fullscreen_recovered,copy_detected,paste_detected,cut_detected,context_menu_used,print_screen_suspected,camera_permission_denied',
                ],

                'metadata' => $metadataRules,
            ]);

            $events = $validated['events'] ?? [
                [
                    'event_type' =>
                        $validated['event_type'] ?? null,

                    'metadata' =>
                        $validated['metadata'] ?? [],
                ],
            ];

            $events = collect($events)
                ->filter(
                    fn ($event) =>
                        ! empty($event['event_type'])
                )
                ->values()
                ->all();

            if (empty($events)) {
                return response()->json([
                    'success' => false,
                    'message' =>
                        'No valid proctoring events were provided.',
                ], 422);
            }

            // Older open pages still send a timed heartbeat. Nothing reads it,
            // so it is acknowledged without a row or a lock.
            $events = array_values(array_filter($events, fn (array $event) => $event['event_type'] !== 'heartbeat'
                || ! empty($event['metadata']['source'])));

            if ($events === []) {
                return response()->json([
                    'success' => true,
                    'message' => 'Proctoring events recorded successfully.',
                    'data' => ['stored' => 0],
                ], 201);
            }

            // Re-check under the attempt's row lock (same lock order as
            // submit and autosave) so a late batch cannot land after the
            // attempt was finalized by a concurrent request.
            $stored = DB::transaction(function () use ($submission, $events, $attempts) {
                $assignment = Assignment::query()->whereKey($submission->assignment_id)->sharedLock()->first();
                $locked = Submission::query()->whereKey($submission->id)->lockForUpdate()->first();

                if (! $assignment || ! $locked || ! $assignment->proctoring_enabled || ! $attempts->isOpenAttempt($locked, $assignment)) {
                    return false;
                }

                // The page sends events again when a reply is lost.
                $eventId = fn (array $event) => is_string($event['metadata']['event_id'] ?? null) ? $event['metadata']['event_id'] : null;
                $ids = array_values(array_filter(array_map($eventId, $events)));
                $known = $ids === [] ? [] : $locked->proctoringEvents()
                    ->whereIn('metadata->event_id', $ids)
                    ->get(['metadata'])
                    ->map(fn ($event) => $event->metadata['event_id'])
                    ->all();
                $new = array_filter($events, fn (array $event) => ! in_array($eventId($event), $known, true));

                $locked->proctoringEvents()->createMany($new);

                return count($new);
            });

            abort_if($stored === false, 422, 'This exam attempt is not active.');

            app(LobbyService::class)->enforce($submission->fresh());

            return response()->json([
                'success' => true,

                'message' =>
                    'Proctoring events recorded successfully.',

                'data' => [
                    'stored' => $stored,
                ],
            ], 201);

        } catch (ValidationException $e) {
            throw $e;

        } catch (
            \Symfony\Component\HttpKernel\Exception\HttpException $e
        ) {
            throw $e;

        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' =>
                    'Failed to record proctoring events.',
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Submit Assignment
    |--------------------------------------------------------------------------
    */

    public function store(
        Request $request,
        string $assignmentId,
        StudentNotificationService $notifications
    ): JsonResponse {
        try {
            $student = $this->resolveStudent($request);

            $assignment = $this->resolveAssignment(
                $assignmentId
            );

            if (! $assignment->is_published) {
                abort(404);
            }

            $this->ensureStudentEnrolled(
                $student->id,
                $assignment->section_id
            );

            $attempts = app(ExamAttemptService::class);
            $timeUp = $request->boolean('time_up');

            // A device clock that jumped ahead must not end the attempt early.
            if ($timeUp && ($deadline = $attempts->unexpiredDeadline($assignment, $student))) {
                return response()->json([
                    'success' => false,
                    'message' => 'You still have time. Your answers were not submitted.',
                    'data' => [
                        'expires_at' => $deadline->toIso8601String(),
                        'server_now' => now()->toIso8601String(),
                    ],
                ], 409);
            }

            $result = $attempts->submit(
                $assignment,
                $student,
                fn (Assignment $locked) => $attempts->parseSubmission(
                    $locked,
                    $request,
                    fn (string $id) => $this->tryDecryptId($id)
                )
            );

            if ($result['error']) {
                return response()->json([
                    'success' => false,
                    'message' => $result['error'],
                ], 422);
            }

            $submission = $result['submission'];

            $submission->refresh();

            if ($timeUp && $submission->closedReason() === null) {
                $submission->proctoringEvents()->create([
                    'event_type' => 'auto_submitted',
                    'metadata' => ['reason' => 'time_expired'],
                ]);
            }

            $submission->load('grade');

            $notifications->notifyAssignmentStaff(
                $assignment,
                $student,
                $submission
            );

            return response()->json([
                'success' => true,

                'message' =>
                    $result['message']
                        ?? 'Submission received successfully.',

                'data' => [
                    'submission_id' =>
                        $this->encryptId(
                            $submission->id
                        ),

                    'assignment_id' =>
                        $this->encryptId(
                            $assignment->id
                        ),

                    'status' =>
                        $submission->status,

                    'submitted_at' =>
                        $submission
                            ->submitted_at
                            ?->toIso8601String(),

                    'grade' => $submission->grade
                        ? $this->transformGrade(
                            $submission->grade
                        )
                        : null,
                ],
            ]);

        } catch (ValidationException $e) {
            throw $e;

        } catch (
            \Symfony\Component\HttpKernel\Exception\HttpException $e
        ) {
            throw $e;

        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' =>
                    'Failed to submit the assignment.',
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Student Assignments
    |--------------------------------------------------------------------------
    */

    public function studentAssignments(
        Request $request,
        string $sectionId
    ): Response {
        $student =
            $this->resolveStudent($request);

        $section =
            $this->resolveSection($sectionId);

        $this->ensureStudentEnrolled(
            $student->id,
            $section->id
        );

        $section->load([
            'subject',
            'semester',
        ]);

        $assignments = $section
            ->assignments()
            ->where('is_published', true)
            ->with([
                'submissions' => fn ($query) =>
                    $query
                        ->where(
                            'student_id',
                            $student->id
                        )
                        ->with('grade'),
            ])
            ->latest()
            ->get()
            ->map(function (
                Assignment $assignment
            ) {
                $submission =
                    $assignment
                        ->submissions
                        ->first();

                return [
                    'id' =>
                        $this->encryptId(
                            $assignment->id
                        ),

                    'title' =>
                        $assignment->title,

                    'type' =>
                        $assignment->type,

                    'category' =>
                        $assignment->category,

                    // Only a limit the server enforces is shown to students.
                    'duration_minutes' =>
                        $assignment->enforcedDurationMinutes(),

                    'is_timed' =>
                        $assignment->isTimedExam(),

                    'instructions' =>
                        $assignment->instructions,

                    'max_score' =>
                        $assignment->max_score,

                    'due_date' =>
                        $assignment
                            ->due_date
                            ?->toIso8601String(),

                    'language' =>
                        $assignment->language,

                    'is_published' =>
                        (bool) $assignment->is_published,

                    'section_id' =>
                        $this->encryptId(
                            $assignment->section_id
                        ),

                    'my_submission' =>
                        $submission
                            ? $this->transformSubmissionSummary(
                                $submission
                            )
                            : null,

                    'my_grade' =>
                        $submission?->grade
                            ? $this->transformGrade(
                                $submission->grade
                            )
                            : null,
                ];
            })
            ->values();

        return Inertia::render(
            'student/Assignments',
            [
                'section' =>
                    $this->transformSection(
                        $section
                    ),

                'assignments' =>
                    $assignments,

                'standings' =>
                    app(LobbyService::class)->standingsFor($section, $student->id),
            ]
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Student Submission Result
    |--------------------------------------------------------------------------
    */

    public function show(
        Request $request,
        string $id
    ): Response|RedirectResponse {
        $student =
            $this->resolveStudent($request);

        $submission =
            $this->resolveSubmission($id);

        abort_unless(
            $submission->student_id === $student->id,
            403
        );

        app(ExamAttemptService::class)->finalizeIfExpired($submission);

        // There is no result yet: go back to the running exam. A reopened
        // attempt keeps its page, so the student chooses when to continue.
        if ($submission->isInProgress()
            && $submission->retakeStatus() !== 'reopened'
            && $submission->assignment->is_published) {
            return redirect()->route('assignments.submit', $this->encryptId($submission->assignment_id));
        }

        $submission->load([
            'student',
            'assignment.section.subject',
            'assignment.section.semester',
            'grade',
            'aiFeedback',
            'assignment.questions.choices',
        ]);

        // The result lists questions in the order the student answered them.
        app(QuestionShuffler::class)->apply($submission->assignment, $student->id);

        $answersReleased =
            $this->answersReleasedFor($submission);

        return Inertia::render(
            'student/SubmissionResult',
            [
                'submission' =>
                    $this->transformSubmission(
                        $submission,
                        $answersReleased
                    ),

                'answersReleased' =>
                    $answersReleased,

                'leaderboard' =>
                    app(LobbyService::class)->leaderboardFor($submission),

                'closedReason' => $submission->closedReason(),

                'retake' => [
                    'status' => $submission->retakeStatus(),
                    'reopened' => $submission->finalized_at === null && $submission->retakeStatus() === 'reopened',
                    'canRequest' => app(ExamAttemptService::class)
                        ->retakeBlockedReason($submission, $submission->assignment) === null,
                ],
            ]
        );
    }

    public function requestRetake(Request $request, string $id, StudentNotificationService $notifications): JsonResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:200']]);
        $student = $this->resolveStudent($request);
        $submission = $this->resolveSubmission($id);

        abort_unless($submission->student_id === $student->id, 403);
        $this->ensureStudentEnrolled($student->id, $submission->assignment->section_id);

        $error = app(ExamAttemptService::class)->requestRetake($submission, $validated['reason']);

        if ($error === null) {
            $notifications->notifyRetakeRequest($submission->assignment, $student);
        }

        return response()->json([
            'success' => $error === null,
            'message' => $error ?? 'Retake request sent to your teacher.',
        ], $error === null ? 200 : 422);
    }

    /*
    |--------------------------------------------------------------------------
    | Resolve Assignment
    |--------------------------------------------------------------------------
    */

    private function resolveAssignment(
        string $id
    ): Assignment {
        try {
            $assignmentId =
                Crypt::decryptString($id);

            return Assignment::findOrFail(
                (int) $assignmentId
            );
        } catch (\Throwable $e) {
            abort(404);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Resolve Section
    |--------------------------------------------------------------------------
    */

    private function resolveSection(
        string $id
    ): Section {
        try {
            $sectionId =
                Crypt::decryptString($id);

            return Section::findOrFail(
                (int) $sectionId
            );
        } catch (\Throwable $e) {
            abort(404);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Resolve Submission
    |--------------------------------------------------------------------------
    */

    private function resolveSubmission(
        string $id
    ): Submission {
        try {
            $submissionId =
                Crypt::decryptString($id);

            return Submission::findOrFail(
                (int) $submissionId
            );
        } catch (\Throwable $e) {
            abort(404);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Transform Assignment
    |--------------------------------------------------------------------------
    */

    private function transformAssignmentForStudent(
        Assignment $assignment
    ): array {
        return [
            'id' =>
                $this->encryptId(
                    $assignment->id
                ),

            'title' =>
                $assignment->title,

            'type' =>
                $assignment->type,

            'instructions' =>
                $assignment->instructions,

            'max_score' =>
                $assignment->max_score,

            'due_date' =>
                $assignment
                    ->due_date
                    ?->toIso8601String(),

            'language' =>
                $assignment->language,

            'section' =>
                $assignment->section
                    ? [
                        'id' =>
                            $this->encryptId(
                                $assignment
                                    ->section
                                    ->id
                            ),

                        'name' =>
                            $assignment
                                ->section
                                ->name,

                        'subject' =>
                            $assignment
                                ->section
                                ->subject
                                ? [
                                    'code' =>
                                        $assignment
                                            ->section
                                            ->subject
                                            ->code,
                                ]
                                : null,
                    ]
                    : null,

            'questions' =>
                $assignment
                    ->questions
                    ->map(
                        fn ($question) => [
                            'id' =>
                                $this->encryptId(
                                    $question->id
                                ),

                            'question' =>
                                $question->question,

                            'points' =>
                                $question->points,

                            /*
                             * Only what the student needs to answer: never
                             * accepted answers or correct choices.
                             */
                            'type' =>
                                $question->questionType(),

                            'multiple_answers' =>
                                $question->allowsMultipleAnswers(),

                            'expected_count' =>
                                $question->questionType() === 'enumeration'
                                    ? count($question->answer_config['items'] ?? [])
                                    : null,

                            'ordered' =>
                                $question->questionType() === 'enumeration'
                                    ? (bool) ($question->answer_config['ordered'] ?? false)
                                    : null,

                            'choices' =>
                                $question
                                    ->choices
                                    ->map(
                                        fn ($choice) => [
                                            'id' =>
                                                $this->encryptId(
                                                    $choice->id
                                                ),

                                            'choice_text' =>
                                                $choice->choice_text,
                                        ]
                                    )
                                    ->values()
                                    ->all(),
                        ]
                    )
                    ->values()
                    ->all(),
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Transform Existing Submission
    |--------------------------------------------------------------------------
    */

    private function transformExistingSubmission(
        Submission $submission,
        Assignment $assignment
    ): array {
        $hasDraft = app(ExamAttemptService::class)
            ->hasUnsubmittedDraft($submission);

        $draft = $hasDraft ? $submission->draft : null;

        return [
            'id' =>
                $this->encryptId(
                    $submission->id
                ),

            'content' =>
                $submission->content,

            'answers' =>
                $this->encodeAnswersForClient(
                    $assignment,
                    $submission->answers
                ),

            // Unsubmitted answers saved during an open attempt; the player
            // restores these in preference to the last final submission.
            'draft' => $draft === null
                ? null
                : [
                    'content' =>
                        $draft['content'] ?? null,

                    'answers' =>
                        $this->encodeAnswersForClient(
                            $assignment,
                            $draft['answers'] ?? null
                        ),
                ],

            'draft_saved_at' =>
                $submission->draft_saved_at
                    ?->toIso8601String(),

            'finalized_at' =>
                $submission->finalized_at
                    ?->toIso8601String(),

            'status' =>
                $submission->status,

            'closed_reason' =>
                $submission->closedReason(),
        ];
    }

    /**
     * Stored answers -> client shape keyed by encrypted question id.
     * Legacy mcq: {qid: choiceId}. Mixed (version 2): multiple choice
     * values are arrays of encrypted choice ids; text answers pass through.
     */
    private function encodeAnswersForClient(
        Assignment $assignment,
        ?array $stored
    ): array {
        if (! $stored) {
            return [];
        }

        if ($assignment->isMixed()) {
            $types = $assignment->questions
                ->mapWithKeys(fn ($question) => [
                    $question->id => $question->questionType(),
                ]);

            return collect(Submission::versionedAnswers($stored))
                ->mapWithKeys(fn ($value, $questionId) => [
                    $this->encryptId($questionId) =>
                        $types->get((int) $questionId) === 'multiple_choice'
                            ? collect((array) $value)
                                ->map(fn ($choiceId) => $this->encryptId($choiceId))
                                ->values()
                                ->all()
                            : $value,
                ])
                ->all();
        }

        return collect($stored)
            ->mapWithKeys(fn ($choiceId, $questionId) => [
                $this->encryptId($questionId) =>
                    $choiceId !== null
                        ? $this->encryptId($choiceId)
                        : null,
            ])
            ->all();
    }

    /*
    |--------------------------------------------------------------------------
    | Transform Submission Result
    |--------------------------------------------------------------------------
    */

    private function transformSubmission(
        Submission $submission,
        bool $answersReleased
    ): array {
        $answers =
            $submission->answers ?? [];

        $isMixed = (bool) $submission->assignment?->isMixed();
        $mixedAnswers = $isMixed
            ? Submission::versionedAnswers($submission->answers)
            : [];
        // Per-question scores and feedback are part of the grade: hidden
        // until the grade (and with it the answer key) is released.
        $results = $isMixed && $answersReleased
            ? $submission->questionResults()->get()->keyBy('question_id')
            : collect();

        return [
            'id' =>
                $this->encryptId(
                    $submission->id
                ),

            'status' =>
                $submission->status,

            'content' =>
                $submission->content,

            'answers' => $isMixed
                ? $this->encodeAnswersForClient(
                    $submission->assignment,
                    $submission->answers
                )
                : collect($answers)
                    ->mapWithKeys(
                        function (
                            $choiceId,
                            $questionId
                        ) {
                            return [
                                $this->encryptId(
                                    $questionId
                                ) =>
                                    $choiceId !== null
                                        ? $this->encryptId(
                                            $choiceId
                                        )
                                        : null,
                            ];
                        }
                    )
                    ->all(),

            'submitted_at' =>
                $submission
                    ->submitted_at
                    ?->toIso8601String(),

            'started_at' =>
                $submission
                    ->started_at
                    ?->toIso8601String(),

            'expires_at' =>
                $submission
                    ->expires_at
                    ?->toIso8601String(),

            'student' =>
                $submission->student
                    ? [
                        'id' =>
                            $this->encryptId(
                                $submission
                                    ->student
                                    ->id
                            ),

                        'student_no' =>
                            $submission
                                ->student
                                ->student_no,

                        'first_name' =>
                            $submission
                                ->student
                                ->first_name,

                        'last_name' =>
                            $submission
                                ->student
                                ->last_name,
                    ]
                    : null,

            'assignment' =>
                $submission->assignment
                    ? [
                        'id' =>
                            $this->encryptId(
                                $submission
                                    ->assignment
                                    ->id
                            ),

                        'title' =>
                            $submission
                                ->assignment
                                ->title,

                        'type' =>
                            $submission
                                ->assignment
                                ->type,

                        'max_score' =>
                            $submission
                                ->assignment
                                ->max_score,

                        'section' =>
                            $submission
                                ->assignment
                                ->section
                                ? [
                                    'id' =>
                                        $this->encryptId(
                                            $submission
                                                ->assignment
                                                ->section
                                                ->id
                                        ),

                                    'name' =>
                                        $submission
                                            ->assignment
                                            ->section
                                            ->name,

                                    'subject' =>
                                        $submission
                                            ->assignment
                                            ->section
                                            ->subject
                                            ? [
                                                'id' =>
                                                    $this->encryptId(
                                                        $submission
                                                            ->assignment
                                                            ->section
                                                            ->subject
                                                            ->id
                                                    ),

                                                'code' =>
                                                    $submission
                                                        ->assignment
                                                        ->section
                                                        ->subject
                                                        ->code,

                                                'name' =>
                                                    $submission
                                                        ->assignment
                                                        ->section
                                                        ->subject
                                                        ->name,
                                            ]
                                            : null,
                                ]
                                : null,
                    ]
                    : null,

            /*
             * IMPORTANT:
             *
             * Questions are ALWAYS returned.
             *
             * answersReleased only controls whether
             * is_correct is exposed.
             */
            'questions' =>
                collect(
                    $submission
                        ->assignment
                        ?->questions ?? []
                )
                    ->map(
                        function ($question) use (
                            $answers,
                            $answersReleased,
                            $isMixed,
                            $mixedAnswers,
                            $results
                        ) {
                            $selectedChoiceId = $isMixed
                                ? null
                                : ($answers[
                                    $question->id
                                ] ?? null);

                            $type = $question->questionType();
                            $mixedAnswer = $mixedAnswers[$question->id] ?? null;
                            $selectedChoiceIds = $isMixed && $type === 'multiple_choice' && is_array($mixedAnswer)
                                ? array_map('intval', $mixedAnswer)
                                : [];
                            $result = $results->get($question->id);

                            return [
                                'id' =>
                                    $this->encryptId(
                                        $question->id
                                    ),

                                'question' =>
                                    $question->question,

                                'points' =>
                                    $question->points,

                                'type' => $type,

                                'multiple_answers' =>
                                    $question->allowsMultipleAnswers(),

                                // The student's own text / list answer.
                                'answer' =>
                                    $isMixed && $type !== 'multiple_choice'
                                        ? $mixedAnswer
                                        : null,

                                // Accepted answers are part of the answer
                                // key: only after release.
                                'correct_answers' =>
                                    $isMixed && $answersReleased
                                        ? $this->releasedAnswerKey($question)
                                        : null,

                                'result' => $result
                                    ? [
                                        'max_points' => (float) $result->max_points,
                                        'score' => $result->effectiveScore() !== null
                                            ? (float) $result->effectiveScore()
                                            : null,
                                        'requires_manual_grading' => (bool) $result->requires_manual_grading,
                                        'answer_matches' => $result->details['answer_matches'] ?? null,
                                        'feedback' => $result->feedback,
                                    ]
                                    : null,

                                'selected_choice_id' =>
                                    $selectedChoiceId !== null
                                        ? $this->encryptId(
                                            $selectedChoiceId
                                        )
                                        : null,

                                'choices' =>
                                    collect(
                                        $question->choices ?? []
                                    )
                                        ->map(
                                            function (
                                                $choice
                                            ) use (
                                                $selectedChoiceId,
                                                $selectedChoiceIds,
                                                $answersReleased
                                            ) {
                                                return [
                                                    'id' =>
                                                        $this->encryptId(
                                                            $choice->id
                                                        ),

                                                    'choice_text' =>
                                                        $choice
                                                            ->choice_text,

                                                    /*
                                                     * Do not expose
                                                     * correct-answer
                                                     * information until
                                                     * answers are released.
                                                     */
                                                    'is_correct' =>
                                                        $answersReleased
                                                            ? (bool) $choice->is_correct
                                                            : null,

                                                    'is_selected' =>
                                                        in_array((int) $choice->id, $selectedChoiceIds, true) || (
                                                            $selectedChoiceId !== null &&
                                                            (int) $selectedChoiceId ===
                                                            (int) $choice->id
                                                        ),
                                                ];
                                            }
                                        )
                                        ->values()
                                        ->all(),
                            ];
                        }
                    )
                    ->values()
                    ->all(),

            'grade' =>
                $submission->grade
                    ? $this->transformGrade(
                        $submission->grade
                    )
                    : null,

            'ai_feedback' =>
                $submission->aiFeedback
                    ? [
                        'id' =>
                            $this->encryptId(
                                $submission
                                    ->aiFeedback
                                    ->id
                            ),

                        'score' =>
                            $submission
                                ->aiFeedback
                                ->score,

                        'feedback' =>
                            $submission
                                ->aiFeedback
                                ->feedback_json,
                    ]
                    : null,
        ];
    }

    /**
     * Release policy for students (least permissive):
     *  - The score (raw score, percentage, remarks) is visible only after
     *    the faculty releases the grade.
     *  - The answer key (correct choices, accepted answers), per-question
     *    scores, correctness and per-question feedback additionally wait for
     *    the assignment's answer release date, when one is set. Without a
     *    date they follow the grade release, as before.
     * Faculty views are not affected.
     */
    private function answersReleasedFor(Submission $submission): bool
    {
        if (! ($submission->grade?->is_released ?? false)) {
            return false;
        }

        $assignment = $submission->assignment;

        return $assignment->answer_release_at === null
            || $assignment->answersReleased();
    }

    /**
     * Fingerprint of the question and choice structure as the student sees
     * it (ids, order, type, answer shape). Changes whenever a device backup
     * made against an earlier structure could map answers to the wrong
     * question or choice.
     */
    private function structureKey(Assignment $assignment): string
    {
        $shape = $assignment->questions
            ->map(fn ($question) => [
                (int) $question->id,
                $question->questionType(),
                $question->allowsMultipleAnswers(),
                $question->questionType() === 'enumeration'
                    ? count($question->answer_config['items'] ?? [])
                    : null,
                $question->choices->pluck('id')->map(fn ($id) => (int) $id)->all(),
            ])
            ->values()
            ->all();

        return substr(hash_hmac(
            'sha256',
            'structure:'.$assignment->id.':'.json_encode($shape),
            (string) config('app.key')
        ), 0, 32);
    }

    /**
     * Released answer key for text questions of a mixed assessment.
     */
    private function releasedAnswerKey(
        \App\Models\AssignmentQuestion $question
    ): ?array {
        return match ($question->questionType()) {
            'identification' => array_values(
                $question->answer_config['accepted_answers'] ?? []
            ),
            'enumeration' => collect($question->answer_config['items'] ?? [])
                ->map(fn ($item) => array_values($item['accepted_answers'] ?? []))
                ->values()
                ->all(),
            default => null,
        };
    }

    /*
    |--------------------------------------------------------------------------
    | Transform Submission Summary
    |--------------------------------------------------------------------------
    */

    private function transformSubmissionSummary(
        Submission $submission
    ): array {
        return [
            'id' =>
                $this->encryptId(
                    $submission->id
                ),

            'status' =>
                $submission->status,

            // Null while the attempt is running, so the student can resume it.
            'submitted_at' => $submission->isInProgress()
                ? null
                : $submission->submitted_at?->toIso8601String(),
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Transform Section
    |--------------------------------------------------------------------------
    */

    private function transformSection(
        Section $section
    ): array {
        return [
            'id' =>
                $this->encryptId(
                    $section->id
                ),

            'name' =>
                $section->name,

            'schedule' =>
                $section->schedule,

            'subject' =>
                $section->subject
                    ? [
                        'id' =>
                            $this->encryptId(
                                $section
                                    ->subject
                                    ->id
                            ),

                        'code' =>
                            $section
                                ->subject
                                ->code,

                        'name' =>
                            $section
                                ->subject
                                ->name,
                    ]
                    : null,

            'semester' =>
                $section->semester
                    ? [
                        'id' =>
                            $this->encryptId(
                                $section
                                    ->semester
                                    ->id
                            ),

                        'name' =>
                            $section
                                ->semester
                                ->name,

                        'school_year' =>
                            $section
                                ->semester
                                ->school_year,
                    ]
                    : null,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Transform Grade
    |--------------------------------------------------------------------------
    */

    private function transformGrade(
        Grade $grade
    ): array {
        // Students only: the score stays on the server until release, even
        // though the pages also hide it.
        $released = (bool) $grade->is_released;

        return [
            'id' =>
                $this->encryptId(
                    $grade->id
                ),

            'raw_score' =>
                $released ? $grade->raw_score : null,

            'max_score' =>
                $grade->max_score,

            'percentage' =>
                $released ? $grade->percentage : null,

            'remarks' =>
                $released ? $grade->remarks : null,

            'is_released' =>
                $released,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Ensure Student Enrollment
    |--------------------------------------------------------------------------
    */

    private function ensureStudentEnrolled(
        int $studentId,
        int $sectionId
    ): void {
        $enrolled = Enrollment::query()
            ->where('student_id', $studentId)
            ->where('section_id', $sectionId)
            ->where('status', 'active')
            ->exists();

        abort_unless(
            $enrolled,
            403
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Encrypt ID
    |--------------------------------------------------------------------------
    */

    /**
     * Encrypted ids issued during this request, so the same record gets the
     * same id everywhere in one response (e.g. a restored draft's answer
     * keys must match the question and choice ids sent with it).
     *
     * @var array<string, string>
     */
    private array $encryptedIds = [];

    private function encryptId(
        int|string $id
    ): string {
        return $this->encryptedIds[(string) $id] ??= Crypt::encryptString(
            (string) $id
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Decrypt ID
    |--------------------------------------------------------------------------
    */

    private function tryDecryptId(
        string $id
    ): ?int {
        try {
            $value = Crypt::decryptString($id);
        } catch (\Throwable) {
            return null;
        }

        return ctype_digit($value) ? (int) $value : null;
    }

    private function decryptId(
        string $id
    ): int {
        try {
            return (int) Crypt::decryptString($id);
        } catch (\Throwable $e) {
            abort(
                422,
                'Invalid encrypted ID.'
            );
        }
    }
}
