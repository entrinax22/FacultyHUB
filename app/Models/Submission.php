<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Submission extends Model
{
    /** Version marker of the answer format used by mixed assessments. */
    public const ANSWER_FORMAT_VERSION = 2;

    protected $fillable = ['assignment_id', 'student_id', 'content', 'answers', 'draft', 'submitted_at', 'started_at', 'expires_at', 'terms_accepted_at', 'draft_saved_at', 'finalized_at', 'status'];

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
