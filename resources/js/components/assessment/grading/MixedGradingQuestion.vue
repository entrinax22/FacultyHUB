<script setup lang="ts">
import { Check, X } from 'lucide-vue-next';
import { computed } from 'vue';
import FormattedText from '@/components/FormattedText.vue';

import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { QUESTION_TYPE_META } from '@/lib/assignmentDisplay';
import { QUESTION_TYPE_LABELS } from '@/lib/assignmentTypes';
import type { AnswerConfig, QuestionType } from '@/lib/assignmentTypes';

export type GradingQuestion = {
    id: string;
    question: string | null;
    points: string | number;
    type: QuestionType;
    answer_config: AnswerConfig | null;
    answer: string | string[] | null;
    choices: {
        id: string;
        choice_text: string;
        is_correct: boolean;
        is_selected: boolean;
    }[];
    result: {
        max_points: number;
        auto_score: number | null;
        manual_score: number | null;
        score: number | null;
        requires_manual_grading: boolean;
        details: { answer_matches?: boolean[]; correct?: boolean } | null;
        feedback: string | null;
    } | null;
};

export type GradingEntry = { score: number | null; feedback: string };

const entry = defineModel<GradingEntry>({ required: true });

const props = defineProps<{
    question: GradingQuestion;
    number: number;
    scoreError?: string;
    feedbackError?: string;
    readonly?: boolean;
}>();

const domId = computed(() => `grade-q${props.number}`);
const maxPoints = computed(
    () => props.question.result?.max_points ?? Number(props.question.points),
);
const isEssay = computed(() => props.question.type === 'essay');
const autoScore = computed(() => props.question.result?.auto_score ?? 0);
const shownScore = computed(() => entry.value.score ?? autoScore.value);
const enumerationAnswers = computed(() =>
    Array.isArray(props.question.answer) ? props.question.answer : [],
);
const matches = computed(
    () => props.question.result?.details?.answer_matches ?? [],
);

function format(value: number) {
    return Number.isInteger(value) ? String(value) : value.toFixed(2);
}
</script>

