<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A teacher-started lobby: everyone in it shares one end time. An assessment
 * may have several, each joined with its own code.
 */
class AssessmentSession extends Model
{
    public const WAITING = 'waiting';

    public const RUNNING = 'running';

    public const ENDED = 'ended';

    public const STATES = [self::WAITING, self::RUNNING, self::ENDED];

    public const ACTIONS = ['warn', 'lock', 'submit'];

    /** Most students who can join one lobby. */
    public const CAPACITY = 30;

    /** No 0/O or 1/I/L: codes are read off a screen or said aloud. */
    private const CODE_LETTERS = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    protected $fillable = ['assignment_id', 'created_by', 'number', 'code', 'duration_minutes', 'started_at', 'ends_at', 'violation_limit', 'violation_action'];

    protected $casts = [
        'number' => 'integer',
        'duration_minutes' => 'integer',
        'violation_limit' => 'integer',
        'started_at' => 'datetime',
        'ends_at' => 'datetime',
    ];

    public function assignment()
    {
        return $this->belongsTo(Assignment::class);
    }

    public function participants()
    {
        return $this->hasMany(SessionParticipant::class);
    }

    public function submissions()
    {
        return $this->hasMany(Submission::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public static function newCode(): string
    {
        do {
            $code = '';

            while (strlen($code) < 6) {
                $code .= self::CODE_LETTERS[random_int(0, strlen(self::CODE_LETTERS) - 1)];
            }
        } while (self::query()->where('code', $code)->exists());

        return $code;
    }

    public function isLocked(int $studentId): bool
    {
        return $this->participants()->where('student_id', $studentId)->whereNotNull('locked_at')->exists();
    }

    /** A started lobby without an end time is an old one whose end was not recorded. */
    public function state(): string
    {
        if ($this->started_at === null) {
            return self::WAITING;
        }

        return $this->ends_at?->isFuture() ? self::RUNNING : self::ENDED;
    }

    /** The same rule as state(), for queries. */
    public function scopeInState(Builder $query, string $state): void
    {
        match ($state) {
            self::WAITING => $query->whereNull('started_at'),
            self::RUNNING => $query->whereNotNull('started_at')->where('ends_at', '>', now()),
            default => $query->whereNotNull('started_at')
                ->where(fn ($ended) => $ended->whereNull('ends_at')->orWhere('ends_at', '<=', now())),
        };
    }

    /** When a session starting now would end: never after the due date. */
    public function endTime(Assignment $assignment): CarbonInterface
    {
        $endsAt = now()->addMinutes($this->duration_minutes);

        return $assignment->due_date?->lessThan($endsAt) ? $assignment->due_date : $endsAt;
    }

    /** What both the teacher and student pages poll for. */
    public function snapshot(): array
    {
        return [
            'number' => $this->number,
            'state' => $this->state(),
            'duration_minutes' => $this->duration_minutes,
            'started_at' => $this->started_at?->toIso8601String(),
            'ends_at' => $this->ends_at?->toIso8601String(),
            'server_now' => now()->toIso8601String(),
        ];
    }
}
