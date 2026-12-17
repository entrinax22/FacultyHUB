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

    /* Teacher: the list of lobbies */

    public function index(string $id): Response
    {
        return Inertia::render('assignments/Lobbies', ['assignment' => $this->header($id)]);
    }

    public function data(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(AssessmentSession::STATES)],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);
        $assignment = $this->assignment($id);
        $search = trim((string) ($validated['search'] ?? ''));

        $lobbies = $assignment->lobbies()
            ->with('creator:id,name')
            ->withCount('participants')
            ->when($validated['status'] ?? null, fn ($query, $status) => $query->inState($status))
            ->when($search !== '', fn ($query) => $query->where(fn ($match) => $match
                ->where('code', 'like', '%'.strtoupper($search).'%')
                ->orWhereHas('creator', fn ($creator) => $creator->whereRaw('LOWER(name) LIKE ?', ['%'.mb_strtolower($search).'%']))
                ->when(preg_match('/^(?:lobby\s*)?(\d{1,4})$/i', $search, $number), fn ($either) => $either->orWhere('number', (int) $number[1]))))
            ->orderByDesc('number')
            ->paginate((int) ($validated['per_page'] ?? 10));

        return response()->json([
            'success' => true,
            'message' => 'Lobbies loaded.',
            'data' => collect($lobbies->items())->map(fn (AssessmentSession $lobby) => [
                'id' => Crypt::encryptString((string) $lobby->id),
                ...$this->details($lobby),
                'students' => $lobby->participants_count,
                'opened_by' => $lobby->creator?->name,
            ])->all(),
            'pagination' => [
                'current_page' => $lobbies->currentPage(),
                'last_page' => $lobbies->lastPage(),
                'per_page' => $lobbies->perPage(),
                'total' => $lobbies->total(),
                'from' => $lobbies->firstItem(),
                'to' => $lobbies->lastItem(),
                'has_more_pages' => $lobbies->hasMorePages(),
            ],
            'summary' => [
                'enrolled' => $this->enrollments($assignment)->count(),
                'not_started' => $this->notStarted($assignment),
                'blocked_reason' => $this->blockedReason($assignment),
                'default_duration' => $assignment->duration_minutes,
                'leaderboard' => array_map(
                    fn (array $row) => array_diff_key($row, ['student_id' => 0]),
                    $this->lobbies->leaderboard($assignment, releasedOnly: false)
                ),
            ],
        ]);
    }

    public function store(Request $request, string $id): JsonResponse
    {
        $validated = $this->settings($request);
        $assignment = $this->assignment($id);

        [$lobby, $error] = DB::transaction(function () use ($assignment, $validated, $request) {
            $locked = $this->locked($assignment);

            if ($reason = $this->blockedReason($locked)) {
                return [null, $reason];
            }

            return [$locked->lobbies()->create([
                ...$this->rules($locked, $validated),
                'created_by' => $request->user()->id,
                'number' => (int) $locked->lobbies()->max('number') + 1,
                'code' => AssessmentSession::newCode(),
            ]), null];
        });

        return $error ? $this->refuse($error) : $this->board($assignment, $lobby, "Lobby opened. Students join with the code {$lobby->code}.");
    }

    /* Teacher: one lobby */

    public function room(string $id, string $lobby): Response
    {
        $session = $this->lobby($this->assignment($id), $lobby);

        return Inertia::render('assignments/Lobby', [
            'assignment' => $this->header($id),
            'lobby' => ['id' => $lobby, 'number' => $session->number],
        ]);
    }

    public function show(string $id, string $lobby): JsonResponse
    {
        $assignment = $this->assignment($id);

        return $this->board($assignment, $this->lobby($assignment, $lobby), 'Lobby loaded.');
    }

    public function update(Request $request, string $id, string $lobby): JsonResponse
    {
        $validated = $this->settings($request);

        return $this->change($id, $lobby, 'Lobby updated.', function (AssessmentSession $session, Assignment $assignment) use ($validated) {
            if ($session->started_at) {
                return 'A started lobby cannot be changed.';
            }

            $session->update($this->rules($assignment, $validated));

            return null;
        });
    }

    /** Replaces a code that reached the wrong people. Those who joined stay. */
    public function renewCode(string $id, string $lobby): JsonResponse
    {
        return $this->change($id, $lobby, 'New code ready. The old one no longer works.', function (AssessmentSession $session) {
            if ($session->started_at) {
                return 'The code can only change before the lobby starts.';
            }

            $session->update(['code' => AssessmentSession::newCode()]);

            return null;
        });
    }

    public function start(string $id, string $lobby): JsonResponse
    {
        return $this->change($id, $lobby, 'The assessment has started.', function (AssessmentSession $session, Assignment $assignment) {
            // A repeated click must not move the end time.
            if ($session->started_at) {
                return null;
            }

            if (! $assignment->is_published || $assignment->isPastDue()) {
                return 'Publish the assessment and check its due date before starting.';
            }

            $session->update(['started_at' => now(), 'ends_at' => $session->endTime($assignment)]);

            return null;
        });
    }

    /**
     * Ends a running lobby early and submits what its students have saved.
     * Attempts of other lobbies, reopened ones included, are not touched.
     */
    public function end(string $id, string $lobby, ExamAttemptService $attempts): JsonResponse
    {
        $endedAt = now();

        return $this->change($id, $lobby, 'Lobby ended.', function (AssessmentSession $session) use ($attempts, $endedAt) {
            if ($session->state() !== AssessmentSession::RUNNING) {
                return 'Only a running lobby can be ended.';
            }

            // The assignment is locked, so nobody can start in between.
            $session->update(['ends_at' => $endedAt]);

            $open = $session->submissions()->whereNotNull('started_at')->whereNull('finalized_at');
            $ids = (clone $open)->pluck('id');

            // Closes the attempts even if the work below is cut short: the
            // scheduled finalizer then submits whatever is left.
            $open->update(['expires_at' => $endedAt]);

            // Submitting a full lobby takes a while, so the teacher is not kept
            // waiting. The board shows each attempt as it is submitted.
            defer(fn () => Submission::query()->whereKey($ids)->get()->each(
                fn (Submission $submission) => $attempts->submitNow($submission, 'session_ended_by_teacher', $endedAt)
            ));

            return null;
        });
    }

    public function destroy(string $id, string $lobby): JsonResponse
    {
        $assignment = $this->assignment($id);
        $session = $this->lobby($assignment, $lobby);

        $error = DB::transaction(function () use ($assignment, $session) {
            $this->locked($assignment);

            if ($session->refresh()->started_at) {
                return 'A started lobby is kept and cannot be deleted.';
            }

            $session->delete();

            return null;
        });

        return $error ? $this->refuse($error) : response()->json(['success' => true, 'message' => 'Lobby deleted.', 'data' => null]);
    }

    /** Takes out a student who joined by mistake. They may join again with a code. */
    public function remove(string $id, string $lobby, string $participant): JsonResponse
    {
        return $this->change($id, $lobby, 'Student removed.', function (AssessmentSession $session) use ($participant) {
            $target = $this->participant($session, $participant);

            if ($session->state() === AssessmentSession::ENDED
                || $session->submissions()->where('student_id', $target->student_id)->whereNotNull('started_at')->exists()) {
                return 'Only a student who has not started can be removed.';
            }

            $target->delete();

            return null;
        });
    }

    public function warn(Request $request, string $id, string $lobby, string $participant): JsonResponse
    {
        $validated = $request->validate(['message' => ['required', 'string', 'max:200']]);
        $assignment = $this->assignment($id);
        $session = $this->lobby($assignment, $lobby);

        $this->participant($session, $participant)->messages()->create(['body' => $validated['message']]);

        return $this->board($assignment, $session, 'Warning sent.');
    }

    public function unlock(string $id, string $lobby, string $participant): JsonResponse
    {
        $assignment = $this->assignment($id);
        $session = $this->lobby($assignment, $lobby);
        $target = $this->participant($session, $participant);
        $submission = $this->attempt($session, $target->student_id);

        // Earlier violations are forgiven, so the limit counts afresh.
        $target->update([
            'locked_at' => null,
            'forgiven_violations' => $submission ? $this->lobbies->violations($submission) : 0,
        ]);

        return $this->board($assignment, $session, 'Student unlocked.');
    }

    public function submit(string $id, string $lobby, string $participant, ExamAttemptService $attempts): JsonResponse
    {
        $assignment = $this->assignment($id);
        $session = $this->lobby($assignment, $lobby);
        $target = $this->participant($session, $participant);

        if (! $target->locked_at) {
            return $this->refuse('Only a locked attempt can be submitted for a student.');
        }

        $submission = $this->attempt($session, $target->student_id);

        if (! $submission || ! $attempts->submitNow($submission, 'submitted_by_teacher')) {
            return $this->refuse('There is no open attempt to submit.');
        }

        return $this->board($assignment, $session, 'Attempt submitted.');
    }

    /** Undo an accidental submission. */
    public function reopen(Request $request, string $id, string $lobby, string $participant, ExamAttemptService $attempts): JsonResponse
    {
        $minutes = $request->validate(['minutes' => ['nullable', 'integer', 'min:1', 'max:600']])['minutes'] ?? null;
        $assignment = $this->assignment($id);
        $session = $this->lobby($assignment, $lobby);
        $submission = $this->attempt($session, $this->participant($session, $participant)->student_id);

        if (! $submission) {
            return $this->refuse('This attempt has not been submitted.');
        }

        $error = $attempts->reopen($submission, $request->user()->id, $minutes === null ? null : (int) $minutes);

        return $error ? $this->refuse($error) : $this->board($assignment, $session, 'Attempt reopened.');
    }

    public function resetNickname(string $id, string $lobby, string $participant): JsonResponse
    {
        $assignment = $this->assignment($id);
        $session = $this->lobby($assignment, $lobby);
        $this->participant($session, $participant)->update(['nickname' => null]);

        return $this->board($assignment, $session, 'Nickname removed.');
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
        ]);
    }

    /** Joins a lobby with the code the teacher gives. */
    public function enter(Request $request, string $assignmentId): JsonResponse
    {
        $validated = $request->validate(['code' => ['required', 'string', 'max:20']]);
        [$assignment, $student] = $this->enrolled($request, $assignmentId);

        if ($error = $this->lobbies->enter($assignment, $student->id, $validated['code'])) {
            return $this->refuse($error);
        }

        return response()->json(['success' => true, 'message' => 'You joined the lobby.', 'data' => null]);
    }

    /** Polled by the waiting page and by the attempt page. It never joins. */
    public function ping(Request $request, string $assignmentId): JsonResponse
    {
        $validated = $request->validate(['seen' => ['nullable', 'array', 'max:20'], 'seen.*' => ['integer']]);
        [$assignment, $student] = $this->enrolled($request, $assignmentId);
        $submission = $this->submission($assignment, $student->id);
        $session = $this->lobbies->lobbyFor($assignment, $submission, $student->id);
        $me = $session?->participants()->where('student_id', $student->id)->first();

        $me?->update(['last_seen_at' => now()]);

        if ($me && ! empty($validated['seen'])) {
            $me->messages()->whereKey($validated['seen'])->update(['read_at' => now()]);
        }

        return response()->json([
            'success' => true,
            'message' => $session ? 'In the lobby.' : 'Not in a lobby.',
            'data' => [
                ...($session?->snapshot() ?? []),
                'me' => $me?->card(),
                'players' => $me && $session->state() === AssessmentSession::WAITING
                    ? $session->participants()->orderBy('joined_at')->orderBy('id')->get()
                        ->map(fn ($participant) => [
                            'key' => $participant->publicKey(),
                            ...$participant->card(),
                            'you' => $participant->id === $me->id,
                        ])
                        ->all()
                    : [],
                'locked' => $me?->locked_at !== null,
                'warnings' => $me ? $me->messages()->whereNull('read_at')->get(['id', 'body'])->toArray() : [],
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
        $session = $this->lobbies->lobbyFor($assignment, $this->submission($assignment, $student->id), $student->id);

        if ($session?->state() !== AssessmentSession::WAITING) {
            return $this->refuse('You can only change your character while waiting in a lobby.');
        }

        $me = $session->participants()->where('student_id', $student->id)->firstOrFail();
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

    /** A lobby of this assignment only. */
    private function lobby(Assignment $assignment, string $id): AssessmentSession
    {
        return $assignment->lobbies()->findOrFail($this->decrypt($id));
    }

    /** A participant of this lobby only. */
    private function participant(AssessmentSession $session, string $id): SessionParticipant
    {
        return $session->participants()->findOrFail($this->decrypt($id));
    }

    /** The attempt a student made in this lobby. */
    private function attempt(AssessmentSession $session, int $studentId): ?Submission
    {
        return $session->submissions()->where('student_id', $studentId)->first();
    }

    private function locked(Assignment $assignment): Assignment
    {
        return Assignment::query()->whereKey($assignment->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * Changes one lobby under the assignment's lock, so it cannot interleave
     * with a student joining or starting.
     *
     * @param  callable(AssessmentSession, Assignment): ?string  $work  returns an error, or null
     */
    private function change(string $id, string $lobby, string $message, callable $work): JsonResponse
    {
        $assignment = $this->assignment($id);
        $session = $this->lobby($assignment, $lobby);

        $error = DB::transaction(function () use ($assignment, $session, $work) {
            $locked = $this->locked($assignment);

            return $work($session->refresh(), $locked);
        });

        return $error ? $this->refuse($error) : $this->board($assignment, $session, $message);
    }

    private function settings(Request $request): array
    {
        return $request->validate([
            'duration_minutes' => ['required', 'integer', 'min:1', 'max:600'],
            'violation_limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            'violation_action' => ['nullable', Rule::in(AssessmentSession::ACTIONS)],
        ]);
    }

    private function rules(Assignment $assignment, array $validated): array
    {
        return [
            'duration_minutes' => $validated['duration_minutes'],
            'violation_limit' => $assignment->proctoring_enabled ? ($validated['violation_limit'] ?? null) : null,
            'violation_action' => $validated['violation_action'] ?? 'warn',
        ];
    }

    private function header(string $id): array
    {
        $assignment = $this->assignment($id)->load('section.subject');

        return [
            'id' => $id,
            'title' => $assignment->title,
            'section' => $assignment->section->subject->code.' · '.$assignment->section->name,
            'proctoring_enabled' => (bool) $assignment->proctoring_enabled,
        ];
    }

    /** What only the teacher sees of a lobby. */
    private function details(AssessmentSession $session): array
    {
        return [
            ...$session->snapshot(),
            'code' => $session->code,
            'capacity' => AssessmentSession::CAPACITY,
            'violation_limit' => $session->violation_limit,
            'violation_action' => $session->violation_action,
        ];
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

    private function enrollments(Assignment $assignment): Builder
    {
        return Enrollment::query()->where('section_id', $assignment->section_id)->where('status', 'active');
    }

    /** Actively enrolled students who have not started an attempt. */
    private function notStarted(Assignment $assignment): int
    {
        return $this->enrollments($assignment)
            ->whereNotIn('student_id', Submission::query()
                ->select('student_id')
                ->where('assignment_id', $assignment->id)
                ->whereNotNull('started_at'))
            ->count();
    }

    private function blockedReason(Assignment $assignment): ?string
    {
        return match (true) {
            ! $assignment->isQuestionBased() => 'Lobbies support multiple-choice and mixed assessments only.',
            ! $assignment->is_published => 'Publish the assessment first.',
            $assignment->isPastDue() => 'The due date has passed. Extend it to open a lobby.',
            // Attempts made without a lobby follow their own timer.
            ! $assignment->lobbies()->whereNotNull('started_at')->exists()
                && $assignment->submissions()->exists() => 'Students have already started this assessment.',
            default => null,
        };
    }

    private function refuse(string $message): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message], 422);
    }

    /** Everything the teacher's page for one lobby shows. */
    private function board(Assignment $assignment, AssessmentSession $session, string $message): JsonResponse
    {
        $submissions = $session->submissions()
            ->with(LobbyService::withActivity())
            ->get()
            ->keyBy('student_id');

        $participants = $session->participants()->with('student')->orderBy('joined_at')->orderBy('id')->get()
            ->map(function (SessionParticipant $participant) use ($submissions) {
                $submission = $submissions->get($participant->student_id);

                return [
                    'id' => Crypt::encryptString((string) $participant->id),
                    // Encrypted ids change every time; this one does not.
                    'key' => $participant->publicKey(),
                    ...$participant->card(),
                    'name' => $participant->student->full_name,
                    'online' => $participant->isOnline(),
                    // The lock outlives the attempt, but then means nothing.
                    'locked' => $participant->locked_at !== null && $submission?->finalized_at === null,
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

        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => [
                'id' => Crypt::encryptString((string) $session->id),
                'session' => $this->details($session),
                'participants' => $participants,
                'questions' => $assignment->questions()->count(),
            ],
        ]);
    }
}