<template>
    <article
        class="space-y-4 rounded-xl border border-l-4 bg-card p-4"
        :class="QUESTION_TYPE_META[props.question.type].accent"
        :aria-labelledby="`${domId}-title`"
    >
        <header class="flex flex-wrap items-start justify-between gap-2">
            <div class="min-w-0">
                <p
                    :id="`${domId}-title`"
                    class="flex items-center gap-1.5 text-sm font-medium text-muted-foreground"
                >
                    <component
                        :is="QUESTION_TYPE_META[props.question.type].icon"
                        class="size-4"
                        :class="QUESTION_TYPE_META[props.question.type].text"
                        aria-hidden="true"
                    />
                    Question {{ props.number }} ·
                    {{ QUESTION_TYPE_LABELS[props.question.type] }}
                </p>
                <p class="mt-1 font-medium whitespace-pre-line">
                    <FormattedText :text="props.question.question" />
                </p>
            </div>
            <Badge
                v-if="!isEssay"
                variant="outline"
                class="shrink-0 tabular-nums"
                :class="
                    shownScore >= maxPoints
                        ? 'border-emerald-600/40 text-emerald-700 dark:text-emerald-400'
                        : ''
                "
            >
                {{ format(shownScore) }} / {{ format(maxPoints) }}
            </Badge>
            <Badge v-else variant="secondary" class="shrink-0 tabular-nums">
                {{ format(maxPoints) }} points · you score
            </Badge>
        </header>

        <!-- Multiple choice -->
        <ul
            v-if="props.question.type === 'multiple_choice'"
            class="space-y-1.5"
        >
            <li
                v-for="choice in props.question.choices"
                :key="choice.id"
                class="flex items-center gap-2 rounded-md border px-3 py-2 text-sm"
                :class="
                    choice.is_correct
                        ? 'border-emerald-600/40 bg-emerald-50 dark:bg-emerald-500/10'
                        : choice.is_selected
                          ? 'border-destructive/40 bg-destructive/5'
                          : ''
                "
            >
                <Check
                    v-if="choice.is_correct"
                    class="size-4 shrink-0 text-emerald-600"
                    aria-label="Correct choice"
                />
                <X
                    v-else-if="choice.is_selected"
                    class="size-4 shrink-0 text-destructive"
                    aria-label="Incorrect selection"
                />
                <span v-else class="size-4 shrink-0" aria-hidden="true" />
                <span class="min-w-0 flex-1 break-words"
                    ><FormattedText :text="choice.choice_text"
                /></span>
                <span
                    v-if="choice.is_selected"
                    class="shrink-0 text-xs text-muted-foreground"
                    >Student's choice</span
                >
            </li>
        </ul>

        <!-- Identification -->
        <dl
            v-else-if="props.question.type === 'identification'"
            class="grid gap-2 text-sm sm:grid-cols-[8rem_1fr]"
        >
            <dt class="text-muted-foreground">Student answer</dt>
            <dd class="break-words">
                {{ props.question.answer || '— No answer —' }}
            </dd>
            <dt class="text-muted-foreground">Accepted</dt>
            <dd class="break-words">
                {{
                    (props.question.answer_config?.accepted_answers ?? []).join(
                        ', ',
                    )
                }}
            </dd>
        </dl>

        <!-- Enumeration -->
        <div
            v-else-if="props.question.type === 'enumeration'"
            class="grid gap-4 text-sm sm:grid-cols-2"
        >
            <div>
                <p class="mb-1.5 text-muted-foreground">
                    Student answers
                    {{
                        props.question.answer_config?.ordered
                            ? '(in order)'
                            : '(any order)'
                    }}
                </p>
                <ol class="space-y-1">
                    <li
                        v-for="(value, index) in enumerationAnswers"
                        :key="index"
                        class="flex items-center gap-2"
                    >
                        <Check
                            v-if="matches[index]"
                            class="size-4 shrink-0 text-emerald-600"
                            aria-label="Counted"
                        />
                        <X
                            v-else
                            class="size-4 shrink-0 text-muted-foreground"
                            aria-label="Not counted"
                        />
                        <span class="break-words">{{ value || '—' }}</span>
                    </li>
                    <li
                        v-if="enumerationAnswers.length === 0"
                        class="text-muted-foreground"
                    >
                        No answer
                    </li>
                </ol>
            </div>
            <div>
                <p class="mb-1.5 text-muted-foreground">Expected items</p>
                <ol class="list-inside list-decimal space-y-1">
                    <li
                        v-for="(item, index) in props.question.answer_config
                            ?.items ?? []"
                        :key="index"
                        class="break-words"
                    >
                        {{ item.accepted_answers.join(' / ') }}
                    </li>
                </ol>
            </div>
        </div>

        <!-- Essay -->
        <div v-else class="space-y-3 text-sm">
            <div
                class="max-h-80 overflow-y-auto rounded-md border bg-muted/30 p-3 break-words whitespace-pre-wrap"
            >
                {{ props.question.answer || '— No answer —' }}
            </div>
            <p
                v-if="props.question.answer_config?.guidelines"
                class="text-xs text-muted-foreground"
            >
                <span class="font-medium">Your criteria:</span>
                {{ props.question.answer_config.guidelines }}
            </p>
        </div>

        <!-- Faculty input -->
        <div class="grid gap-3 border-t pt-3 sm:grid-cols-[8rem_1fr]">
            <div class="grid content-start gap-1.5">
                <Label :for="`${domId}-score`">
                    {{ isEssay ? 'Score' : 'Change score' }} (0–{{
                        format(maxPoints)
                    }})
                </Label>
                <Input
                    :id="`${domId}-score`"
                    :model-value="entry.score ?? ''"
                    type="number"
                    min="0"
                    :max="maxPoints"
                    step="0.25"
                    inputmode="decimal"
                    :placeholder="isEssay ? undefined : format(autoScore)"
                    :disabled="props.readonly"
                    :aria-invalid="props.scoreError ? true : undefined"
                    @update:model-value="
                        entry = {
                            ...entry,
                            score:
                                $event === '' || $event === null
                                    ? null
                                    : Number($event),
                        }
                    "
                />
                <InputError :message="props.scoreError" />
            </div>
            <div class="grid gap-1.5">
                <Label :for="`${domId}-feedback`">
                    Feedback
                    <span class="font-normal text-muted-foreground"
                        >(optional, shown after release)</span
                    >
                </Label>
                <Textarea
                    :id="`${domId}-feedback`"
                    :model-value="entry.feedback"
                    rows="2"
                    maxlength="5000"
                    :disabled="props.readonly"
                    :aria-invalid="props.feedbackError ? true : undefined"
                    @update:model-value="
                        entry = { ...entry, feedback: String($event) }
                    "
                />
                <InputError :message="props.feedbackError" />
            </div>
        </div>
    </article>
</template>
