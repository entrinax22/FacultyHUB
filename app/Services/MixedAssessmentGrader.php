<?php

namespace App\Services;

use App\Models\Assignment;
use App\Models\AssignmentQuestion;
use App\Models\Grade;
use App\Models\Submission;
use App\Models\SubmissionQuestionResult;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Normalizer;

/**
 * Scoring for mixed assessments (multiple choice, identification,
 * enumeration, essay). Scores are always based on question points.
 *
 * Rules:
 *  - Multiple choice: full points only when the selected set equals the set
 *    of correct choices (all-or-nothing; single-answer questions use the
 *    same rule with one correct choice).
 *  - Identification: full points when the normalized answer equals any
 *    normalized accepted answer (case-insensitive, trimmed, repeated
 *    whitespace collapsed, Unicode NFC; accents are preserved).
 *  - Enumeration: points x (matched items / expected items), rounded to 2
 *    decimals. Ordered matching compares position by position; unordered
 *    matching uses a maximum matching between answers and items. A repeated
 *    (normalized) answer can match at most one item.
 *  - Essay: requires manual grading; no automatic score.
 *
 * This service never touches legacy (essay/mcq/code) grading.
 */
class MixedAssessmentGrader
{
    public const MAX_TEXT_ANSWER = 1000;

    public const MAX_ESSAY_ANSWER = 20000;

    /*
    |--------------------------------------------------------------------------
    | Text normalization
    |--------------------------------------------------------------------------
    */

    public static function normalizeText(string $value): string
    {
        if (class_exists(Normalizer::class)) {
            $value = Normalizer::normalize($value, Normalizer::FORM_C) ?: $value;
        }

        $value = preg_replace('/[\s\p{Z}]+/u', ' ', $value) ?? $value;

        return mb_strtolower(trim($value), 'UTF-8');
    }

    /*
    |--------------------------------------------------------------------------
    | Student answer parsing
    |--------------------------------------------------------------------------
    */

    /**
     * Validate raw student answers (keyed by encrypted question id) against
     * the assignment and return canonical answers keyed by question id.
     * Unanswered questions are omitted. Throws 422 on malformed input.
     *
     * @param  array<string, mixed>  $raw
     * @param  callable(string): ?int  $decrypt  returns null when undecryptable
     * @return array<int, mixed>
     */
    public function parseAnswers(Assignment $assignment, array $raw, callable $decrypt): array
    {
        $questions = $assignment->questions->keyBy('id');
        $answers = [];

        foreach ($raw as $encryptedQuestionId => $value) {
            $questionId = is_string($encryptedQuestionId) ? $decrypt($encryptedQuestionId) : null;
            $question = $questionId !== null ? $questions->get($questionId) : null;

            if (! $question) {
                throw ValidationException::withMessages([
                    'answers' => 'One of the answers refers to a question that is not part of this assessment.',
                ]);
            }

            $canonical = $this->parseAnswer($question, $value, $decrypt);

            if ($canonical !== null) {
                $answers[$question->id] = $canonical;
            }
        }

        return $answers;
    }

    private function parseAnswer(AssignmentQuestion $question, mixed $value, callable $decrypt): mixed
    {
        $invalid = fn () => ValidationException::withMessages([
            'answers' => 'The answer to question '.($question->order + 1).' is not in a valid format.',
        ]);

        if ($value === null) {
            return null;
        }

        switch ($question->questionType()) {
            case AssignmentQuestion::TYPE_MULTIPLE_CHOICE:
                $values = is_array($value) ? array_values($value) : [$value];
                $validIds = $question->choices->pluck('id')->map(fn ($id) => (int) $id)->all();
                $ids = [];

                foreach ($values as $encryptedChoiceId) {
                    $choiceId = is_string($encryptedChoiceId) ? $decrypt($encryptedChoiceId) : null;

                    if ($choiceId === null || ! in_array($choiceId, $validIds, true)) {
                        throw $invalid();
                    }

                    $ids[$choiceId] = $choiceId;
                }

                if (! $question->allowsMultipleAnswers() && count($ids) > 1) {
                    throw $invalid();
                }

                $ids = array_values($ids);
                sort($ids);

                return $ids === [] ? null : $ids;

            case AssignmentQuestion::TYPE_IDENTIFICATION:
                if (! is_string($value) || mb_strlen($value) > self::MAX_TEXT_ANSWER) {
                    throw $invalid();
                }

                return trim($value) === '' ? null : $value;

            case AssignmentQuestion::TYPE_ENUMERATION:
                $expected = count($question->answer_config['items'] ?? []);

                if (! is_array($value) || count($value) > $expected) {
                    throw $invalid();
                }

                $items = [];

                foreach (array_values($value) as $item) {
                    if ($item !== null && (! is_string($item) || mb_strlen($item) > self::MAX_TEXT_ANSWER)) {
                        throw $invalid();
                    }

                    $items[] = is_string($item) ? $item : '';
                }

                $items = array_pad($items, $expected, '');

                return collect($items)->every(fn ($item) => trim($item) === '') ? null : $items;

            case AssignmentQuestion::TYPE_ESSAY:
                if (! is_string($value) || mb_strlen($value) > self::MAX_ESSAY_ANSWER) {
                    throw $invalid();
                }

                return trim($value) === '' ? null : $value;
        }

        throw $invalid();
    }

