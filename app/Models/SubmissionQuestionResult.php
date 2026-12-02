<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SubmissionQuestionResult extends Model
{
    protected $fillable = [
        'submission_id',
        'question_id',
        'question_type',
        'answer',
        'max_points',
        'auto_score',
        'manual_score',
        'requires_manual_grading',
        'details',
        'feedback',
        'graded_at',
    ];

    protected $casts = [
        'answer' => 'array',
        'details' => 'array',
        'max_points' => 'float',
        'auto_score' => 'float',
        'manual_score' => 'float',
        'requires_manual_grading' => 'boolean',
        'graded_at' => 'datetime',
    ];

    public function submission()
    {
        return $this->belongsTo(Submission::class);
    }

    public function question()
    {
        return $this->belongsTo(AssignmentQuestion::class, 'question_id');
    }

    /** Score that counts toward the total: manual score wins when set. */
    public function effectiveScore(): ?float
    {
        if ($this->manual_score !== null) {
            return (float) $this->manual_score;
        }

        return $this->requires_manual_grading ? null : (float) ($this->auto_score ?? 0);
    }
}
