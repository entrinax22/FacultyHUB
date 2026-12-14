<script setup lang="ts">
import {
    CheckCircle2,
    ChevronLeft,
    ChevronRight,
    CircleX,
} from 'lucide-vue-next';
import { nextTick, ref } from 'vue';
import FormattedText from '@/components/FormattedText.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';

type Question = {
    id: string;
    question: string;
    points: number;
    choices: {
        id: string;
        choice_text: string;
        is_correct: boolean | null;
        is_selected: boolean;
    }[];
    // Mixed assessments only. correct_answers and result are present only
    // after release.
    type?: 'multiple_choice' | 'identification' | 'enumeration' | 'essay';
    multiple_answers?: boolean;
    answer?: string | string[] | null;
    correct_answers?: string[] | string[][] | null;
    result?: {
        max_points: number;
        score: number | null;
        requires_manual_grading: boolean;
        answer_matches: boolean[] | null;
        feedback: string | null;
    } | null;
};

const props = defineProps<{
    questions: Question[];
    answersReleased: boolean;
}>();

const currentIndex = ref(0);

function selectedChoice(question: Question) {
    return question.choices.find((choice) => choice.is_selected);
}

function hasTextAnswer(question: Question) {
    const answer = question.answer;

    return Array.isArray(answer)
        ? answer.some((item) => item.trim() !== '')
        : Boolean(answer && answer.trim() !== '');
}

function isTextType(question: Question) {
    return Boolean(question.type && question.type !== 'multiple_choice');
}

function reviewState(question: Question) {
    // Mixed questions are judged by their released score.
    if (question.type) {
        const answered = isTextType(question)
            ? hasTextAnswer(question)
            : Boolean(selectedChoice(question));
        const result = question.result;

        if (!props.answersReleased || !result || result.score === null) {
            return answered ? 'answered' : 'unanswered';
        }

        if (result.score >= result.max_points) {
            return 'correct';
        }

        return result.score > 0 ? 'partial' : 'incorrect';
    }

    const selected = selectedChoice(question);

    if (!props.answersReleased || !selected) {
        return selected ? 'answered' : 'unanswered';
    }

    return selected.is_correct === true
        ? 'correct'
        : selected.is_correct === false
          ? 'incorrect'
          : 'answered';
}

function stateLabel(question: Question) {
    const state = reviewState(question);

    if (!props.answersReleased) {
        return state === 'answered' ? 'Answered' : 'Not answered';
    }

    return state === 'correct'
        ? 'Correct'
        : state === 'incorrect'
          ? 'Incorrect'
          : state === 'partial'
            ? 'Partly correct'
            : state === 'answered'
              ? 'Answered'
              : 'Not answered';
}

function formatPoints(value: number) {
    return Number.isInteger(value) ? String(value) : value.toFixed(2);
}

function enumerationAnswers(question: Question): string[] {
    return Array.isArray(question.answer) ? question.answer : [];
}

function acceptedFor(question: Question): string[][] {
    const answers = question.correct_answers ?? [];

    return question.type === 'enumeration'
        ? (answers as string[][])
        : [answers as string[]];
}

async function showQuestion(index: number) {
    if (index < 0 || index >= props.questions.length) {
        return;
    }

    currentIndex.value = index;
    await nextTick();
    document
        .getElementById(`submission-question-${index + 1}`)
        ?.scrollIntoView({
            behavior: window.matchMedia('(prefers-reduced-motion: reduce)')
                .matches
                ? 'auto'
                : 'smooth',
            block: 'start',
        });
}
</script>

