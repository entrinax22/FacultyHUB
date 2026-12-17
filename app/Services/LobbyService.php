<?php

namespace App\Services;

use App\Models\AssessmentSession;
use App\Models\Assignment;
use App\Models\Section;
use App\Models\SessionParticipant;
use App\Models\Submission;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Joining a lobby and acting on proctoring violations. */
class LobbyService
{
    /** Events that count against the limit (window resizing does not). */
    private const VIOLATIONS = ['tab_hidden', 'fullscreen_exited', 'copy_detected', 'paste_detected', 'cut_detected'];

    /** Events that show the student is back; 'heartbeat' is a (re)opened exam page. */
    private const RETURNS = ['tab_visible', 'heartbeat'];

    /** A teacher reopening an attempt, and the student coming back to it. */
    private const REOPENINGS = ['attempt_reopened', 'attempt_resumed'];

    /** One action, such as switching apps, fires several events at once. */
    private const INCIDENT_SECONDS = 3;

    /** Share of the points that counts as passing when none is set. */
    private const DEFAULT_PASSING = 0.75;

    public const LAST_WARNING = 'One more violation will submit your exam automatically. Stay on this page.';

    public const LIMIT_WARNING = 'You reached the violation limit. Your teacher has been notified.';

    public function __construct(private ExamAttemptService $attempts) {}

    /**
     * The lobby a student is in: the one their attempt was started in, or
     * else the last one they joined.
     */
    public function lobbyFor(Assignment $assignment, ?Submission $submission, int $studentId): ?AssessmentSession
    {
        if ($submission?->started_at) {
            return $submission->lobby;
        }

        return SessionParticipant::query()
            ->where('student_id', $studentId)
            ->whereHas('session', fn ($query) => $query->where('assignment_id', $assignment->id))
            ->with('session')
            ->latest('id')
            ->first()
            ?->session;
    }

    /**
     * Puts a student in the lobby with this code, taking them out of any other
     * open one. Returns an error message, or null.
     */
    public function enter(Assignment $assignment, int $studentId, string $code): ?string
    {
        $code = strtoupper(preg_replace('/[\s-]+/', '', $code));

        return DB::transaction(function () use ($assignment, $studentId, $code) {
            // One join at a time, so a lobby cannot overfill and a student
            // cannot switch while their attempt is being started.
            $locked = Assignment::query()->whereKey($assignment->id)->lockForUpdate()->firstOrFail();
            $session = $locked->lobbies()->where('code', $code)->first();

            $error = match (true) {
                Submission::query()
                    ->where('assignment_id', $locked->id)
                    ->where('student_id', $studentId)
                    ->where(fn ($query) => $query->whereNotNull('started_at')->orWhereNotNull('finalized_at'))
                    ->exists() => 'You have already started this assessment.',
                $locked->isPastDue() => 'The due date has passed.',
                ! $session => 'That code is not correct. Check it with your teacher.',
                $session->state() === AssessmentSession::ENDED => 'That lobby has ended. Ask your teacher for a new code.',
                default => null,
            };

            if ($error) {
                return $error;
            }

            if ($session->participants()->where('student_id', $studentId)->exists()) {
                return null;
            }

            if ($session->participants()->count() >= AssessmentSession::CAPACITY) {
                return 'This lobby is full. Ask your teacher for another code.';
            }

            // Ended lobbies keep their list of who joined.
            SessionParticipant::query()
                ->where('student_id', $studentId)
                ->whereIn('assessment_session_id', $locked->lobbies->reject(
                    fn (AssessmentSession $lobby) => $lobby->state() === AssessmentSession::ENDED
                )->modelKeys())
                ->delete();

            $session->participants()->create([
                'student_id' => $studentId, 'joined_at' => now(), 'last_seen_at' => now(),
            ]);

            return null;
        });
    }

