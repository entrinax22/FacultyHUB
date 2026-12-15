<?php

namespace App\Services;

use App\Models\Assignment;
use App\Models\AssignmentQuestion;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;

/**
 * Question payload normalization, persistence, and historical-data
 * protection for question-based assignments (legacy mcq and mixed).
 *
 * Canonical question shape used throughout:
 *   [
 *     'id' => ?int,              // decrypted existing id, null for new
 *     'type' => string,          // AssignmentQuestion::TYPES
 *     'question' => string,
 *     'points' => float,
 *     'answer_config' => ?array,
 *     'choices' => [['id' => ?int, 'choice_text' => string, 'is_correct' => bool], ...],
 *   ]
 */
class AssessmentQuestionService
{
    public const MAX_QUESTIONS = 200;

    public const MAX_CHOICES = 10;

    public const MAX_ACCEPTED_ANSWERS = 20;

    public const MAX_ENUMERATION_ITEMS = 50;

    public const MAX_POINTS = 1000;

    /*
    |--------------------------------------------------------------------------
    | Normalization
    |--------------------------------------------------------------------------
    */

    /**
     * Legacy mcq payloads are already validated by the controller; this only
     * converts them to the canonical shape.
     *
     * @param  array<int, array<string, mixed>>  $questions
     * @return array<int, array<string, mixed>>
     */
    public function normalizeLegacyMcq(array $questions): array
    {
        return collect(array_values($questions))->map(fn (array $question) => [
            'id' => $this->decryptId($question['id'] ?? null),
            'type' => AssignmentQuestion::TYPE_MULTIPLE_CHOICE,
            'question' => (string) ($question['question'] ?? ''),
            'points' => round((float) ($question['points'] ?? 1), 2),
            'answer_config' => null,
            'choices' => collect(array_values($question['choices'] ?? []))->map(fn (array $choice) => [
                'id' => $this->decryptId($choice['id'] ?? null),
                'choice_text' => (string) ($choice['choice_text'] ?? ''),
                'is_correct' => (bool) ($choice['is_correct'] ?? false),
            ])->all(),
        ])->all();
    }

