<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AssignmentQuestion extends Model
{
    public const TYPE_MULTIPLE_CHOICE = 'multiple_choice';

    public const TYPE_IDENTIFICATION = 'identification';

    public const TYPE_ENUMERATION = 'enumeration';

    public const TYPE_ESSAY = 'essay';

    public const TYPES = [
        self::TYPE_MULTIPLE_CHOICE,
        self::TYPE_IDENTIFICATION,
        self::TYPE_ENUMERATION,
        self::TYPE_ESSAY,
    ];

    protected $fillable = ['assignment_id', 'question', 'type', 'order', 'points', 'answer_config'];

    protected $casts = [
        'answer_config' => 'array',
    ];

    public function assignment()
    {
        return $this->belongsTo(Assignment::class);
    }

    public function choices()
    {
        return $this->hasMany(AssignmentChoice::class, 'question_id')->orderBy('order');
    }

    public function correctChoice()
    {
        return $this->hasOne(AssignmentChoice::class, 'question_id')->where('is_correct', true);
    }

    public function questionType(): string
    {
        return $this->type ?: self::TYPE_MULTIPLE_CHOICE;
    }

    public function allowsMultipleAnswers(): bool
    {
        return $this->questionType() === self::TYPE_MULTIPLE_CHOICE
            && (bool) ($this->answer_config['multiple_answers'] ?? false);
    }
}