    /**
     * Why a student cannot start yet: 'closed' (no lobby is open), 'code' (has
     * not joined one), 'waiting' or 'ended' (the lobby they joined). Null when
     * the assessment page applies: may start, has started, or is past due.
     */
    public function waitReason(Assignment $assignment, ?Submission $submission, int $studentId): ?string
    {
        if ($submission?->started_at || $submission?->finalized_at || $assignment->isPastDue()) {
            return null;
        }

        $lobbies = $assignment->lobbies;

        if ($lobbies->isEmpty()) {
            return $assignment->requires_lobby ? 'closed' : null;
        }

        $state = $this->lobbyFor($assignment, $submission, $studentId)?->state();

        return match ($state) {
            AssessmentSession::RUNNING => null,
            null => $lobbies->contains(fn (AssessmentSession $lobby) => $lobby->state() !== AssessmentSession::ENDED) ? 'code' : 'closed',
            default => $state,
        };
    }

    /** Why an assessment with lobbies cannot be unpublished now, or null. */
    public function unpublishBlockedReason(Assignment $assignment): ?string
    {
        // Nobody can wait or start after the due date.
        if ($assignment->isPastDue()) {
            return null;
        }

        if ($running = $assignment->lobbies()->inState(AssessmentSession::RUNNING)->first()) {
            return "Lobby {$running->number} is running. End it before unpublishing.";
        }

        $waiting = $assignment->lobbies()->inState(AssessmentSession::WAITING)->has('participants')->first();

        return $waiting
            ? "Students are waiting in Lobby {$waiting->number}. Delete that lobby before unpublishing."
            : null;
    }

    /**
     * Ends running lobbies, and their open attempts, no later than the due
     * date. Moving the due date later again gives no time back. Needs the
     * assignment's row lock.
     */
    public function shortenToDueDate(Assignment $assignment): void
    {
        if (! $assignment->due_date) {
            return;
        }

        $endsAt = $assignment->isPastDue() ? now() : $assignment->due_date;

        $assignment->lobbies()
            ->inState(AssessmentSession::RUNNING)
            ->where('ends_at', '>', $endsAt)
            ->get()
            ->each(function (AssessmentSession $lobby) use ($endsAt) {
                $lobby->update(['ends_at' => $endsAt]);
                $lobby->submissions()
                    ->whereNotNull('started_at')
                    ->whereNull('finalized_at')
                    ->where('expires_at', '>', $endsAt)
                    ->update(['expires_at' => $endsAt]);
            });
    }

    /** Eager load for violations(), leaving the other events in the database. */
    public static function withViolations(): array
    {
        return ['proctoringEvents' => fn ($query) => $query->whereIn('event_type', [...self::VIOLATIONS, ...self::RETURNS])];
    }

    /** Violations plus the log entries the teacher's board reports. */
    public static function withActivity(): array
    {
        return ['proctoringEvents' => fn ($query) => $query->whereIn('event_type', [...self::VIOLATIONS, ...self::RETURNS, ...Submission::LOG_EVENTS])];
    }

    /**
     * Incidents, not events: everything from leaving the page until coming
     * back is one violation, and so are events within a few seconds.
     */
    public function violations(Submission $submission): int
    {
        $count = 0;
        $last = null;
        $returned = null;
        $away = false;
        $types = [...self::VIOLATIONS, ...self::RETURNS];

        $events = $submission->relationLoaded('proctoringEvents')
            ? $submission->proctoringEvents->whereIn('event_type', $types)->sortBy('id')
            : $submission->proctoringEvents()->whereIn('event_type', $types)->orderBy('id')->get();

        foreach ($events as $event) {
            $at = $event->created_at->getTimestamp();

            if (in_array($event->event_type, self::RETURNS, true)) {
                $returned = $away ? $at : $returned;
                $away = false;

                continue;
            }

            if ($event->event_type === 'fullscreen_exited') {
                // The camera prompt can close fullscreen while the exam opens.
                if (($event->metadata['source'] ?? null) === 'monitoring_attached') {
                    continue;
                }

                // Browsers may report the exit only once the student is back.
                if ($away || ($returned !== null && $at - $returned <= self::INCIDENT_SECONDS)) {
                    continue;
                }
            }

            if ($event->event_type === 'tab_hidden') {
                if ($away) {
                    continue;
                }

                $away = true;
            }

            if ($last === null || $at - $last > self::INCIDENT_SECONDS) {
                $count++;
                $last = $at;
            }
        }

        return $count;
    }