    /*
    |--------------------------------------------------------------------------
    | Scoring
    |--------------------------------------------------------------------------
    */

    /**
     * Score one question. Returns the automatic score (null for essays),
     * whether manual grading is required, and explanatory details.
     *
     * @return array{auto_score: ?float, requires_manual_grading: bool, details: array<string, mixed>}
     */
    public function scoreQuestion(AssignmentQuestion $question, mixed $answer): array
    {
        $points = (float) $question->points;

        switch ($question->questionType()) {
            case AssignmentQuestion::TYPE_MULTIPLE_CHOICE:
                $selected = collect(is_array($answer) ? $answer : [])->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
                $correct = $question->choices->where('is_correct', true)->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
                $isCorrect = $selected !== [] && $correct !== [] && $selected === $correct;

                return [
                    'auto_score' => $isCorrect ? $points : 0.0,
                    'requires_manual_grading' => false,
                    'details' => ['correct' => $isCorrect],
                ];

            case AssignmentQuestion::TYPE_IDENTIFICATION:
                $accepted = collect($question->answer_config['accepted_answers'] ?? [])
                    ->map(fn ($text) => self::normalizeText((string) $text))
                    ->filter()
                    ->all();
                $isCorrect = is_string($answer)
                    && self::normalizeText($answer) !== ''
                    && in_array(self::normalizeText($answer), $accepted, true);

                return [
                    'auto_score' => $isCorrect ? $points : 0.0,
                    'requires_manual_grading' => false,
                    'details' => ['correct' => $isCorrect],
                ];

            case AssignmentQuestion::TYPE_ENUMERATION:
                $result = $this->matchEnumeration($question, is_array($answer) ? $answer : []);
                $expected = max(1, $result['expected']);

                return [
                    'auto_score' => round($points * $result['matched'] / $expected, 2),
                    'requires_manual_grading' => false,
                    'details' => $result,
                ];

            case AssignmentQuestion::TYPE_ESSAY:
            default:
                return [
                    'auto_score' => null,
                    'requires_manual_grading' => true,
                    'details' => [],
                ];
        }
    }

