<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Submission extends Model
{
    /** Version marker of the answer format used by mixed assessments. */
    public const ANSWER_FORMAT_VERSION = 2;

    protected $fillable = ['assignment_id', 'student_id', 'assessment_session_id', 'content', 'answers', 'draft', 'submitted_at', 'started_at', 'expires_at', 'terms_accepted_at', 'draft_saved_at', 'finalized_at', 'status'];

    protected $casts = [
        'answers' => 'array',
        'draft' => 'array',
        'submitted_at' => 'datetime',
        'started_at' => 'datetime',
        'expires_at' => 'datetime',
        'terms_accepted_at' => 'datetime',
        'draft_saved_at' => 'datetime',
        'finalized_at' => 'datetime',
    ];

    public function assignment()
    {
        return $this->belongsTo(Assignment::class);
    }

    public function student()
    {
        return $this->belongsTo(Student::class);
    }

    /** The lobby this attempt was started in, if any. */
    public function lobby()
    {
        return $this->belongsTo(AssessmentSession::class, 'assessment_session_id');
    }

    public function grade()
    {
        return $this->hasOne(Grade::class);
    }

    public function aiFeedback()
    {
        return $this->hasOne(AiFeedback::class);
    }

    public function proctoringEvents()
    {
        return $this->hasMany(ProctoringEvent::class);
    }

    /** Activity log entries behind retake requests and "why was this submitted". */
    public const LOG_EVENTS = ['auto_submitted', 'retake_requested', 'retake_declined', 'attempt_reopened'];

    /** 'pending', 'declined', 'reopened', or null when nothing was asked. */
    public function retakeStatus(): ?string
    {
        return match ($this->latestEvent(['retake_requested', 'retake_declined', 'attempt_reopened'])?->event_type) {
            'retake_requested' => 'pending',
            'retake_declined' => 'declined',
            'attempt_reopened' => 'reopened',
            default => null,
        };
    }

    /** The student's reason, while the request waits for the teacher. */
    public function retakeRequest(): ?string
    {
        return $this->retakeStatus() === 'pending'
            ? (string) ($this->latestEvent(['retake_requested'])?->metadata['reason'] ?? '')
            : null;
    }

    /** Why the system or teacher submitted this attempt; null when the student did. */
    public function closedReason(): ?string
    {
        if ($this->finalized_at === null) {
            return null;
        }

        $event = $this->latestEvent(['auto_submitted', 'attempt_reopened']);

        return $event?->event_type === 'auto_submitted' ? ($event->metadata['reason'] ?? null) : null;
    }

    /** Seconds a reopened attempt gets once the student returns; null after that. */
    public function reopenedSeconds(): ?int
    {
        $event = $this->latestEvent(['attempt_reopened', 'attempt_resumed']);

        return $event?->event_type === 'attempt_reopened' ? ($event->metadata['seconds_left'] ?? null) : null;
    }

    private function latestEvent(array $types): ?ProctoringEvent
    {
        return $this->relationLoaded('proctoringEvents')
            ? $this->proctoringEvents->whereIn('event_type', $types)->sortByDesc('id')->first()
            : $this->proctoringEvents()->whereIn('event_type', $types)->latest('id')->first();
    }

    public function questionResults()
    {
        return $this->hasMany(SubmissionQuestionResult::class);
    }

    public function isGraded(): bool
    {
        return in_array($this->status, ['graded', 'approved']);
    }

    public function isApproved(): bool
    {
        return $this->status === 'approved';
    }

    /**
     * Started but not submitted. submitted_at cannot tell: the database fills
     * it in when the attempt starts.
     */
    public function isInProgress(): bool
    {
        return $this->started_at !== null && $this->finalized_at === null && ! $this->isGraded();
    }

    public function isFinalized(): bool
    {
        return $this->finalized_at !== null;
    }

    public function isActiveExamAttempt(): bool
    {
        return $this->started_at !== null
            && ! $this->isApproved()
            && ($this->expires_at === null || now()->lessThanOrEqualTo($this->expires_at));
    }

    /**
     * Mixed-assessment answers keyed by question id, from the versioned format
     * {"version": 2, "answers": {...}}. Legacy formats return an empty array.
     *
     * @return array<int|string, mixed>
     */
    public static function versionedAnswers(?array $payload): array
    {
        if (! is_array($payload) || (int) ($payload['version'] ?? 0) !== self::ANSWER_FORMAT_VERSION) {
            return [];
        }

        return is_array($payload['answers'] ?? null) ? $payload['answers'] : [];
    }
}