    /** Applies the exam's violation action once the limit is reached. */
    public function enforce(Submission $submission): void
    {
        $session = $submission->lobby;

        if (! $session?->violation_limit) {
            return;
        }

        $participant = $session->participants()->firstOrCreate(
            ['student_id' => $submission->student_id],
            ['joined_at' => now(), 'last_seen_at' => now()]
        );

        $left = $session->violation_limit - ($this->violations($submission) - $participant->forgiven_violations);

        if ($left > 0) {
            if ($left === 1 && $session->violation_action === 'submit') {
                $participant->messages()->firstOrCreate(['body' => self::LAST_WARNING]);
            }

            return;
        }

        match ($session->violation_action) {
            'lock' => $participant->locked_at || $participant->update(['locked_at' => now()]),
            'submit' => $this->attempts->submitNow($submission, 'violation_limit_reached'),
            default => $participant->messages()->firstOrCreate(['body' => self::LIMIT_WARNING]),
        };
    }

    /**
     * Seconds spent answering: from the start of the lobby to the first
     * submission, plus each return to a reopened attempt until it was
     * submitted again. Needs proctoringEvents loaded with REOPENINGS.
     */
    private function secondsTaken(Submission $submission, CarbonInterface $startedAt): int
    {
        $seconds = 0;
        $from = $startedAt;
        $add = function (?CarbonInterface $until) use (&$seconds, &$from) {
            $seconds += $from && $until ? (int) max(0, $from->diffInSeconds($until)) : 0;
            $from = null;
        };

        foreach ($submission->proctoringEvents->whereIn('event_type', self::REOPENINGS)->sortBy('id') as $event) {
            if ($event->event_type === 'attempt_resumed') {
                $from = $event->created_at;

                continue;
            }

            $submittedAt = $event->metadata['submitted_at'] ?? null;
            $add($submittedAt ? Carbon::parse($submittedAt) : null);
        }

        // Nothing to add when the student never came back.
        $add($submission->submitted_at);

        return $seconds;
    }

    /**
     * One ranking for all of the assessment's lobbies. Highest score first;
     * the faster finish (see secondsTaken()) breaks
     * ties. Speed never changes a grade.
     *
     * @return list<array{student_id: int, name: string, rank: int, nickname: string, avatar: string, score: float, max_score: float, seconds: int, released: bool, lobby: int}>
     */
    public function leaderboard(Assignment $assignment, bool $releasedOnly): array
    {
        $assignment->loadMissing('lobbies.participants');
        $lobbies = $assignment->lobbies->whereNotNull('started_at')->keyBy('id');

        if ($lobbies->isEmpty()) {
            return [];
        }

        $players = $lobbies->map(fn (AssessmentSession $lobby) => $lobby->participants->keyBy('student_id'));

        $rows = Submission::query()
            ->whereIn('assessment_session_id', $lobbies->keys())
            ->whereNotNull('finalized_at')
            ->whereHas('grade', fn ($grade) => $grade->when($releasedOnly, fn ($query) => $query->where('is_released', true)))
            ->with(['grade', 'student', 'proctoringEvents' => fn ($query) => $query
                ->whereIn('event_type', [...self::VIOLATIONS, ...self::RETURNS, ...self::REOPENINGS])])
            ->get()
            ->map(fn (Submission $submission) => [
                'student_id' => $submission->student_id,
                'name' => $submission->student->full_name,
                ...($players[$submission->assessment_session_id]->get($submission->student_id)?->card() ?? ['nickname' => 'Player', 'avatar' => SessionParticipant::AVATARS[0]]),
                'score' => (float) $submission->grade->raw_score,
                'max_score' => (float) $submission->grade->max_score,
                'seconds' => $this->secondsTaken($submission, $lobbies[$submission->assessment_session_id]->started_at),
                'lobby' => $lobbies[$submission->assessment_session_id]->number,
                'released' => (bool) $submission->grade->is_released,
                'clean' => $assignment->proctoring_enabled && $this->violations($submission) === 0,
            ])
            ->sort(fn ($a, $b) => [$b['score'], $a['seconds']] <=> [$a['score'], $b['seconds']])
            ->values();

        // Speed only earns a badge together with a passing score.
        $passing = fn (array $row) => $row['score'] > 0
            && $row['score'] >= ($assignment->passing_score ?? $row['max_score'] * self::DEFAULT_PASSING);
        $fastest = $rows->filter($passing)->min('seconds');

        return $this->ranked($rows->map(function (array $row) use ($passing, $fastest) {
            $row['badges'] = array_values(array_filter([
                $row['max_score'] > 0 && $row['score'] >= $row['max_score'] ? 'perfect' : null,
                $passing($row) && $row['seconds'] === $fastest ? 'fastest' : null,
                $row['clean'] ? 'clean' : null,
            ]));
            unset($row['clean']);

            return $row;
        }), fn (array $row) => [$row['score'], $row['seconds']]);
    }

