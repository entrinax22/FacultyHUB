<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import axios from 'axios';

import { Bot, CheckCircle2, Loader2, User } from 'lucide-vue-next';

import { computed, onMounted, ref } from 'vue';
import AiGradingPanel from '@/components/AiGradingPanel.vue';
import MixedGradingQuestion from '@/components/assessment/grading/MixedGradingQuestion.vue';
import type {
    GradingEntry,
    GradingQuestion,
} from '@/components/assessment/grading/MixedGradingQuestion.vue';
import StatusPill from '@/components/assignments/StatusPill.vue';
import FormattedText from '@/components/FormattedText.vue';
import InputError from '@/components/InputError.vue';
import SectionBackLink from '@/components/SectionBackLink.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';

import { formatDateTime, submissionStatus } from '@/lib/assignmentDisplay';
import { showApiError, showApiToast } from '@/lib/flashToast';

/*
|--------------------------------------------------------------------------
| Types
|--------------------------------------------------------------------------
*/

type Choice = {
    id: string;
    choice_text: string;
    is_correct: boolean;
    is_selected: boolean;
};

type Question = {
    id: string;
    question: string | null;
    points: string | number;
    selected_choice_id: string | null;
    choices: Choice[];
    // Mixed assessments only.
    type?: GradingQuestion['type'];
    answer_config?: GradingQuestion['answer_config'];
    answer?: GradingQuestion['answer'];
    result?: GradingQuestion['result'];
};

type InlineComment = {
    line: number;
    comment: string;
};

type AiFeedbackContent = {
    score: number;
    correctness: number;
    code_quality: number;
    logic_quality: number;
    inline_comments: InlineComment[];
    overall_comment: string;
};

type AiFeedback = {
    id: string;
    score: number;
    feedback: AiFeedbackContent | null;
};

type Grade = {
    id: string;
    raw_score: number;
    max_score: number;
    percentage: number | null;
    status: string | null;
    remarks: string | null;
    is_released: boolean;
};

type Student = {
    id: string;
    first_name: string;
    last_name: string;
    student_no: string;
};

type Subject = {
    id: string;
    code: string;
    name: string;
};

type Section = {
    id: string;
    name: string;
    subject: Subject | null;
};

type Assignment = {
    id: string;
    title: string;
    type: string;
    max_score: number;
    section: Section | null;
};

type Submission = {
    id: string;
    status: string;
    content: string | null;
    submitted_at: string;
    // Started exam attempt that the student has not submitted yet.
    in_progress?: boolean;

    student: Student | null;

    assignment: Assignment | null;

    /*
     * Questions are returned directly under submission.
     */
    questions: Question[];

    grade: Grade | null;

    ai_feedback: AiFeedback | null;
};

type GradingResponse = {
    success: boolean;
    message: string;
    data: {
        submission: Submission;
    };
};

/*
|--------------------------------------------------------------------------
| Props
|--------------------------------------------------------------------------
*/

const props = defineProps<{
    submissionId: string;
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Assignments',
                href: '#',
            },
            {
                title: 'Grade Submission',
                href: '#',
            },
        ],
    },
});

/*
|--------------------------------------------------------------------------
| State
|--------------------------------------------------------------------------
*/

const submission = ref<Submission | null>(null);

const loading = ref(true);

const rawScore = ref<number>(0);

const remarks = ref('');

const errors = ref<Record<string, string>>({});

/** Laravel sends a list of messages per field; show the first. */
function firstError(key: string): string | undefined {
    const value: unknown = errors.value[key];

    return Array.isArray(value) ? value[0] : (value as string | undefined);
}

const processing = ref(false);

/*
|--------------------------------------------------------------------------
| Mixed Assessments
|--------------------------------------------------------------------------
|
| Automatic questions keep their computed score; faculty score essays and
| may leave feedback on any question. The total is computed, not typed.
*/

const isMixed = computed(() => submission.value?.assignment?.type === 'mixed');

const mixedEntries = ref<Record<string, GradingEntry>>({});

const mixedQuestions = computed(
    () => (submission.value?.questions ?? []) as GradingQuestion[],
);

const mixedTotal = computed(() =>
    mixedQuestions.value.reduce((sum, question) => {
        return (
            sum +
            (mixedEntries.value[question.id]?.score ??
                question.result?.auto_score ??
                0)
        );
    }, 0),
);

