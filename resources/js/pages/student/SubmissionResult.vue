<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import axios from 'axios';
import { ArrowLeft, Loader2 } from 'lucide-vue-next';
import { ref } from 'vue';

import StatusPill from '@/components/assignments/StatusPill.vue';
import LobbyLeaderboard from '@/components/LobbyLeaderboard.vue';
import type { LeaderboardRow } from '@/components/LobbyLeaderboard.vue';
import SubmissionQuestionReview from '@/components/student/SubmissionQuestionReview.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useFocusMode } from '@/composables/useFocusMode';
import {
    assignmentTypeLabel,
    formatDateTime,
    studentSubmissionStatus,
} from '@/lib/assignmentDisplay';
import { closedReasonText } from '@/lib/closedReason';
import { showApiError, showApiToast } from '@/lib/flashToast';

/*
|--------------------------------------------------------------------------
| Types
|--------------------------------------------------------------------------
*/

type Choice = {
    id: string;
    choice_text: string;
    is_correct: boolean | null;
    is_selected: boolean;
};

type Question = {
    id: string;
    question: string;
    points: number;
    selected_choice_id: string | null;
    choices: Choice[];
};

type AiFeedbackData = {
    score: number;
    correctness?: number | null;
    code_quality?: number | null;
    logic_quality?: number | null;
    inline_comments?: string[];
    overall_comment?: string | null;
};

type AiFeedback = {
    id?: string;
    score: number;
    feedback: AiFeedbackData | null;
};

// Score fields are null until the grade is released.
type Grade = {
    id?: string;
    raw_score: number | null;
    max_score: number;
    percentage: number | null;
    remarks: string | null;
    is_released: boolean;
};

type Assignment = {
    id: string;
    title: string;
    type: string;
    max_score: number;
    section: {
        id: string;
        name: string;
        subject: {
            id?: string;
            code: string;
            name?: string;
        };
    };
};

type Submission = {
    id: string;
    status: string;
    content: string | null;

    /*
     * Backend may return [] for non-MCQ submissions
     * and an object for MCQ submissions.
     */
    answers: Record<string, string | null> | unknown[] | null;

    submitted_at: string;

    started_at?: string | null;
    expires_at?: string | null;

    student?: {
        id: string;
        student_no: string;
        first_name: string;
        last_name: string;
    };

    questions: Question[];

    ai_feedback: AiFeedback | null;

    grade: Grade | null;

    assignment: Assignment;
};

/*
|--------------------------------------------------------------------------
| Props
|--------------------------------------------------------------------------
*/

const props = defineProps<{
    submission: Submission;
    answersReleased: boolean;
    leaderboard?: LeaderboardRow[];
    closedReason?: string | null;
    retake?: {
        status: 'pending' | 'declined' | 'reopened' | null;
        reopened: boolean;
        canRequest: boolean;
    };
}>();

const retakeReason = ref('');
const askingRetake = ref(false);

async function requestRetake() {
    askingRetake.value = true;

    try {
        showApiToast(
            await axios.post(
                `/submissions/${props.submission.id}/retake-request`,
                { reason: retakeReason.value.trim() },
            ),
        );
        router.reload();
    } catch (error) {
        showApiError(error);
    } finally {
        askingRetake.value = false;
    }
}

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'My classes',
                href: '/my-sections',
            },
            {
                title: 'Submission result',
                href: '#',
            },
        ],
    },
});

/*
|--------------------------------------------------------------------------
| Assignment Type
|--------------------------------------------------------------------------
*/

// Question-based results (legacy MCQ and mixed) share the review view.
const isMcq =
    props.submission.assignment.type === 'mcq' ||
    props.submission.assignment.type === 'mixed';

const isAiGraded =
    props.submission.assignment.type === 'essay' ||
    props.submission.assignment.type === 'code';

useFocusMode(ref(true));

const released = Boolean(props.submission.grade?.is_released);

const status = studentSubmissionStatus(props.submission.status, released);

/*
|--------------------------------------------------------------------------
| AI Feedback
|--------------------------------------------------------------------------
*/

const aiFeedback = props.submission.ai_feedback?.feedback ?? null;

const aiScore = props.submission.ai_feedback?.score ?? null;

/*
|--------------------------------------------------------------------------
| Displayed Grade
|--------------------------------------------------------------------------
| A released grade wins. Before release, essay/code show the AI score
| (clearly labelled as provisional); everything else shows no score.
*/

function getDisplayedPercentage(): number | null {
    if (props.submission.grade?.is_released) {
        return props.submission.grade.percentage;
    }

    // The AI score is in points, not percent.
    const maxScore = props.submission.assignment.max_score;

    if (isAiGraded && aiScore !== null && maxScore > 0) {
        return (aiScore / maxScore) * 100;
    }

    return null;
}

function getDisplayedRawScore(): number | null {
    if (props.submission.grade?.is_released) {
        return props.submission.grade.raw_score;
    }

    if (isAiGraded && aiScore !== null) {
        return aiScore;
    }

    return null;
}

