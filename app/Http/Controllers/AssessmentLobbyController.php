<?php

namespace App\Http\Controllers;

use App\Models\AssessmentSession;
use App\Models\Assignment;
use App\Models\Enrollment;
use App\Models\SessionParticipant;
use App\Models\Student;
use App\Models\Submission;
use App\Services\ExamAttemptService;
use App\Services\LobbyService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/*
 * Faculty routes are named "assignments.lobby.*" with an {id} parameter so
 * faculty.resource checks that the section belongs to the signed-in teacher.
 */
class AssessmentLobbyController extends Controller
{
    public function __construct(private LobbyService $lobbies) {}

    /* Teacher */

    public function room(string $id): Response
    {
        $assignment = $this->assignment($id)->load('section.subject');

        return Inertia::render('assignments/Lobby', [
            'assignment' => [
                'id' => $id,
                'title' => $assignment->title,
                'section' => $assignment->section->subject->code.' · '.$assignment->section->name,
                'proctoring_enabled' => (bool) $assignment->proctoring_enabled,
            ],
        ]);
    }

    public function show(string $id): JsonResponse
    {
        return $this->board($this->assignment($id), 'Lobby loaded.');
    }

    public function store(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'duration_minutes' => ['required', 'integer', 'min:1', 'max:600'],
            'violation_limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            'violation_action' => ['nullable', Rule::in(AssessmentSession::ACTIONS)],
        ]);
        $assignment = $this->assignment($id);

        $error = DB::transaction(function () use ($assignment, $validated, $request) {
            $locked = Assignment::query()->whereKey($assignment->id)->lockForUpdate()->firstOrFail();

            if ($reason = $this->blockedReason($locked)) {
                return $reason;
            }

            AssessmentSession::create([
                'assignment_id' => $locked->id,
                'created_by' => $request->user()->id,
                'duration_minutes' => $validated['duration_minutes'],
                'violation_limit' => $locked->proctoring_enabled ? ($validated['violation_limit'] ?? null) : null,
                'violation_action' => $validated['violation_action'] ?? 'warn',
            ]);

            return null;
        });

        return $error ? $this->refuse($error) : $this->board($assignment, 'Lobby opened. Students can now join.');
    }

    public function start(string $id): JsonResponse
    {
        $assignment = $this->assignment($id);

        $error = DB::transaction(function () use ($assignment) {
            $locked = Assignment::query()->whereKey($assignment->id)->lockForUpdate()->firstOrFail();
            $session = $locked->lobby()->lockForUpdate()->first();

            if (! $session) {
                return 'Open the lobby first.';
            }

            // A repeated click must not move the end time.
            if ($session->started_at) {
                return null;
            }

            if (! $locked->is_published || $locked->isPastDue()) {
                return 'Publish the assessment and check its due date before starting.';
            }

            $session->update(['started_at' => now(), 'ends_at' => $session->endTime($locked)]);

            return null;
        });

        return $error ? $this->refuse($error) : $this->board($assignment, 'The assessment has started.');
    }

    /** Reopens an ended session for the students who never started. */
    public function makeup(Request $request, string $id, ExamAttemptService $attempts): JsonResponse
    {
        $validated = $request->validate([
            'students' => ['sometimes', 'array', 'min:1'],
            'students.*' => ['string'],
        ]);
        $assignment = $this->assignment($id);
        // Left out, everyone who never started is admitted.
        $selected = isset($validated['students'])
            ? array_map(fn (string $student) => $this->decrypt($student), $validated['students'])
            : null;

        // Close what the last round left behind, so it cannot be mixed up with this one.
        $attempts->finalizeExpired($assignment->id);

        $error = DB::transaction(function () use ($assignment, $selected) {
            $locked = Assignment::query()->whereKey($assignment->id)->lockForUpdate()->firstOrFail();
            $session = $locked->lobby()->lockForUpdate()->first();
            $missed = $this->missed($locked)->pluck('student_id')->all();

            $reason = match (true) {
                $session?->state() !== AssessmentSession::ENDED => 'A make-up session opens after the session has ended.',
                ! $locked->is_published => 'Publish the assessment first.',
                $locked->isPastDue() => 'Extend the due date before opening a make-up session.',
                $missed === [] => 'Every enrolled student has already started.',
                $selected !== null && array_diff($selected, $missed) !== [] => 'Pick only students who have not started.',
                default => null,
            };

            if ($reason) {
                return $reason;
            }

            $startedAt = now()->startOfSecond();
            $session->update(['makeup_started_at' => $startedAt, 'ends_at' => $session->endTime($locked)]);

            foreach ($selected ?? $missed as $studentId) {
                $session->participants()
                    // Not online until their page checks in.
                    ->firstOrCreate(['student_id' => $studentId], ['joined_at' => $startedAt, 'last_seen_at' => $startedAt->copy()->subHour()])
                    ->update(['makeup_started_at' => $startedAt]);
            }

            return null;
        });

        return $error ? $this->refuse($error) : $this->board($assignment, 'Make-up session opened. It has started.');
    }

    /** Ends a running session early and submits what students have saved. */
    public function end(string $id, ExamAttemptService $attempts): JsonResponse
    {
        $assignment = $this->assignment($id);

        if ($assignment->lobby?->state() !== AssessmentSession::RUNNING) {
            return $this->refuse('Only a running session can be ended.');
        }

        // Moving the end time first stops anyone else from starting.
        $endedAt = now();
        $assignment->lobby->update(['ends_at' => $endedAt]);

        $open = Submission::query()
            ->where('assignment_id', $assignment->id)
            ->whereNotNull('started_at')
            ->whereNull('finalized_at');

        // Closes the attempts even if the work below is cut short: the
        // scheduled finalizer then submits whatever is left.
        (clone $open)->update(['expires_at' => $endedAt]);

        // Submitting a full class takes a while, so the teacher is not kept
        // waiting. The board shows each attempt as it is submitted.
        defer(fn () => $open->get()->each(
            fn (Submission $submission) => $attempts->submitNow($submission, 'session_ended_by_teacher', $endedAt)
        ));

        return $this->board($assignment, 'Session ended.');
    }

    public function destroy(string $id): JsonResponse
    {
        $assignment = $this->assignment($id);
        $session = $assignment->lobby;

        if ($session?->started_at) {
            return $this->refuse('A started assessment cannot be cancelled.');
        }

        $session?->delete();

        return $this->board($assignment, 'Lobby closed.');
    }

    public function warn(Request $request, string $id, string $participant): JsonResponse
    {
        $validated = $request->validate(['message' => ['required', 'string', 'max:200']]);
        $assignment = $this->assignment($id);

        $this->participant($assignment, $participant)->messages()->create(['body' => $validated['message']]);

        return $this->board($assignment, 'Warning sent.');
    }

    public function unlock(string $id, string $participant): JsonResponse
    {
        $assignment = $this->assignment($id);
        $target = $this->participant($assignment, $participant);
        $submission = $this->submission($assignment, $target->student_id);

        // Earlier violations are forgiven, so the limit counts afresh.
        $target->update([
            'locked_at' => null,
            'forgiven_violations' => $submission ? $this->lobbies->violations($submission) : 0,
        ]);

        return $this->board($assignment, 'Student unlocked.');
    }

    public function submit(string $id, string $participant, ExamAttemptService $attempts): JsonResponse
    {
        $assignment = $this->assignment($id);
        $target = $this->participant($assignment, $participant);

        if (! $target->locked_at) {
            return $this->refuse('Only a locked attempt can be submitted for a student.');
        }

        $submission = $this->submission($assignment, $target->student_id);

        if (! $submission || ! $attempts->submitNow($submission, 'submitted_by_teacher')) {
            return $this->refuse('There is no open attempt to submit.');
        }

        return $this->board($assignment, 'Attempt submitted.');
    }

    /** Undo an accidental submission. */
    public function reopen(Request $request, string $id, string $participant, ExamAttemptService $attempts): JsonResponse
    {
        $minutes = $request->validate(['minutes' => ['nullable', 'integer', 'min:1', 'max:600']])['minutes'] ?? null;
        $assignment = $this->assignment($id);
        $submission = $this->submission($assignment, $this->participant($assignment, $participant)->student_id);

        if (! $submission) {
            return $this->refuse('This attempt has not been submitted.');
        }

        $error = $attempts->reopen($submission, $request->user()->id, $minutes === null ? null : (int) $minutes);

        return $error ? $this->refuse($error) : $this->board($assignment, 'Attempt reopened.');
    }

    public function resetNickname(string $id, string $participant): JsonResponse
    {
        $assignment = $this->assignment($id);
        $this->participant($assignment, $participant)->update(['nickname' => null]);

        return $this->board($assignment, 'Nickname removed.');
    }

    /* Student */

    public function join(Request $request, string $assignmentId): Response|RedirectResponse
    {
        [$assignment, $student] = $this->enrolled($request, $assignmentId);
        $assignment->load('section.subject');

        if (! $this->lobbies->waitReason($assignment, $this->submission($assignment, $student->id), $student->id)) {
            return redirect()->route('assignments.submit', $assignmentId);
        }

        return Inertia::render('student/Lobby', [
            'assignment' => [
                'id' => $assignmentId,
                'title' => $assignment->title,
                'section' => $assignment->section->subject->code.' · '.$assignment->section->name,
            ],
            'avatars' => SessionParticipant::AVATARS,
            'requiresLobby' => (bool) $assignment->requires_lobby,
        ]);
    }

    /** Polled by the lobby and by the attempt page; calling it joins. */
    public function ping(Request $request, string $assignmentId): JsonResponse
    {
        $validated = $request->validate(['seen' => ['nullable', 'array', 'max:20'], 'seen.*' => ['integer']]);
        [$assignment, $student] = $this->enrolled($request, $assignmentId);
        $session = $assignment->lobby;

        if (! $session) {
            return response()->json(['success' => true, 'message' => 'No lobby is open.', 'data' => null]);
        }

        $me = $this->lobbies->join($session, $student->id);
        $submission = $this->submission($assignment, $student->id);
        if (! empty($validated['seen'])) {
            $me->messages()->whereKey($validated['seen'])->update(['read_at' => now()]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Joined.',
            'data' => [
                ...$session->snapshot(),
                'me' => $me->card(),
                'players' => $session->state() === AssessmentSession::WAITING
                    ? $session->participants()->orderBy('joined_at')->orderBy('id')->get()
                        ->map(fn ($participant) => [...$participant->card(), 'you' => $participant->id === $me->id])
                        ->all()
                    : [],
                'locked' => $me->locked_at !== null,
                'warnings' => $me->messages()->whereNull('read_at')->get(['id', 'body'])->toArray(),
                'finalized' => $submission?->finalized_at !== null,
                // Null once the assessment page can take over.
                'wait_reason' => $this->lobbies->waitReason($assignment, $submission, $student->id),
            ],
        ]);
    }

    public function profile(Request $request, string $assignmentId): JsonResponse
    {
        $validated = $request->validate([
            'nickname' => ['required', 'string', 'min:2', 'max:20', 'regex:/^[\pL\pN _-]+$/u'],
            'avatar' => ['required', Rule::in(SessionParticipant::AVATARS)],
        ]);
        [$assignment, $student] = $this->enrolled($request, $assignmentId);
        $session = $assignment->lobby;

        if ($session?->state() !== AssessmentSession::WAITING) {
            return $this->refuse('You can only change your character while waiting.');
        }

        $me = $this->lobbies->join($session, $student->id);
        $taken = $session->participants()
            ->whereKeyNot($me->id)
            ->whereRaw('LOWER(nickname) = ?', [mb_strtolower($validated['nickname'])])
            ->exists();

        if ($taken) {
            return $this->refuse('That nickname is taken.');
        }

        $me->update($validated);

        return response()->json(['success' => true, 'message' => 'Character saved.', 'data' => $me->card()]);
    }

    /* Helpers */

    private function assignment(string $id): Assignment
    {
        return Assignment::findOrFail($this->decrypt($id));
    }

    private function decrypt(string $id): int
    {
        try {
            return (int) Crypt::decryptString($id);
        } catch (\Throwable) {
            abort(404);
        }
    }

    /** A participant of this assignment's lobby only. */
    private function participant(Assignment $assignment, string $id): SessionParticipant
    {
        abort_unless($assignment->lobby, 404);

        return $assignment->lobby->participants()->findOrFail($this->decrypt($id));
    }

    private function submission(Assignment $assignment, int $studentId): ?Submission
    {
        return Submission::query()
            ->where('assignment_id', $assignment->id)
            ->where('student_id', $studentId)
            ->first();
    }

    /** @return array{Assignment, Student} */
    private function enrolled(Request $request, string $assignmentId): array
    {
        $assignment = $this->assignment($assignmentId);
        $student = Student::forUser($request->user());

        abort_unless($assignment->is_published, 404);
        abort_unless($student && Enrollment::query()
            ->where('student_id', $student->id)
            ->where('section_id', $assignment->section_id)
            ->where('status', 'active')
            ->exists(), 403);

        return [$assignment, $student];
    }

    /** Actively enrolled students who have not started an attempt. */
    private function missed(Assignment $assignment): Builder
    {
        return Enrollment::query()
            ->where('section_id', $assignment->section_id)
            ->where('status', 'active')
            ->whereNotIn('student_id', Submission::query()
                ->select('student_id')
                ->where('assignment_id', $assignment->id)
                ->whereNotNull('started_at'));
    }

    private function blockedReason(Assignment $assignment): ?string
    {
        return match (true) {
            $assignment->lobby()->exists() => 'A lobby already exists for this assessment.',
            ! $assignment->isQuestionBased() => 'Lobbies support multiple-choice and mixed assessments only.',
            ! $assignment->is_published => 'Publish the assessment first.',
            $assignment->isPastDue() => 'The due date has passed.',
            $assignment->submissions()->exists() => 'Students have already started this assessment.',
            default => null,
        };
    }

    private function refuse(string $message): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message], 422);
    }

    /** Everything the teacher's lobby page shows. */
    private function board(Assignment $assignment, string $message): JsonResponse
    {
        $assignment->unsetRelation('lobby');
        $session = $assignment->lobby;
        $participants = [];
        $missed = $session?->state() === AssessmentSession::ENDED
            ? $this->missed($assignment)->with('student')->get()
            : collect();

        if ($session) {
            $submissions = Submission::query()
                ->where('assignment_id', $assignment->id)
                ->with(LobbyService::withActivity())
                ->get()
                ->keyBy('student_id');

            $participants = $session->participants()->with('student')->orderBy('joined_at')->orderBy('id')->get()
                ->map(function (SessionParticipant $participant) use ($submissions) {
                    $submission = $submissions->get($participant->student_id);

                    return [
                        'id' => Crypt::encryptString((string) $participant->id),
                        // Encrypted ids change every time; this one does not.
                        'key' => substr(hash_hmac('sha256', "participant:{$participant->id}", (string) config('app.key')), 0, 16),
                        ...$participant->card(),
                        'name' => $participant->student->full_name,
                        'online' => $participant->isOnline(),
                        'locked' => $participant->locked_at !== null,
                        'status' => match (true) {
                            $submission?->finalized_at !== null => 'submitted',
                            $submission?->started_at !== null => 'in_progress',
                            default => 'waiting',
                        },
                        'answered' => $this->lobbies->answered($submission),
                        'violations' => $submission ? $this->lobbies->violations($submission) : 0,
                        'closed_reason' => $submission?->closedReason(),
                        'retake_request' => $submission?->retakeRequest(),
                        'submission_id' => $submission ? Crypt::encryptString((string) $submission->id) : null,
                    ];
                })->all();
        }

        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => [
                'session' => $session ? [
                    ...$session->snapshot(),
                    'violation_limit' => $session->violation_limit,
                    'violation_action' => $session->violation_action,
                ] : null,
                'participants' => $participants,
                'leaderboard' => array_map(
                    fn (array $row) => array_diff_key($row, ['student_id' => 0]),
                    $this->lobbies->leaderboard($assignment, releasedOnly: false)
                ),
                'questions' => $assignment->questions()->count(),
                'enrolled' => Enrollment::query()
                    ->where('section_id', $assignment->section_id)
                    ->where('status', 'active')
                    ->count(),
                'missed' => $missed->count(),
                'missed_students' => $missed->map(fn (Enrollment $enrollment) => [
                    'id' => Crypt::encryptString((string) $enrollment->student_id),
                    'key' => substr(hash_hmac('sha256', "student:{$enrollment->student_id}", (string) config('app.key')), 0, 16),
                    'name' => $enrollment->student->full_name,
                ])->sortBy('name')->values()->all(),
                'blocked_reason' => $session ? null : $this->blockedReason($assignment),
                'default_duration' => $assignment->duration_minutes,
            ],
        ]);
    }
}