const ungradedEssays = computed(
    () =>
        mixedQuestions.value.filter(
            (question) =>
                question.type === 'essay' &&
                mixedEntries.value[question.id]?.score == null,
        ).length,
);

function initMixedEntries() {
    mixedEntries.value = Object.fromEntries(
        mixedQuestions.value.map((question) => [
            question.id,
            {
                score: question.result?.manual_score ?? null,
                feedback: question.result?.feedback ?? '',
            },
        ]),
    );
}

function questionError(index: number, field: 'score' | 'feedback') {
    const value = (errors.value as Record<string, string | string[]>)[
        `questions.${index}.${field}`
    ];

    return Array.isArray(value) ? value[0] : value;
}

/*
|--------------------------------------------------------------------------
| Load Submission
|--------------------------------------------------------------------------
*/

async function loadSubmission() {
    loading.value = true;

    try {
        const response = await axios.get<GradingResponse>(
            `/submissions/${props.submissionId}/grade/data`,
        );

        submission.value = response.data.data.submission;

        rawScore.value =
            submission.value.grade?.raw_score ??
            submission.value.ai_feedback?.score ??
            0;

        remarks.value = submission.value.grade?.remarks ?? '';

        initMixedEntries();
    } catch (error) {
        submission.value = null;

        console.error('Failed to load grading data:', error);

        showApiError(error);
    } finally {
        loading.value = false;
    }
}

/*
|--------------------------------------------------------------------------
| Approve / Save Grade
|--------------------------------------------------------------------------
*/

async function approve() {
    if (!submission.value) {
        return;
    }

    errors.value = {};
    processing.value = true;

    try {
        const response = await axios.post(
            `/submissions/${submission.value.id}/approve`,
            isMixed.value
                ? {
                      question_scores: mixedEntries.value,
                      remarks: remarks.value,
                  }
                : {
                      raw_score: rawScore.value,
                      remarks: remarks.value,
                  },
        );

        showApiToast(response);

        await loadSubmission();
    } catch (error) {
        if (axios.isAxiosError(error) && error.response?.status === 422) {
            errors.value = error.response.data?.errors ?? {};
        } else {
            console.error('Submission approval failed:', error);

            showApiError(error);
        }
    } finally {
        processing.value = false;
    }
}

/*
|--------------------------------------------------------------------------
| MCQ Helpers
|--------------------------------------------------------------------------
*/

/**
 * Get the student's selected choice.
 *
 * The backend now returns `is_selected` directly
 * on each choice, so there is no need to search
 * through submission.answers.
 */
function getStudentAnswer(question: Question): Choice | null {
    return question.choices.find((choice) => choice.is_selected) ?? null;
}

/**
 * Determine whether the question has a recorded
 * student answer.
 */
function hasStudentAnswer(question: Question): boolean {
    return getStudentAnswer(question) !== null;
}

/**
 * Determine whether this choice was selected
 * by the student.
 */
function isStudentChoice(choice: Choice): boolean {
    return choice.is_selected;
}

/**
 * Determine whether this choice was selected
 * by the student and is incorrect.
 */
function isIncorrectStudentChoice(choice: Choice): boolean {
    return choice.is_selected && !choice.is_correct;
}

/*
|--------------------------------------------------------------------------
| Mounted
|--------------------------------------------------------------------------
*/

onMounted(() => {
    loadSubmission();
});
</script>