    /**
     * Term ranking for a section: each released lobby assessment adds its
     * percentage.
     *
     * @return list<array{student_id: int, name: string, rank: int, nickname: string, avatar: string, points: float, played: int, badges: array<string, int>}>
     */
    public function standings(Section $section): array
    {
        $students = [];
        $enrolled = $section->enrollments()->where('status', 'active')->pluck('student_id')->flip();

        // Oldest first, so the newest nickname and character win.
        // Each assessment counts once, however many lobbies it had.
        $assignments = Assignment::query()
            ->where('section_id', $section->id)
            ->whereHas('lobbies', fn ($query) => $query->whereNotNull('started_at'))
            ->with('lobbies.participants')
            ->get()
            ->sortBy(fn (Assignment $assignment) => $assignment->lobbies->max('started_at'));

        foreach ($assignments as $assignment) {
            foreach ($this->leaderboard($assignment, releasedOnly: true) as $row) {
                if (! $enrolled->has($row['student_id'])) {
                    continue;
                }

                $total = $students[$row['student_id']] ?? ['points' => 0.0, 'played' => 0, 'badges' => []];

                foreach ($row['badges'] as $badge) {
                    $total['badges'][$badge] = ($total['badges'][$badge] ?? 0) + 1;
                }

                $students[$row['student_id']] = [
                    'student_id' => $row['student_id'],
                    'name' => $row['name'],
                    'nickname' => $row['nickname'],
                    'avatar' => $row['avatar'],
                    'points' => round($total['points'] + ($row['max_score'] > 0 ? $row['score'] / $row['max_score'] * 100 : 0), 1),
                    'played' => $total['played'] + 1,
                    'badges' => $total['badges'],
                ];
            }
        }

        return $this->ranked(
            collect($students)->sortByDesc('points')->values(),
            fn (array $row) => [$row['points']]
        );
    }

    /** By nickname only: the top ten and the student's own place. */
    public function standingsFor(Section $section, int $studentId): array
    {
        $rows = $this->standings($section);

        // Nothing to show a student who has no released score yet.
        if (! collect($rows)->contains('student_id', $studentId)) {
            return [];
        }

        return $this->publicRows($rows, $studentId);
    }

    private function publicRows(array $rows, int $studentId): array
    {
        return collect($rows)
            ->map(fn (array $row) => [
                ...array_diff_key($row, array_flip(['student_id', 'name', 'released'])),
                'you' => $row['student_id'] === $studentId,
            ])
            ->filter(fn (array $row, int $index) => $index < 10 || $row['you'])
            ->values()
            ->all();
    }

    /** Numbers sorted rows; equal keys share a rank. */
    private function ranked(Collection $rows, callable $key): array
    {
        $rank = 0;
        $previous = null;

        return $rows->values()->map(function (array $row, int $index) use (&$rank, &$previous, $key) {
            if ($key($row) !== $previous) {
                $rank = $index + 1;
                $previous = $key($row);
            }

            return ['rank' => $rank, ...$row];
        })->all();
    }

    /**
     * What a student may see: nothing until their own score is released,
     * then the top ten and their own place, by nickname only.
     */
    public function leaderboardFor(Submission $submission): array
    {
        if (! ($submission->grade?->is_released ?? false)) {
            return [];
        }

        return $this->publicRows(
            $this->leaderboard($submission->assignment, releasedOnly: true),
            $submission->student_id
        );
    }

    /** Questions answered so far, from the saved draft or the submission. */
    public function answered(?Submission $submission): int
    {
        $answers = $submission?->finalized_at ? $submission->answers : ($submission?->draft['answers'] ?? null);

        return is_array($answers) ? count($answers['answers'] ?? $answers) : 0;
    }
}
