<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/** A teacher-started lobby: everyone shares one end time. */
class AssessmentSession extends Model
{
    public const WAITING = 'waiting';

    public const RUNNING = 'running';

    public const ENDED = 'ended';

    public const ACTIONS = ['warn', 'lock', 'submit'];

    protected $fillable = ['assignment_id', 'created_by', 'duration_minutes', 'started_at', 'ends_at', 'violation_limit', 'violation_action', 'makeup_started_at'];

    protected $casts = [
        'duration_minutes' => 'integer',
        'violation_limit' => 'integer',
        'started_at' => 'datetime',
        'ends_at' => 'datetime',
        'makeup_started_at' => 'datetime',
    ];

    public function assignment()
    {
        return $this->belongsTo(Assignment::class);
    }

    public function participants()
    {
        return $this->hasMany(SessionParticipant::class);
    }

    public function isLocked(int $studentId): bool
    {
        return $this->participants()->where('student_id', $studentId)->whereNotNull('locked_at')->exists();
    }

    /** A make-up round admits only the students the teacher picked for it. */
    public function admits(int $studentId): bool
    {
        return $this->makeup_started_at === null || $this->participants()
            ->where('student_id', $studentId)
            ->where('makeup_started_at', $this->makeup_started_at)
            ->exists();
    }

    public function state(): string
    {
        if ($this->started_at === null) {
            return self::WAITING;
        }

        return $this->ends_at->isFuture() ? self::RUNNING : self::ENDED;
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
            'state' => $this->state(),
            'duration_minutes' => $this->duration_minutes,
            'started_at' => $this->started_at?->toIso8601String(),
            'ends_at' => $this->ends_at?->toIso8601String(),
            'makeup' => $this->makeup_started_at !== null,
            'server_now' => now()->toIso8601String(),
        ];
    }
}
