<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Assignment extends Model
{
    protected $fillable = [
        'section_id', 'module_id', 'component_id', 'period', 'category', 'title', 'instructions', 'type',
        'due_date', 'max_score', 'passing_score', 'is_published',
        'rubric', 'language', 'answer_release_at',
        'duration_minutes',
        'proctoring_enabled',
        'allow_question_skipping',
        'shuffle_questions',
        'shuffle_choices',
        'requires_lobby',
        'plagiarism_published_run_id',
    ];

    protected $casts = [
        'due_date' => 'datetime',
        'answer_release_at' => 'datetime',
        'is_published' => 'boolean',
        'max_score' => 'float',
        'passing_score' => 'float',
        'duration_minutes' => 'integer',
        'proctoring_enabled' => 'boolean',
        'allow_question_skipping' => 'boolean',
        'shuffle_questions' => 'boolean',
        'shuffle_choices' => 'boolean',
        'requires_lobby' => 'boolean',
    ];

    public function section()
    {
        return $this->belongsTo(Section::class);
    }

    public function module()
    {
        return $this->belongsTo(Module::class);
    }

    public function gradingComponent()
    {
        return $this->belongsTo(GradingComponent::class, 'component_id');
    }

    public function gradingItem()
    {
        return $this->hasOne(GradingItem::class);
    }

    public function questions()
    {
        return $this->hasMany(AssignmentQuestion::class)->orderBy('order');
    }

    public function submissions()
    {
        return $this->hasMany(Submission::class);
    }

    public function grades()
    {
        return $this->hasMany(Grade::class);
    }

    public function plagiarismReports()
    {
        return $this->hasMany(PlagiarismReport::class);
    }

    public function publishedPlagiarismRun()
    {
        return $this->belongsTo(AiProcessingRun::class, 'plagiarism_published_run_id');
    }

    /** Keep the class record column in step with the assignment's component. */
    public function syncGradingItem(): void
    {
        $item = GradingItem::where('assignment_id', $this->id);

        if (! $this->component_id) {
            $item->delete();

            return;
        }

        $attributes = [
            'component_id' => $this->component_id,
            'name' => $this->title,
            'max_score' => $this->max_score,
        ];

        if ($existing = $item->first()) {
            $existing->update($attributes);

            return;
        }

        $order = GradingItem::where('section_id', $this->section_id)
            ->where('component_id', $this->component_id)
            ->max('order');

        GradingItem::create([
            ...$attributes,
            'section_id' => $this->section_id,
            'assignment_id' => $this->id,
            'order' => ($order ?? 0) + 1,
            'is_enabled' => true,
        ]);
    }

    public function isPastDue(): bool
    {
        return $this->due_date && now()->isAfter($this->due_date);
    }

    public function answersReleased(): bool
    {
        return $this->answer_release_at && now()->isAfter($this->answer_release_at);
    }

    public function lobbies()
    {
        return $this->hasMany(AssessmentSession::class);
    }

    /**
     * Runs as a timed exam attempt (start, server timer, autosave, one
     * attempt). Exams are always timed; question-based quizzes are timed when
     * monitoring is on. Same rule as validation and the wizard (isTimed).
     * Monitoring itself (event recording) follows proctoring_enabled.
     */
    public function isTimedExam(): bool
    {
        return $this->category === 'exam'
            || ($this->isQuestionBased() && ((bool) $this->proctoring_enabled || (bool) $this->requires_lobby || $this->lobbies->isNotEmpty()));
    }

    /** The time limit the server enforces; null when the assignment is not timed. */
    public function enforcedDurationMinutes(): ?int
    {
        return $this->isTimedExam() ? $this->duration_minutes : null;
    }

    /** Assignments whose content is a list of questions (legacy MCQ or mixed). */
    public function isQuestionBased(): bool
    {
        return in_array($this->type, ['mcq', 'mixed'], true);
    }

    public function isMixed(): bool
    {
        return $this->type === 'mixed';
    }
}