<template>
    <div class="grid min-w-0 gap-4 lg:grid-cols-[minmax(0,1fr)_17rem]">
        <Card
            v-if="questions[currentIndex]"
            :id="`submission-question-${currentIndex + 1}`"
            tabindex="-1"
            :aria-labelledby="`submission-question-title-${currentIndex + 1}`"
            class="order-2 min-w-0 scroll-mt-6 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none lg:order-1"
        >
            <CardHeader
                class="flex flex-row items-start justify-between gap-3 px-4 sm:px-6"
            >
                <CardTitle
                    :id="`submission-question-title-${currentIndex + 1}`"
                    class="text-base leading-relaxed"
                    aria-live="polite"
                >
                    Question {{ currentIndex + 1 }} of {{ questions.length }}
                </CardTitle>
                <Badge
                    v-if="
                        props.answersReleased &&
                        questions[currentIndex].result?.score != null
                    "
                    variant="secondary"
                    class="shrink-0 tabular-nums"
                >
                    {{ formatPoints(questions[currentIndex].result!.score!) }}
                    /
                    {{
                        formatPoints(questions[currentIndex].result!.max_points)
                    }}
                    pts
                </Badge>
                <Badge v-else variant="secondary" class="shrink-0">
                    {{ questions[currentIndex].points }} pts
                </Badge>
            </CardHeader>

            <CardContent class="space-y-5 px-4 sm:px-6">
                <p class="max-w-4xl text-sm leading-relaxed break-words">
                    <FormattedText :text="questions[currentIndex].question" />
                </p>

                <!-- Mixed: identification, enumeration, essay -->
                <div
                    v-if="isTextType(questions[currentIndex])"
                    class="space-y-3 text-sm"
                >
                    <div v-if="questions[currentIndex].type === 'enumeration'">
                        <p
                            class="mb-1.5 text-xs font-medium text-muted-foreground"
                        >
                            Your answers
                        </p>
                        <ol class="space-y-1">
                            <li
                                v-for="(value, index) in enumerationAnswers(
                                    questions[currentIndex],
                                )"
                                :key="index"
                                class="flex items-center gap-2"
                            >
                                <template v-if="props.answersReleased">
                                    <CheckCircle2
                                        v-if="
                                            questions[currentIndex].result
                                                ?.answer_matches?.[index]
                                        "
                                        class="size-4 shrink-0 text-green-600"
                                        aria-label="Counted"
                                    />
                                    <CircleX
                                        v-else
                                        class="size-4 shrink-0 text-red-600"
                                        aria-label="Not counted"
                                    />
                                </template>
                                <span class="break-words">{{
                                    value || '—'
                                }}</span>
                            </li>
                        </ol>
                    </div>
                    <div v-else>
                        <p
                            class="mb-1.5 text-xs font-medium text-muted-foreground"
                        >
                            Your answer
                        </p>
                        <p
                            class="rounded-lg border bg-muted/30 px-3 py-2 break-words whitespace-pre-wrap"
                        >
                            {{
                                questions[currentIndex].answer ||
                                '— No answer —'
                            }}
                        </p>
                    </div>

                    <div
                        v-if="
                            props.answersReleased &&
                            questions[currentIndex].correct_answers?.length
                        "
                    >
                        <p
                            class="mb-1.5 text-xs font-medium text-muted-foreground"
                        >
                            Accepted answers
                        </p>
                        <ol
                            class="space-y-1"
                            :class="
                                questions[currentIndex].type === 'enumeration'
                                    ? 'list-inside list-decimal'
                                    : ''
                            "
                        >
                            <li
                                v-for="(accepted, index) in acceptedFor(
                                    questions[currentIndex],
                                )"
                                :key="index"
                                class="break-words"
                            >
                                {{ accepted.join(' / ') }}
                            </li>
                        </ol>
                    </div>

                    <p
                        v-if="
                            questions[currentIndex].type === 'essay' &&
                            !props.answersReleased
                        "
                        class="text-xs text-muted-foreground"
                    >
                        Your instructor scores this answer.
                    </p>
                </div>

                <div v-else class="space-y-2">
                    <p
                        v-if="questions[currentIndex].multiple_answers"
                        class="text-xs text-muted-foreground"
                    >
                        More than one answer could be selected.
                    </p>
                    <div
                        v-for="choice in questions[currentIndex].choices"
                        :key="choice.id"
                        class="flex min-w-0 items-start gap-2 rounded-lg border px-3 py-2.5 text-sm"
                        :class="{
                            'border-green-200 bg-green-50 text-green-900 dark:border-green-800 dark:bg-green-950 dark:text-green-100':
                                props.answersReleased &&
                                choice.is_correct === true,
                            'border-red-200 bg-red-50 text-red-900 dark:border-red-800 dark:bg-red-950 dark:text-red-100':
                                props.answersReleased &&
                                choice.is_selected &&
                                choice.is_correct === false,
                            'border-primary/30 bg-primary/5 text-slate-900 dark:text-slate-100':
                                !props.answersReleased && choice.is_selected,
                            'border-muted':
                                props.answersReleased &&
                                choice.is_correct !== true &&
                                !(
                                    choice.is_selected &&
                                    choice.is_correct === false
                                ),
                        }"
                    >
                        <span
                            class="w-4 shrink-0 text-xs font-semibold"
                            aria-hidden="true"
                        >
                            {{ choice.is_selected ? '►' : '' }}
                        </span>
                        <span class="min-w-0 flex-1 break-words">
                            <FormattedText :text="choice.choice_text" />
                        </span>
                        <span
                            v-if="choice.is_selected"
                            class="shrink-0 text-xs font-medium"
                        >
                            Your answer
                        </span>
                        <span
                            v-if="
                                props.answersReleased &&
                                choice.is_correct === true
                            "
                            class="shrink-0 text-xs font-medium text-green-600 dark:text-green-400"
                        >
                            Correct
                        </span>
                        <span
                            v-else-if="
                                props.answersReleased &&
                                choice.is_selected &&
                                choice.is_correct === false
                            "
                            class="shrink-0 text-xs font-medium text-red-600 dark:text-red-400"
                        >
                            Incorrect
                        </span>
                    </div>
                </div>

                <div
                    v-if="
                        props.answersReleased &&
                        questions[currentIndex].result?.feedback
                    "
                    class="rounded-lg border-l-4 border-primary/50 bg-muted/30 px-3 py-2 text-sm"
                >
                    <p class="text-xs font-medium text-muted-foreground">
                        Instructor feedback
                    </p>
                    <p class="mt-1 break-words whitespace-pre-line">
                        {{ questions[currentIndex].result?.feedback }}
                    </p>
                </div>

                <div
                    class="flex items-center justify-between gap-3 border-t pt-4"
                >
                    <Button
                        type="button"
                        variant="outline"
                        :disabled="currentIndex === 0"
                        @click="showQuestion(currentIndex - 1)"
                    >
                        <ChevronLeft class="mr-1 size-4" />
                        Previous
                    </Button>
                    <span
                        class="text-sm text-muted-foreground"
                        aria-hidden="true"
                    >
                        {{ currentIndex + 1 }} / {{ questions.length }}
                    </span>
                    <Button
                        type="button"
                        variant="outline"
                        :disabled="currentIndex === questions.length - 1"
                        @click="showQuestion(currentIndex + 1)"
                    >
                        Next
                        <ChevronRight class="ml-1 size-4" />
                    </Button>
                </div>
            </CardContent>
        </Card>

        <Card
            class="order-1 min-w-0 lg:sticky lg:top-4 lg:order-2 lg:self-start"
        >
            <CardHeader class="px-4 pb-3 sm:px-5">
                <CardTitle class="text-sm">Questions</CardTitle>
                <p class="text-xs text-muted-foreground" aria-live="polite">
                    {{ currentIndex + 1 }} of {{ questions.length }} selected
                </p>
            </CardHeader>
            <CardContent class="space-y-3 px-4 sm:px-5">
                <nav aria-label="Question navigator">
                    <div
                        class="grid max-h-64 grid-cols-5 gap-2 overflow-y-auto pr-1 sm:grid-cols-8 lg:grid-cols-4"
                    >
                        <Button
                            v-for="(question, index) in questions"
                            :key="question.id"
                            type="button"
                            variant="outline"
                            class="relative h-10 w-full min-w-0 p-0"
                            :class="{
                                'border-emerald-700 bg-emerald-700 text-white ring-2 ring-primary ring-offset-2 dark:border-emerald-300 dark:bg-emerald-300 dark:text-emerald-950':
                                    currentIndex === index,
                                'border-green-500 bg-green-50 text-green-800 dark:bg-green-950 dark:text-green-200':
                                    props.answersReleased &&
                                    currentIndex !== index &&
                                    reviewState(question) === 'correct',
                                'border-red-500 bg-red-50 text-red-800 dark:bg-red-950 dark:text-red-200':
                                    props.answersReleased &&
                                    currentIndex !== index &&
                                    reviewState(question) === 'incorrect',
                                'border-amber-500 bg-amber-50 text-amber-900 dark:bg-amber-950 dark:text-amber-200':
                                    props.answersReleased &&
                                    currentIndex !== index &&
                                    reviewState(question) === 'partial',
                                'border-primary/40 bg-primary/5':
                                    !props.answersReleased &&
                                    reviewState(question) === 'answered',
                            }"
                            :aria-current="
                                currentIndex === index ? 'step' : undefined
                            "
                            :aria-label="`Question ${index + 1}, ${stateLabel(question)}${currentIndex === index ? ', selected' : ''}`"
                            @click="showQuestion(index)"
                        >
                            {{ index + 1 }}
                            <CheckCircle2
                                v-if="
                                    props.answersReleased &&
                                    reviewState(question) === 'correct'
                                "
                                class="absolute -top-1 -right-1 size-4 rounded-full bg-card text-green-600"
                                aria-hidden="true"
                            />
                            <CircleX
                                v-else-if="
                                    props.answersReleased &&
                                    reviewState(question) === 'incorrect'
                                "
                                class="absolute -top-1 -right-1 size-4 rounded-full bg-card text-red-600"
                                aria-hidden="true"
                            />
                            <span
                                v-else-if="
                                    !props.answersReleased &&
                                    reviewState(question) === 'answered'
                                "
                                class="absolute -top-0.5 -right-0.5 size-2 rounded-full bg-primary"
                                aria-hidden="true"
                            />
                        </Button>
                    </div>
                </nav>
                <p class="text-xs leading-relaxed text-muted-foreground">
                    {{
                        props.answersReleased
                            ? 'Correctness is shown because the answer key has been released.'
                            : 'Markers show answered questions only. Correctness is hidden until answers are released.'
                    }}
                </p>
            </CardContent>
        </Card>
    </div>
</template>