<template>
    <Head
        :title="
            submission
                ? `Grade — ${submission.student?.last_name}, ${submission.student?.first_name}`
                : 'Grade Submission'
        "
    />

    <!-- ================================================================ -->
    <!-- Loading -->
    <!-- ================================================================ -->

    <div v-if="loading" class="flex min-h-[400px] items-center justify-center">
        <div class="flex items-center gap-2 text-sm text-muted-foreground">
            <Loader2 class="h-4 w-4 animate-spin" />

            Loading submission...
        </div>
    </div>

    <!-- ================================================================ -->
    <!-- Failed to Load -->
    <!-- ================================================================ -->

    <div
        v-else-if="!submission"
        class="flex min-h-[400px] items-center justify-center"
    >
        <div class="text-center">
            <p class="font-medium">Unable to load submission.</p>

            <p class="mt-1 text-sm text-muted-foreground">
                The submission could not be found.
            </p>
        </div>
    </div>

    <!-- ================================================================ -->
    <!-- Grading Page -->
    <!-- ================================================================ -->

    <div
        v-else
        class="flex h-full w-full max-w-7xl flex-1 flex-col gap-5 p-3 sm:p-4 lg:p-6"
    >
        <!-- ============================================================ -->
        <!-- Header -->
        <!-- ============================================================ -->

        <SectionBackLink
            class="-mb-3"
            v-if="submission.assignment"
            :href="`/assignments/${submission.assignment.id}`"
            label="Back to Assignment"
        />
        <SectionBackLink
            class="-mb-3"
            v-else
            href="/sections"
            label="Back to Sections"
        />
        <header
            class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between"
        >
            <div class="min-w-0 space-y-1">
                <p class="text-sm break-words text-muted-foreground">
                    {{ submission.assignment?.title }}
                    <span v-if="submission.assignment?.section?.subject">
                        · {{ submission.assignment.section.subject.code }}
                    </span>
                </p>
                <h1
                    class="text-xl font-semibold tracking-tight break-words sm:text-2xl"
                >
                    {{ submission.student?.last_name }},
                    {{ submission.student?.first_name }}
                </h1>
                <p
                    class="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm text-muted-foreground"
                >
                    <span class="font-mono">{{
                        submission.student?.student_no
                    }}</span>
                    <span
                        >Submitted
                        {{ formatDateTime(submission.submitted_at) }}</span
                    >
                </p>
            </div>
            <div class="flex shrink-0 flex-wrap items-center gap-2">
                <StatusPill :tone="submissionStatus(submission.status).tone">
                    <Loader2
                        v-if="submission.status === 'grading'"
                        class="animate-spin"
                        aria-hidden="true"
                    />
                    {{ submissionStatus(submission.status).label }}
                </StatusPill>
                <StatusPill
                    v-if="submission.grade"
                    :tone="submission.grade.is_released ? 'success' : 'neutral'"
                >
                    {{
                        submission.grade.is_released
                            ? 'Grade released'
                            : 'Not released'
                    }}
                </StatusPill>
            </div>
        </header>

        <!-- ============================================================ -->
        <!-- Main Content -->
        <!-- ============================================================ -->

        <div
            class="grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_22rem] xl:grid-cols-[minmax(0,1fr)_24rem]"
        >
            <!-- ======================================================== -->
            <!-- Left: Student Submission -->
            <!-- ======================================================== -->

            <section class="min-w-0 space-y-4" aria-labelledby="work-heading">
                <h2 id="work-heading" class="text-sm font-semibold">
                    Student work
                </h2>

                <!-- ==================================================== -->
                <!-- Essay -->
                <!-- ==================================================== -->

                <div
                    v-if="submission.assignment?.type === 'essay'"
                    class="min-h-[200px] rounded-xl border p-4 text-sm leading-relaxed whitespace-pre-wrap"
                >
                    {{ submission.content || '(No content)' }}
                </div>

                <!-- ==================================================== -->
                <!-- Code -->
                <!-- ==================================================== -->

                <div
                    v-else-if="submission.assignment?.type === 'code'"
                    class="rounded-xl border bg-zinc-950 p-4"
                >
                    <pre
                        class="overflow-x-auto font-mono text-sm whitespace-pre-wrap text-green-400"
                        >{{ submission.content || '(No code)' }}</pre
                    >
                </div>

                <!-- ==================================================== -->
                <!-- MCQ -->
                <!-- ==================================================== -->

                <div
                    v-else-if="submission.assignment?.type === 'mcq'"
                    class="space-y-3"
                >
                    <!-- No Questions -->

                    <div
                        v-if="submission.questions.length === 0"
                        class="rounded-xl border p-6 text-center text-sm text-muted-foreground"
                    >
                        No questions were found for this submission.
                    </div>

                    <!-- Questions -->

                    <div
                        v-for="(
                            question, questionIndex
                        ) in submission.questions"
                        :key="question.id"
                        class="space-y-3 rounded-xl border p-4"
                    >
                        <!-- Question Header -->

                        <div class="flex items-start justify-between gap-3">
                            <p class="text-sm font-medium">
                                {{ questionIndex + 1 }}.

                                <FormattedText
                                    :text="
                                        question.question ||
                                        '(No question text)'
                                    "
                                />
                            </p>

                            <span
                                class="shrink-0 text-xs text-muted-foreground"
                            >
                                {{ question.points }}
                                pt{{ Number(question.points) === 1 ? '' : 's' }}
                            </span>
                        </div>

                        <!-- Student Answer Status -->

                        <div
                            v-if="!hasStudentAnswer(question)"
                            class="rounded-lg border border-dashed px-3 py-2 text-xs text-muted-foreground"
                        >
                            No recorded student answer.
                        </div>

                        <!-- Choices -->

                        <div v-if="question.choices.length" class="space-y-1">
                            <div
                                v-for="choice in question.choices"
                                :key="choice.id"
                                class="flex items-center gap-2 rounded-lg border px-3 py-2 text-sm"
                                :class="{
                                    'border-green-200 bg-green-50 text-green-900 dark:border-green-800 dark:bg-green-950 dark:text-green-100':
                                        choice.is_correct,

                                    'border-red-200 bg-red-50 text-red-900 dark:border-red-800 dark:bg-red-950 dark:text-red-100':
                                        isIncorrectStudentChoice(choice),

                                    'border-slate-200 text-slate-900 dark:border-slate-700 dark:text-slate-100':
                                        !choice.is_correct &&
                                        !choice.is_selected,
                                }"
                            >
                                <!-- Student Selection Indicator -->

                                <span class="w-4 shrink-0 font-mono text-xs">
                                    {{ isStudentChoice(choice) ? '►' : '' }}
                                </span>

                                <!-- Choice Text -->

                                <span class="flex-1">
                                    <FormattedText :text="choice.choice_text" />
                                </span>

                                <!-- Correct Label -->

                                <span
                                    v-if="choice.is_correct"
                                    class="text-xs font-medium text-green-600 dark:text-green-400"
                                >
                                    Correct
                                </span>

                                <!-- Student Answer Label -->

                                <span
                                    v-if="choice.is_selected"
                                    class="text-xs font-medium"
                                    :class="
                                        choice.is_correct
                                            ? 'text-green-600 dark:text-green-400'
                                            : 'text-red-600 dark:text-red-400'
                                    "
                                >
                                    Student Answer
                                </span>
                            </div>
                        </div>

                        <!-- No Choices -->

                        <div
                            v-else
                            class="rounded-lg border border-dashed px-3 py-2 text-xs text-muted-foreground"
                        >
                            No choices found for this question.
                        </div>
                    </div>
                </div>

                <!-- ==================================================== -->
                <!-- Mixed -->
                <!-- ==================================================== -->

                <div
                    v-else-if="submission.assignment?.type === 'mixed'"
                    class="space-y-4"
                >
                    <MixedGradingQuestion
                        v-for="(question, index) in mixedQuestions"
                        :key="question.id"
                        v-model="mixedEntries[question.id]"
                        :question="question"
                        :number="index + 1"
                        :score-error="questionError(index, 'score')"
                        :feedback-error="questionError(index, 'feedback')"
                    />
                </div>

                <!-- ==================================================== -->
                <!-- Unknown Assignment Type -->
                <!-- ==================================================== -->

                <div
                    v-else
                    class="rounded-xl border p-6 text-center text-sm text-muted-foreground"
                >
                    Unsupported assignment type.
                </div>
            </section>

            <!-- ======================================================== -->
            <!-- Right: AI + Faculty -->
            <!-- ======================================================== -->

            <aside
                class="min-w-0 space-y-4 lg:sticky lg:top-4"
                aria-label="Grading"
            >
                <AiGradingPanel
                    v-if="
                        submission.assignment &&
                        (submission.assignment.type === 'essay' ||
                            submission.assignment.type === 'code') &&
                        !submission.grade &&
                        submission.status !== 'approved'
                    "
                    :assignment-id="submission.assignment.id"
                    :submission-id="submission.id"
                    mode="individual"
                    @changed="loadSubmission"
                />

                <!-- ==================================================== -->
                <!-- AI Feedback -->
                <!-- ==================================================== -->

                <div
                    v-if="submission.ai_feedback"
                    class="space-y-4 rounded-xl border p-4"
                >
                    <!-- Header -->

                    <div class="flex items-center gap-2">
                        <Bot class="h-4 w-4 text-blue-500" />

                        <span class="text-sm font-semibold">
                            AI Assessment
                        </span>

                        <Badge variant="outline" class="ml-auto text-xs">
                            Score:
                            {{ submission.ai_feedback.score }}
                            /
                            {{ submission.assignment?.max_score }}
                        </Badge>
                    </div>

                    <!-- AI Scores -->

                    <div
                        v-if="
                            submission.ai_feedback.feedback &&
                            submission.assignment?.type === 'code'
                        "
                        class="grid grid-cols-2 gap-2"
                    >
                        <!-- Correctness -->

                        <div class="rounded-lg border bg-muted/30 p-3">
                            <p class="text-xs text-muted-foreground">
                                Correctness
                            </p>

                            <p class="mt-1 text-lg font-semibold">
                                {{
                                    submission.ai_feedback.feedback.correctness
                                }}%
                            </p>
                        </div>

                        <!-- Code Quality -->

                        <div class="rounded-lg border bg-muted/30 p-3">
                            <p class="text-xs text-muted-foreground">
                                Code Quality
                            </p>

                            <p class="mt-1 text-lg font-semibold">
                                {{
                                    submission.ai_feedback.feedback
                                        .code_quality
                                }}%
                            </p>
                        </div>

                        <!-- Logic Quality -->

                        <div class="rounded-lg border bg-muted/30 p-3">
                            <p class="text-xs text-muted-foreground">
                                Logic Quality
                            </p>

                            <p class="mt-1 text-lg font-semibold">
                                {{
                                    submission.ai_feedback.feedback
                                        .logic_quality
                                }}%
                            </p>
                        </div>

                        <!-- Overall Score -->

                        <div class="rounded-lg border bg-muted/30 p-3">
                            <p class="text-xs text-muted-foreground">
                                Overall Score
                            </p>

                            <p class="mt-1 text-lg font-semibold">
                                {{ submission.ai_feedback.feedback.score }}%
                            </p>
                        </div>
                    </div>

                    <!-- Overall Comment -->

                    <div
                        v-if="submission.ai_feedback.feedback?.overall_comment"
                        class="rounded-lg bg-muted/50 p-3"
                    >
                        <p
                            class="mb-1 text-xs font-medium text-muted-foreground"
                        >
                            Overall Feedback
                        </p>

                        <p class="text-sm leading-relaxed">
                            {{
                                submission.ai_feedback.feedback.overall_comment
                            }}
                        </p>
                    </div>

                    <!-- Inline Comments -->

                    <div
                        v-if="
                            submission.ai_feedback.feedback?.inline_comments
                                ?.length
                        "
                        class="space-y-2"
                    >
                        <p class="text-xs font-medium text-muted-foreground">
                            Inline Comments
                        </p>

                        <div
                            v-for="(comment, index) in submission.ai_feedback
                                .feedback.inline_comments"
                            :key="index"
                            class="rounded-lg border bg-muted/30 px-3 py-2 text-sm leading-relaxed"
                        >
                            <div class="flex items-start gap-3">
                                <Badge variant="outline" class="shrink-0">
                                    Line {{ comment.line }}
                                </Badge>

                                <p class="text-sm leading-relaxed">
                                    {{ comment.comment }}
                                </p>
                            </div>
                        </div>
                    </div>

                    <!-- No Inline Comments -->

                    <div
                        v-else-if="
                            submission.ai_feedback.feedback &&
                            submission.ai_feedback.feedback.inline_comments
                                ?.length === 0
                        "
                        class="text-xs text-muted-foreground"
                    >
                        No inline comments were provided.
                    </div>

                    <!-- No Feedback Content -->

                    <p
                        v-if="!submission.ai_feedback.feedback"
                        class="text-sm text-muted-foreground"
                    >
                        No AI feedback was provided.
                    </p>
                </div>

                <!-- ==================================================== -->
                <!-- AI Grading in Progress -->
                <!-- ==================================================== -->

                <div
                    v-else-if="submission.status === 'grading'"
                    class="rounded-xl border p-6 text-center text-sm text-muted-foreground"
                >
                    AI grading in progress…
                </div>

                <!-- ==================================================== -->
                <!-- Faculty Approval -->
                <!-- ==================================================== -->

                <div class="space-y-4 rounded-xl border p-4">
                    <div class="flex items-center gap-2">
                        <User class="h-4 w-4" />

                        <span class="text-sm font-semibold">
                            Faculty Decision
                        </span>

                        <Badge
                            v-if="submission.status === 'approved'"
                            variant="default"
                            class="ml-auto"
                        >
                            Approved
                        </Badge>
                    </div>

                    <!-- Existing Grade Information -->

                    <div
                        v-if="submission.grade"
                        class="rounded-lg bg-muted/50 p-3"
                    >
                        <div class="flex items-center justify-between text-sm">
                            <span class="text-muted-foreground">
                                Current Grade
                            </span>

                            <span class="font-semibold">
                                {{ submission.grade.raw_score }}
                                /
                                {{ submission.grade.max_score }}
                            </span>
                        </div>

                        <div
                            v-if="submission.grade.percentage !== null"
                            class="mt-1 flex items-center justify-between text-xs"
                        >
                            <span class="text-muted-foreground">
                                Percentage
                            </span>

                            <span> {{ submission.grade.percentage }}% </span>
                        </div>
                    </div>

                    <!-- Score (mixed: computed from question scores) -->

                    <div v-if="isMixed" class="grid gap-1.5">
                        <p class="text-sm font-medium">Total score</p>
                        <p
                            class="text-2xl font-semibold tabular-nums"
                            aria-live="polite"
                        >
                            {{ Math.round(mixedTotal * 100) / 100 }}
                            <span
                                class="text-base font-normal text-muted-foreground"
                            >
                                / {{ submission.assignment?.max_score }}
                            </span>
                        </p>
                        <p
                            v-if="ungradedEssays > 0"
                            class="text-xs text-amber-700 dark:text-amber-400"
                        >
                            Score {{ ungradedEssays }} essay question{{
                                ungradedEssays === 1 ? '' : 's'
                            }}
                            before saving.
                        </p>
                        <p v-else class="text-xs text-muted-foreground">
                            Automatic scores, with your essay scores and
                            changes.
                        </p>
                        <InputError
                            :message="
                                (errors as Record<string, string>).questions
                            "
                        />
                    </div>

                    <div v-else class="grid gap-1.5">
                        <Label for="raw_score">
                            Final Score (max
                            {{ submission.assignment?.max_score }})
                        </Label>

                        <Input
                            id="raw_score"
                            v-model.number="rawScore"
                            type="number"
                            :min="0"
                            :max="submission.assignment?.max_score"
                            step="0.5"
                            required
                        />

                        <InputError :message="errors.raw_score" />
                    </div>

                    <!-- Remarks -->

                    <div class="grid gap-1.5">
                        <Label for="remarks">
                            Remarks

                            <span class="text-muted-foreground">
                                (optional)
                            </span>
                        </Label>

                        <Textarea
                            id="remarks"
                            v-model="remarks"
                            rows="3"
                            :aria-invalid="errors.remarks ? true : undefined"
                            class="min-h-[70px]"
                            placeholder="Additional comments for the student..."
                        />

                        <InputError :message="errors.remarks" />
                    </div>

                    <!-- Approve / Update -->

                    <p
                        v-if="submission.in_progress"
                        class="rounded-md bg-muted/50 px-3 py-2 text-sm text-muted-foreground"
                    >
                        This attempt is still in progress. You can grade it
                        after the student submits or the time runs out.
                    </p>

                    <p
                        v-else-if="submission.grade?.is_released"
                        class="text-xs text-muted-foreground"
                    >
                        Saving a new grade hides it from the student until you
                        release grades again.
                    </p>

                    <InputError :message="firstError('submission')" />

                    <Button
                        type="button"
                        class="w-full"
                        :disabled="processing || submission.in_progress"
                        @click="approve"
                    >
                        <CheckCircle2
                            class="mr-2 h-4 w-4"
                            :class="{
                                'animate-pulse': processing,
                            }"
                        />

                        {{
                            processing
                                ? 'Saving...'
                                : submission.status === 'approved'
                                  ? 'Update Grade'
                                  : 'Approve & Save Grade'
                        }}
                    </Button>
                </div>
            </aside>
        </div>
    </div>
</template>