    /**
     * @param  array<int, mixed>  $answers
     * @return array{expected: int, matched: int, ordered: bool, answer_matches: array<int, bool>}
     */
    public function matchEnumeration(AssignmentQuestion $question, array $answers): array
    {
        $items = collect($question->answer_config['items'] ?? [])
            ->map(fn ($item) => collect($item['accepted_answers'] ?? [])
                ->map(fn ($text) => self::normalizeText((string) $text))
                ->filter()
                ->unique()
                ->values()
                ->all())
            ->values()
            ->all();
        $ordered = (bool) ($question->answer_config['ordered'] ?? false);
        $expected = count($items);
        $normalized = [];
        $seen = [];

        // A repeated answer can earn credit at most once.
        foreach (array_values($answers) as $index => $answer) {
            $text = is_string($answer) ? self::normalizeText($answer) : '';
            $normalized[$index] = ($text === '' || isset($seen[$text])) ? '' : $text;

            if ($text !== '') {
                $seen[$text] = true;
            }
        }

        $answerMatches = array_fill(0, count($normalized), false);

        if ($ordered) {
            foreach ($normalized as $index => $text) {
                if ($text !== '' && isset($items[$index]) && in_array($text, $items[$index], true)) {
                    $answerMatches[$index] = true;
                }
            }
        } else {
            // Maximum bipartite matching (answers -> items) via augmenting paths.
            $itemOwner = array_fill(0, $expected, null);

            $tryAssign = function (int $answerIndex, array &$visited) use (&$tryAssign, &$itemOwner, $items, $normalized): bool {
                foreach ($items as $itemIndex => $accepted) {
                    if (isset($visited[$itemIndex]) || ! in_array($normalized[$answerIndex], $accepted, true)) {
                        continue;
                    }

                    $visited[$itemIndex] = true;

                    if ($itemOwner[$itemIndex] === null || $tryAssign($itemOwner[$itemIndex], $visited)) {
                        $itemOwner[$itemIndex] = $answerIndex;

                        return true;
                    }
                }

                return false;
            };

            foreach ($normalized as $index => $text) {
                if ($text !== '') {
                    $visited = [];
                    $tryAssign($index, $visited);
                }
            }

            foreach ($itemOwner as $owner) {
                if ($owner !== null) {
                    $answerMatches[$owner] = true;
                }
            }
        }

        return [
            'expected' => $expected,
            'matched' => min($expected, count(array_filter($answerMatches))),
            'ordered' => $ordered,
            'answer_matches' => array_values($answerMatches),
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Persistence
    |--------------------------------------------------------------------------
    */

    /**
     * Grade a finalized mixed submission from its versioned answers. Call
     * inside a transaction with the submission row locked.
     *
     * Fully automatic assessments get their authoritative Grade and are
     * approved immediately, mirroring legacy MCQ behavior. Assessments with
     * essay questions stay pending until faculty grade them manually.
     */
    public function gradeSubmission(Submission $submission, Assignment $assignment): void
    {
        $assignment->loadMissing('questions.choices');
        $answers = Submission::versionedAnswers($submission->answers);
        $now = now();

        $results = $assignment->questions->map(function (AssignmentQuestion $question) use ($submission, $answers, $now) {
            $answer = $answers[$question->id] ?? $answers[(string) $question->id] ?? null;
            $score = $this->scoreQuestion($question, $answer);

            return SubmissionQuestionResult::updateOrCreate(
                ['submission_id' => $submission->id, 'question_id' => $question->id],
                [
                    'question_type' => $question->questionType(),
                    'answer' => $answer === null ? null : ['value' => $answer],
                    'max_points' => (float) $question->points,
                    'auto_score' => $score['auto_score'],
                    'manual_score' => null,
                    'requires_manual_grading' => $score['requires_manual_grading'],
                    'details' => $score['details'],
                    'feedback' => null,
                    'graded_at' => $score['requires_manual_grading'] ? null : $now,
                ]
            );
        });

        // Rows for questions that no longer exist cannot occur (edits are
        // locked once submissions exist), but never leave stale rows behind.
        $submission->questionResults()
            ->whereNotIn('question_id', $assignment->questions->pluck('id'))
            ->delete();

        if ($results->contains(fn (SubmissionQuestionResult $result) => $result->requires_manual_grading)) {
            $submission->update(['status' => 'pending']);

            return;
        }

        $this->writeGrade($submission, $assignment, $results, 'Automatically graded.');
        $submission->update(['status' => 'approved']);
    }

    /**
     * Apply faculty scores and feedback, recompute the total, and update the
     * authoritative Grade. Essay questions require a score; on the others a
     * score replaces the automatic one, and a blank one restores it.
     *
     * @param  array<int, array{score?: mixed, feedback?: ?string}>  $entries  keyed by question id
     */
    public function applyManualGrades(Submission $submission, Assignment $assignment, array $entries, ?string $remarks): Grade
    {
        $results = $submission->questionResults()->get()->keyBy('question_id');
        $errors = [];

        foreach ($assignment->questions as $index => $question) {
            $result = $results->get($question->id);
            $entry = $entries[$question->id] ?? [];
            $label = 'Question '.($index + 1);

            if (! $result) {
                $errors['questions'] = 'This submission has not been scored yet. Ask the student to submit first.';

                break;
            }

            $feedback = isset($entry['feedback']) && is_string($entry['feedback']) ? trim($entry['feedback']) : null;

            if ($feedback !== null && mb_strlen($feedback) > 5000) {
                $errors["questions.{$index}.feedback"] = "{$label}: feedback must not exceed 5,000 characters.";
            }

            $updates = ['feedback' => $feedback === '' ? null : $feedback];

            $score = $entry['score'] ?? null;

            if ($result->requires_manual_grading || $score !== null) {
                if (! is_numeric($score) || (float) $score < 0 || (float) $score > (float) $result->max_points) {
                    $errors["questions.{$index}.score"] = "{$label}: enter a score from 0 to ".rtrim(rtrim(number_format((float) $result->max_points, 2, '.', ''), '0'), '.').'.';

                    continue;
                }

                $updates['manual_score'] = round((float) $score, 2);
                $updates['graded_at'] = now();
            } elseif (array_key_exists('score', $entry)) {
                $updates['manual_score'] = null;
            }

            $result->fill($updates);
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $results->each->save();

        $grade = $this->writeGrade($submission, $assignment, $results->values(), $remarks);
        $submission->update(['status' => 'approved']);

        return $grade;
    }

    /** @param Collection<int, SubmissionQuestionResult> $results */
    private function writeGrade(Submission $submission, Assignment $assignment, Collection $results, ?string $remarks): Grade
    {
        $total = round($results->sum(fn (SubmissionQuestionResult $result) => (float) ($result->effectiveScore() ?? 0)), 2);

        return Grade::updateOrCreate(
            ['submission_id' => $submission->id],
            [
                'student_id' => $submission->student_id,
                'section_id' => $assignment->section_id,
                'assignment_id' => $assignment->id,
                'raw_score' => min($total, (float) $assignment->max_score),
                'max_score' => $assignment->max_score,
                'remarks' => $remarks,
                'is_released' => false,
            ]
        );
    }
}
