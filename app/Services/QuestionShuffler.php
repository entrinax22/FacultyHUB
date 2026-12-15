<?php

namespace App\Services;

use App\Models\Assignment;
use Illuminate\Support\Collection;

/**
 * The order one student sees, when the teacher turned shuffling on. It is
 * derived from the student and the question ids, so it is the same on every
 * visit and nothing has to be stored. Answers are kept by id, so grading is
 * not affected.
 *
 * Items that depend on their position stay where the teacher put them:
 * questions sharing a code block or passage, "items 36-37", "the code above",
 * "All of the above", and choices that name other choices by letter.
 */
class QuestionShuffler
{
    public function apply(Assignment $assignment, int $studentId): void
    {
        if (! $assignment->isQuestionBased()
            || ! ($assignment->shuffle_questions || $assignment->shuffle_choices)) {
            return;
        }

        $seed = "shuffle:{$assignment->id}:{$studentId}";
        $questions = $assignment->questions->values();

        if ($assignment->shuffle_choices) {
            foreach ($questions as $question) {
                $question->setRelation('choices', $this->choices($question->choices->values(), $seed));
            }
        }

        if ($assignment->shuffle_questions) {
            $questions = $this->reorder($questions, $this->pinnedQuestions($questions), "{$seed}:question");
        }

        $assignment->setRelation('questions', $questions);
    }

    private function choices(Collection $choices, string $seed): Collection
    {
        $pinned = [];

        foreach ($choices as $index => $choice) {
            $text = (string) $choice->choice_text;

            // "Both A and B" only makes sense in the written order.
            if (preg_match('/\b[A-D]\s*(and|&|or)\s*[A-D]\b/', $text)
                || preg_match('/\b(both|either|neither)\s+[a-d]\s+(and|or|nor)\s+[a-d]\b/i', $text)) {
                return $choices;
            }

            if (preg_match('/\b(all|none|any)\s+of\s+(the\s+)?(above|these|choices|options)\b/i', $text)) {
                $pinned[$index] = true;
            }
        }

        return $this->reorder($choices, $pinned, "{$seed}:choice");
    }

    /** @return array<int, bool> positions that must not move */
    private function pinnedQuestions(Collection $questions): array
    {
        $texts = $questions->map(fn ($question) => str_replace("\r\n", "\n", trim((string) $question->question)))->all();
        $references = array_map(fn (string $text) => $this->sharedReference($text), $texts);
        $pinned = [];

        foreach ($texts as $index => $text) {
            $reference = $references[$index];

            if ($reference !== '' && in_array($reference, [$references[$index - 1] ?? null, $references[$index + 1] ?? null], true)) {
                $pinned[$index] = true;
            }

            if (preg_match('/\b(items?|questions?|numbers?|nos?\.)\s*(\d+)\s*(?:-|–|to|and)\s*(\d+)/iu', $text, $range)) {
                foreach (range((int) $range[2], min((int) $range[3], count($texts))) as $number) {
                    $pinned[$number - 1] = true;
                }
            }

            if (preg_match('/\b(previous (question|item|number|code)|(code|passage|table|figure|program) above)\b/i', $text)) {
                $pinned[$index] = true;
                $pinned[$index - 1] = true;
            }
        }

        return $pinned;
    }

    /** Same rule as resources/js/lib/questionReference.ts. */
    private function sharedReference(string $text): string
    {
        if (preg_match('/^[\s\S]*```[\s\S]*?```/', $text, $block)) {
            return $block[0];
        }

        $blankLine = strrpos($text, "\n\n");

        return $blankLine ? rtrim(substr($text, 0, $blankLine)) : '';
    }

    /**
     * Shuffles the items that are free to move among the free positions.
     *
     * @param  array<int, bool>  $pinned
     */
    private function reorder(Collection $items, array $pinned, string $seed): Collection
    {
        $free = $items
            ->reject(fn ($item, $index) => isset($pinned[$index]))
            ->sortBy(fn ($item) => hash_hmac('sha256', "{$seed}:{$item->id}", (string) config('app.key')))
            ->values();
        $next = 0;

        return $items->map(function ($item, $index) use ($pinned, $free, &$next) {
            return isset($pinned[$index]) ? $item : $free[$next++];
        })->values();
    }
}