    /**
     * Validate and normalize a mixed-assessment question list. Errors are
     * keyed per question (questions.N.field) with readable messages.
     *
     * @return array<int, array<string, mixed>>
     */
    public function normalizeMixed(mixed $questions): array
    {
        if (! is_array($questions) || $questions === []) {
            throw ValidationException::withMessages([
                'questions' => 'Add at least one question.',
            ]);
        }

        if (count($questions) > self::MAX_QUESTIONS) {
            throw ValidationException::withMessages([
                'questions' => 'An assessment can have at most '.self::MAX_QUESTIONS.' questions.',
            ]);
        }

        $errors = [];
        $normalized = [];

        foreach (array_values($questions) as $index => $raw) {
            $label = 'Question '.($index + 1);
            $key = "questions.{$index}";

            if (! is_array($raw)) {
                $errors[$key] = "{$label} is not valid.";

                continue;
            }

            $type = $raw['type'] ?? null;

            if (! in_array($type, AssignmentQuestion::TYPES, true)) {
                $errors["{$key}.type"] = "{$label}: choose a question type.";

                continue;
            }

            $text = is_string($raw['question'] ?? null) ? trim($raw['question']) : '';

            if ($text === '') {
                $errors["{$key}.question"] = "{$label}: enter the question.";
            } elseif (mb_strlen($text) > 5000) {
                $errors["{$key}.question"] = "{$label}: the question must not exceed 5,000 characters.";
            }

            $points = $raw['points'] ?? null;

            if (! is_numeric($points) || (float) $points < 0.5 || (float) $points > self::MAX_POINTS) {
                $errors["{$key}.points"] = "{$label}: points must be between 0.5 and ".self::MAX_POINTS.'.';
            }

            $config = is_array($raw['answer_config'] ?? null) ? $raw['answer_config'] : [];
            $question = [
                'id' => $this->decryptId($raw['id'] ?? null),
                'type' => $type,
                'question' => $text,
                'points' => is_numeric($points) ? round((float) $points, 2) : 0.0,
                'answer_config' => null,
                'choices' => [],
            ];

            match ($type) {
                AssignmentQuestion::TYPE_MULTIPLE_CHOICE => $this->normalizeChoiceQuestion($raw, $config, $question, $errors, $key, $label),
                AssignmentQuestion::TYPE_IDENTIFICATION => $this->normalizeIdentification($config, $question, $errors, $key, $label),
                AssignmentQuestion::TYPE_ENUMERATION => $this->normalizeEnumeration($config, $question, $errors, $key, $label),
                AssignmentQuestion::TYPE_ESSAY => $this->normalizeEssay($config, $question, $errors, $key, $label),
            };

            $normalized[] = $question;
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        if (array_sum(array_column($normalized, 'points')) > 9999) {
            throw ValidationException::withMessages([
                'questions' => 'The total of all question points must not exceed 9,999.',
            ]);
        }

        return $normalized;
    }

    private function normalizeChoiceQuestion(array $raw, array $config, array &$question, array &$errors, string $key, string $label): void
    {
        $multiple = filter_var($config['multiple_answers'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $choices = is_array($raw['choices'] ?? null) ? array_values($raw['choices']) : [];

        if (count($choices) < 2 || count($choices) > self::MAX_CHOICES) {
            $errors["{$key}.choices"] = "{$label}: add between 2 and ".self::MAX_CHOICES.' choices.';

            return;
        }

        $seen = [];

        foreach ($choices as $choiceIndex => $choice) {
            $text = is_array($choice) && is_string($choice['choice_text'] ?? null) ? trim($choice['choice_text']) : '';

            if ($text === '' || mb_strlen($text) > 1000) {
                $errors["{$key}.choices.{$choiceIndex}.choice_text"] = "{$label}: every choice needs text (up to 1,000 characters).";

                continue;
            }

            // Code choices may differ only in case or indentation.
            $normalizedText = str_contains($text, "\n") || str_contains($text, '```')
                ? $text
                : MixedAssessmentGrader::normalizeText($text);

            if (isset($seen[$normalizedText])) {
                $errors["{$key}.choices.{$choiceIndex}.choice_text"] = "{$label}: choices must be different from each other.";
            }

            $seen[$normalizedText] = true;
            $question['choices'][] = [
                'id' => $this->decryptId($choice['id'] ?? null),
                'choice_text' => $text,
                'is_correct' => filter_var($choice['is_correct'] ?? false, FILTER_VALIDATE_BOOLEAN),
            ];
        }

        $correct = count(array_filter(array_column($question['choices'], 'is_correct')));

        if ($correct === 0) {
            $errors["{$key}.choices"] = "{$label}: mark at least one correct choice.";
        } elseif (! $multiple && $correct > 1) {
            $errors["{$key}.choices"] = "{$label}: mark exactly one correct choice, or allow multiple answers.";
        }

        $question['answer_config'] = ['multiple_answers' => $multiple];
    }

    private function normalizeIdentification(array $config, array &$question, array &$errors, string $key, string $label): void
    {
        $accepted = $this->normalizeAcceptedAnswers($config['accepted_answers'] ?? null);

        if ($accepted === null) {
            $errors["{$key}.answer_config.accepted_answers"] = "{$label}: add at least one accepted answer (up to ".self::MAX_ACCEPTED_ANSWERS.', each up to 255 characters).';

            return;
        }

        $question['answer_config'] = ['accepted_answers' => $accepted];
    }

    private function normalizeEnumeration(array $config, array &$question, array &$errors, string $key, string $label): void
    {
        $items = is_array($config['items'] ?? null) ? array_values($config['items']) : [];

        if ($items === [] || count($items) > self::MAX_ENUMERATION_ITEMS) {
            $errors["{$key}.answer_config.items"] = "{$label}: add between 1 and ".self::MAX_ENUMERATION_ITEMS.' expected items.';

            return;
        }

        $normalizedItems = [];

        foreach ($items as $itemIndex => $item) {
            $accepted = $this->normalizeAcceptedAnswers(is_array($item) ? ($item['accepted_answers'] ?? null) : null);

            if ($accepted === null) {
                $errors["{$key}.answer_config.items.{$itemIndex}"] = "{$label}: item ".($itemIndex + 1).' needs at least one accepted answer.';

                continue;
            }

            $normalizedItems[] = ['accepted_answers' => $accepted];
        }

        $question['answer_config'] = [
            'items' => $normalizedItems,
            'ordered' => filter_var($config['ordered'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
    }

    private function normalizeEssay(array $config, array &$question, array &$errors, string $key, string $label): void
    {
        $guidelines = is_string($config['guidelines'] ?? null) ? trim($config['guidelines']) : '';

        if (mb_strlen($guidelines) > 5000) {
            $errors["{$key}.answer_config.guidelines"] = "{$label}: grading criteria must not exceed 5,000 characters.";

            return;
        }

        $question['answer_config'] = ['guidelines' => $guidelines === '' ? null : $guidelines];
    }

    /** @return array<int, string>|null */
    private function normalizeAcceptedAnswers(mixed $answers): ?array
    {
        if (! is_array($answers)) {
            return null;
        }

        $unique = [];

        foreach ($answers as $answer) {
            if (! is_string($answer)) {
                return null;
            }

            $text = trim($answer);

            if ($text === '') {
                continue;
            }

            if (mb_strlen($text) > 255) {
                return null;
            }

            $unique[MixedAssessmentGrader::normalizeText($text)] ??= $text;
        }

        if ($unique === [] || count($unique) > self::MAX_ACCEPTED_ANSWERS) {
            return null;
        }

        return array_values($unique);
    }

    /*
    |--------------------------------------------------------------------------
    | Persistence
    |--------------------------------------------------------------------------
    */

    /**
     * Create/update questions and choices in the given order and delete the
     * ones that are no longer present. Ids that do not belong to this
     * assignment are treated as new rows. Call inside a transaction.
     *
     * @param  array<int, array<string, mixed>>  $questions  canonical shape
     */
    public function sync(Assignment $assignment, array $questions): void
    {
        $keptIds = [];

        foreach (array_values($questions) as $order => $data) {
            $question = $data['id'] ? $assignment->questions()->find($data['id']) : null;
            $attributes = [
                'question' => $data['question'],
                'type' => $data['type'],
                'order' => $order,
                'points' => $data['points'],
                'answer_config' => $data['answer_config'],
            ];

            if ($question) {
                $question->update($attributes);
            } else {
                $question = $assignment->questions()->create($attributes);
            }

            $keptIds[] = $question->id;
            $this->syncChoices($question, $data['type'] === AssignmentQuestion::TYPE_MULTIPLE_CHOICE ? $data['choices'] : []);
        }

        $assignment->questions()->whereNotIn('id', $keptIds === [] ? [0] : $keptIds)->delete();
    }

    private function syncChoices(AssignmentQuestion $question, array $choices): void
    {
        $keptIds = [];

        foreach (array_values($choices) as $order => $data) {
            $choice = $data['id'] ? $question->choices()->find($data['id']) : null;
            $attributes = [
                'choice_text' => $data['choice_text'],
                'is_correct' => (bool) $data['is_correct'],
                'order' => $order,
            ];

            if ($choice) {
                $choice->update($attributes);
            } else {
                $choice = $question->choices()->create($attributes);
            }

            $keptIds[] = $choice->id;
        }

        $question->choices()->whereNotIn('id', $keptIds === [] ? [0] : $keptIds)->delete();
    }

    /*
    |--------------------------------------------------------------------------
    | Historical-data protection
    |--------------------------------------------------------------------------
    */

    /**
     * Once an assignment has submissions, its scoring structure is frozen:
     * type, maximum score, and every question (order, text, type, points,
     * answer configuration, choices and their correctness) must stay
     * exactly as stored. Metadata such as title, instructions, dates,
     * category, module, and grading component remain editable.
     *
     * @param  array<int, array<string, mixed>>|null  $incomingQuestions  canonical shape, null when the type has no questions
     */
    public function assertStructureUnchanged(Assignment $assignment, string $incomingType, ?float $incomingMaxScore, ?array $incomingQuestions): void
    {
        $messages = [];

        if ($incomingType !== $assignment->type) {
            $messages['type'] = 'The assignment type cannot change after students have submitted.';
        }

        if ($incomingMaxScore !== null && round($incomingMaxScore, 2) !== round((float) $assignment->max_score, 2)) {
            $messages['max_score'] = 'The maximum score cannot change after students have submitted.';
        }

        if ($messages === [] && $assignment->isQuestionBased()) {
            $assignment->loadMissing('questions.choices');

            if ($this->signature($this->storedQuestions($assignment)) !== $this->signature($incomingQuestions ?? [])) {
                $messages['questions'] = 'Questions, choices, answer keys, and points cannot change after students have submitted. '
                    .'This keeps existing answers and grades accurate.';
            }
        }

        if ($messages !== []) {
            throw ValidationException::withMessages($messages);
        }
    }

    /**
     * Once students have started or submitted, the rules their attempts run
     * under are fixed: whether the assignment is timed, its time limit,
     * monitoring, and question skipping. Settings are compared as the server
     * enforces them, so an edit that keeps the effective rules (for example a
     * category change that does not affect timing, or a stored time limit
     * that was never enforced) is allowed. Due dates stay editable.
     *
     * @param  array<string, mixed>  $incoming  validated attributes about to be saved
     */
    public function assertExamSettingsUnchanged(Assignment $assignment, array $incoming): void
    {
        $candidate = (clone $assignment)->fill(array_intersect_key($incoming, array_flip([
            'type', 'category', 'proctoring_enabled', 'duration_minutes', 'allow_question_skipping',
            'shuffle_questions', 'shuffle_choices', 'requires_lobby',
        ])));

        $before = $this->examSettings($assignment);
        $after = $this->examSettings($candidate);
        $why = ' after students have started or submitted, so every attempt follows the same rules.';
        $messages = [];

        if ($before['timed'] !== $after['timed']) {
            $messages['category'] = 'Timing cannot be turned on or off'.$why;
        }

        if ($before['monitoring'] !== $after['monitoring']) {
            $messages['proctoring_enabled'] = 'Exam monitoring cannot be turned on or off'.$why;
        }

        if ($before['duration'] !== $after['duration']) {
            $messages['duration_minutes'] = 'The time limit cannot change'.$why;
        }

        if ($before['skipping'] !== $after['skipping']) {
            $messages['allow_question_skipping'] = 'Question skipping cannot change'.$why;
        }

        foreach (['shuffle_questions' => 'Question', 'shuffle_choices' => 'Answer choice'] as $setting => $label) {
            if ($assignment->isQuestionBased() && (bool) $assignment->{$setting} !== (bool) $candidate->{$setting}) {
                $messages[$setting] = $label.' shuffling cannot change'.$why;
            }
        }

        if ($assignment->isQuestionBased() && (bool) $assignment->requires_lobby !== (bool) $candidate->requires_lobby) {
            $messages['requires_lobby'] = 'The lobby requirement cannot change'.$why;
        }

        if ($messages !== []) {
            throw ValidationException::withMessages($messages);
        }
    }

    /** @return array{timed: bool, monitoring: bool, duration: ?int, skipping: ?bool} */
    private function examSettings(Assignment $assignment): array
    {
        $timed = $assignment->isTimedExam();
        $monitoring = $timed && (bool) $assignment->proctoring_enabled;
        $duration = $assignment->enforcedDurationMinutes();

        return [
            'timed' => $timed,
            'monitoring' => $monitoring,
            'duration' => $duration === null ? null : (int) $duration,
            // Skipping only applies to monitored question-based attempts.
            'skipping' => $monitoring && $assignment->isQuestionBased()
                ? (bool) $assignment->allow_question_skipping
                : null,
        ];
    }

    /** @return array<int, array<string, mixed>> canonical shape of the stored questions */
    public function storedQuestions(Assignment $assignment): array
    {
        return $assignment->questions->map(fn (AssignmentQuestion $question) => [
            'id' => (int) $question->id,
            'type' => $question->questionType(),
            'question' => (string) $question->question,
            'points' => round((float) $question->points, 2),
            'answer_config' => $question->answer_config,
            'choices' => $question->choices->map(fn ($choice) => [
                'id' => (int) $choice->id,
                'choice_text' => (string) $choice->choice_text,
                'is_correct' => (bool) $choice->is_correct,
            ])->all(),
        ])->values()->all();
    }

    private function signature(array $questions): string
    {
        $canonical = array_map(fn (array $question) => [
            $question['id'] === null ? null : (int) $question['id'],
            $question['type'],
            $question['question'],
            number_format((float) $question['points'], 2, '.', ''),
            $this->sortKeys($question['answer_config']),
            array_map(fn (array $choice) => [
                $choice['id'] === null ? null : (int) $choice['id'],
                $choice['choice_text'],
                (bool) $choice['is_correct'],
            ], $question['type'] === AssignmentQuestion::TYPE_MULTIPLE_CHOICE ? $question['choices'] : []),
        ], array_values($questions));

        return json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private function sortKeys(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(fn ($item) => $this->sortKeys($item), $value);
    }

    private function decryptId(mixed $value): ?int
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            $id = Crypt::decryptString($value);
        } catch (\Throwable) {
            return null;
        }

        return ctype_digit($id) ? (int) $id : null;
    }
}