function getDisplayedMaxScore(): number {
    if (props.submission.grade?.is_released) {
        return props.submission.grade.max_score;
    }

    return props.submission.assignment.max_score;
}

function hasDisplayedGrade(): boolean {
    return getDisplayedRawScore() !== null;
}

const isProvisional = !released && isAiGraded && aiScore !== null;

function formatPercentage(value: number | null): string {
    if (value === null) {
        return '—';
    }

    return Number.isInteger(value) ? `${value}%` : `${value.toFixed(1)}%`;
}

const pendingMessage =
    props.submission.status === 'grading'
        ? 'Your work is being graded. Check back later.'
        : 'Your instructor has not released this grade yet.';

const codeMetrics = [
    { label: 'Correctness', value: aiFeedback?.correctness },
    { label: 'Logic', value: aiFeedback?.logic_quality },
    { label: 'Code quality', value: aiFeedback?.code_quality },
];
</script>

<template>
    <Head :title="`Result — ${submission.assignment.title}`" />

    <div class="dark exam-stage flex min-h-dvh w-full flex-col">
        <div
            class="mx-auto flex w-full max-w-screen-2xl flex-col gap-6 p-3 sm:p-5"
        >
            <!-- Header -->
            <div class="flex min-w-0 items-start gap-3">
                <Button
                    variant="outline"
                    size="icon"
                    as-child
                    class="size-9 shrink-0"
                >
                    <Link
                        :href="`/my-sections/${submission.assignment.section.id}/assignments`"
                    >
                        <ArrowLeft class="size-4" />
                        <span class="sr-only">Back to assignments</span>
                    </Link>
                </Button>

                <div class="min-w-0 flex-1">
                    <h1 class="text-base font-semibold break-words sm:text-lg">
                        {{ submission.assignment.title }}
                    </h1>
                    <p class="text-sm break-words text-muted-foreground">
                        {{ submission.assignment.section.subject.code }},
                        {{ submission.assignment.section.name }},
                        {{ assignmentTypeLabel(submission.assignment.type) }}
                    </p>
                </div>
            </div>

            <!-- Result summary -->
            <section
                class="flex flex-col items-center text-center"
                aria-labelledby="result-heading"
            >
                <StatusPill
                    :tone="status.tone"
                    class="relative z-10 -mb-3 text-sm"
                >
                    <Loader2
                        v-if="submission.status === 'grading'"
                        class="animate-spin"
                        aria-hidden="true"
                    />
                    {{ status.label }}
                </StatusPill>

                <div
                    class="w-full rounded-2xl bg-background/70 px-5 pt-7 pb-6 sm:px-8"
                >
                    <h2
                        id="result-heading"
                        class="text-sm font-medium text-muted-foreground"
                    >
                        {{
                            isProvisional
                                ? 'Provisional AI score'
                                : 'Your grade'
                        }}
                    </h2>

                    <p
                        v-if="hasDisplayedGrade()"
                        class="mt-1 flex animate-score flex-wrap items-baseline justify-center gap-x-2"
                    >
                        <span
                            class="text-6xl font-bold text-primary tabular-nums sm:text-7xl"
                        >
                            {{ getDisplayedRawScore() }}
                        </span>
                        <span
                            class="text-2xl text-muted-foreground tabular-nums"
                        >
                            / {{ getDisplayedMaxScore() }}
                        </span>
                        <span
                            v-if="getDisplayedPercentage() !== null"
                            class="text-base text-muted-foreground tabular-nums"
                        >
                            ({{ formatPercentage(getDisplayedPercentage()) }})
                        </span>
                    </p>

                    <p v-else class="mt-2 text-lg font-semibold">
                        {{ pendingMessage }}
                    </p>

                    <p class="mt-2 text-sm text-muted-foreground">
                        Submitted
                        {{ formatDateTime(submission.submitted_at) }}
                    </p>

                    <div
                        v-if="submission.grade?.remarks && released"
                        class="mx-auto mt-4 max-w-2xl border-t pt-4"
                    >
                        <h3 class="text-sm font-medium">Instructor remarks</h3>
                        <p
                            class="mt-1 text-sm leading-relaxed break-words whitespace-pre-line"
                        >
                            {{ submission.grade.remarks }}
                        </p>
                    </div>

                    <p
                        v-if="isProvisional"
                        class="mx-auto mt-4 max-w-2xl border-t pt-4 text-sm text-muted-foreground"
                    >
                        This score comes from automatic AI grading and may
                        change. Your final grade appears here once your
                        instructor releases it.
                    </p>
                </div>
            </section>

            <section
                v-if="
                    closedReasonText(closedReason) ||
                    retake?.status ||
                    retake?.canRequest
                "
                class="mx-auto w-full max-w-xl space-y-3 rounded-2xl border bg-card p-4 text-sm"
                aria-label="Retake"
            >
                <p v-if="closedReasonText(closedReason)">
                    {{ closedReasonText(closedReason) }}
                </p>

                <template v-if="retake?.reopened">
                    <p>Your teacher reopened this attempt.</p>
                    <Button as-child>
                        <Link
                            :href="`/assignments/${submission.assignment.id}/submit`"
                        >
                            Continue
                        </Link>
                    </Button>
                </template>
                <p v-else-if="retake?.status === 'pending'" role="status">
                    Your retake request is waiting for your teacher.
                </p>
                <p v-else-if="retake?.status === 'declined'" role="status">
                    Your teacher declined the retake request.
                </p>
                <form
                    v-else-if="retake?.canRequest"
                    class="space-y-2"
                    @submit.prevent="requestRetake"
                >
                    <Label for="retake-reason">
                        Submitted by mistake? Tell your teacher what happened.
                    </Label>
                    <div class="flex gap-2">
                        <Input
                            id="retake-reason"
                            v-model="retakeReason"
                            minlength="3"
                            maxlength="200"
                            required
                        />
                        <Button type="submit" :disabled="askingRetake">
                            Request retake
                        </Button>
                    </div>
                </form>
            </section>

            <LobbyLeaderboard
                v-if="leaderboard?.length"
                :rows="leaderboard"
                class="mx-auto w-full max-w-3xl [--stagger-from:300ms]"
            />

            <!-- AI feedback (essay / code) -->
            <section
                v-if="isAiGraded && submission.ai_feedback"
                class="mx-auto w-full max-w-3xl space-y-4 rounded-xl border bg-card p-4 sm:p-6"
                aria-labelledby="feedback-heading"
            >
                <h2 id="feedback-heading" class="text-base font-semibold">
                    Feedback
                </h2>

                <p
                    v-if="aiFeedback?.overall_comment"
                    class="text-sm leading-relaxed break-words"
                >
                    {{ aiFeedback.overall_comment }}
                </p>

                <dl
                    v-if="submission.assignment.type === 'code'"
                    class="grid grid-cols-3 divide-x rounded-lg border text-center"
                >
                    <div
                        v-for="metric in codeMetrics"
                        :key="metric.label"
                        class="flex flex-col-reverse p-3"
                    >
                        <dt class="text-xs text-muted-foreground">
                            {{ metric.label }}
                        </dt>
                        <dd class="text-lg font-semibold tabular-nums">
                            {{ metric.value ?? '—' }}
                        </dd>
                    </div>
                </dl>

                <div
                    v-if="aiFeedback?.inline_comments?.length"
                    class="space-y-2"
                >
                    <h3 class="text-sm font-medium">Comments</h3>
                    <ul class="space-y-2">
                        <li
                            v-for="(
                                comment, index
                            ) in aiFeedback.inline_comments"
                            :key="index"
                            class="rounded-lg bg-muted/40 px-3 py-2 text-sm leading-relaxed break-words"
                        >
                            {{ comment }}
                        </li>
                    </ul>
                </div>

                <p
                    v-if="
                        !aiFeedback?.overall_comment &&
                        !aiFeedback?.inline_comments?.length &&
                        submission.assignment.type !== 'code'
                    "
                    class="text-sm text-muted-foreground"
                >
                    No written feedback was provided.
                </p>
            </section>

            <!-- Answers (MCQ / mixed) -->
            <section
                v-if="isMcq && submission.questions?.length"
                class="min-w-0 space-y-3"
                aria-labelledby="answers-heading"
            >
                <div>
                    <h2 id="answers-heading" class="text-base font-semibold">
                        Your answers
                    </h2>
                    <p class="mt-1 text-sm text-muted-foreground">
                        {{
                            answersReleased
                                ? 'Correct answers are shown.'
                                : 'The answer key has not been released yet, so only your answers are shown.'
                        }}
                    </p>
                </div>

                <SubmissionQuestionReview
                    :questions="submission.questions"
                    :answers-released="answersReleased"
                />
            </section>

            <p
                v-else-if="isMcq"
                class="rounded-xl border bg-card p-4 text-sm text-muted-foreground"
            >
                No question details are available for this submission.
            </p>

            <!-- Essay / code content -->
            <section
                v-if="!isMcq && submission.content"
                class="mx-auto w-full max-w-3xl min-w-0 space-y-2"
                aria-labelledby="work-heading"
            >
                <h2 id="work-heading" class="text-base font-semibold">
                    Your submission
                </h2>

                <div
                    v-if="submission.assignment.type === 'code'"
                    class="min-w-0 overflow-hidden rounded-xl border bg-zinc-950 p-3 sm:p-4"
                >
                    <pre
                        class="max-w-full overflow-x-auto font-mono text-xs leading-relaxed break-words whitespace-pre-wrap text-zinc-100 sm:text-sm"
                        >{{ submission.content }}</pre
                    >
                </div>

                <div
                    v-else
                    class="min-w-0 rounded-xl border bg-card p-4 text-sm leading-7 sm:p-6"
                >
                    <p class="break-words whitespace-pre-wrap">
                        {{ submission.content }}
                    </p>
                </div>
            </section>
        </div>
    </div>
</template>
