<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import axios from 'axios';
import {
    BarChart2,
    CheckCircle2,
    Clock,
    Edit,
    Loader2,
    Search,
    Users,
} from 'lucide-vue-next';
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';

import AiGradingPanel from '@/components/AiGradingPanel.vue';
import AssignmentQuestionReview from '@/components/assignments/AssignmentQuestionReview.vue';
import CategoryBadge from '@/components/assignments/CategoryBadge.vue';
import StatusPill from '@/components/assignments/StatusPill.vue';
import BaseTable from '@/components/BaseTable.vue';
import EmptyState from '@/components/EmptyState.vue';
import SectionBackLink from '@/components/SectionBackLink.vue';

import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';

import { confirmAction } from '@/composables/useConfirmDialog';
import {
    dueInfo,
    formatDateTime,
    submissionStatus,
} from '@/lib/assignmentDisplay';
import { toggleEligibleSelection } from '@/lib/bulkSelection';
import { closedReasonText } from '@/lib/closedReason';
import { showApiError, showApiToast, showApiWarning } from '@/lib/flashToast';
import { sanitizeRichText } from '@/lib/richText';

/*
|--------------------------------------------------------------------------
| Types
|--------------------------------------------------------------------------
*/

type Choice = {
    id?: string;
    choice_text: string;
    is_correct: boolean;
    order?: number;
};

type Question = {
    id?: string;
    question: string;
    points: number;
    order?: number;
    choices: Choice[];
};

type Module = {
    id: string;
    title: string;
};

type GradingComponent = {
    id: string;
    name: string;
    period: string | null;
    weight_percentage: number;
};

type Section = {
    id: string;
    name: string;
    schedule?: string | null;
    subject: {
        id?: string;
        code: string;
        name: string;
    } | null;
    semester: {
        id?: string;
        name: string;
        school_year: string;
    } | null;
};

type Assignment = {
    id: string;
    title: string;
    instructions: string;
    type: string;
    period: string | null;
    category: string | null;

    component_id: string | null;

    grading_component: GradingComponent | null;

    due_date: string | null;
    max_score: number;
    passing_score: number | null;
    is_published: boolean;

    rubric: string | null;
    language: string | null;
    answer_release_at: string | null;

    module: Module | null;
    duration_minutes: number | null;
    proctoring_enabled: boolean;

    submissions_count?: number;

    questions: Question[];

    section: Section | null;
};

type Grade = {
    raw_score: number;
    max_score: number;
    is_released: boolean;
};

type AiFeedback = {
    score: number;
};

type ProctoringEvent = {
    id: string;
    event_type: string;
    metadata: Record<string, string | number | boolean> | null;
    created_at: string;
};

type Student = {
    id: string;
    student_no: string;
    first_name: string;
    last_name: string;
};

type Submission = {
    id: string;
    status: string;
    /** Started, not submitted yet. */
    in_progress: boolean;
    submitted_at: string | null;

    student: Student;

    grade: Grade | null;

    ai_feedback: AiFeedback | null;

    retake_request: string | null;
    closed_reason: string | null;

    proctoring_events: ProctoringEvent[];

    proctoring_events_count: number;

    proctoring_alerts_count: number;
};

type Pagination = {
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
    has_more_pages: boolean;
};

type SubmissionsResponse = {
    success: boolean;
    message: string;
    data: Submission[];
    pagination: Pagination;
    status_counts?: Record<string, number>;
};

type BulkPreview = {
    eligible: number;
    already_approved: number;
    requires_individual_review: number;
    eligible_ids?: string[];
};

/*
|--------------------------------------------------------------------------
| Props
|--------------------------------------------------------------------------
*/

const props = defineProps<{
    assignment: Assignment;
    plagiarismRan: boolean;
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Sections',
                href: '/sections',
            },
            {
                title: 'Assignments',
                href: '#',
            },
            {
                title: 'View Assignment',
                href: '#',
            },
        ],
    },
});

/*
|--------------------------------------------------------------------------
| Assignment Helpers
|--------------------------------------------------------------------------
*/

function formatDate(value: string | null): string {
    if (!value) {
        return 'Not set';
    }

    return new Date(value).toLocaleString();
}

function typeLabel(type: string): string {
    return (
        (
            {
                essay: 'Essay',
                mcq: 'Multiple Choice',
                code: 'Code Assignment',
                mixed: 'Mixed Assessment',
            } as Record<string, string>
        )[type] ?? type
    );
}

function periodLabel(period: string | null): string {
    if (!period) {
        return 'None';
    }

    return (
        (
            {
                midterm: 'Midterm',
                finals: 'Finals',
            } as Record<string, string>
        )[period] ?? period
    );
}

function moduleTitle(): string {
    return props.assignment.module?.title ?? 'None';
}

function componentName(): string {
    const component = props.assignment.grading_component;

    if (!component) {
        return 'None';
    }

    return `${component.name} (${component.weight_percentage}%)`;
}

/*
|--------------------------------------------------------------------------
| Submissions State
|--------------------------------------------------------------------------
*/

const submissions = ref<Submission[]>([]);

const pagination = ref<Pagination | null>(null);

const search = ref('');

const loading = ref(false);

const error = ref<string | null>(null);

const processingRelease = ref(false);

const selectedSubmissionIds = ref<string[]>([]);

const bulkDialogOpen = ref(false);

const bulkPreviewLoading = ref(false);

const bulkApplying = ref(false);

const selectionProcessing = ref(false);

const bulkMode = ref<'selected' | 'all'>('selected');

const bulkPreview = ref<BulkPreview | null>(null);

const expandedSubmissionId = ref<string | null>(null);

const instructionsContent = ref<HTMLElement | null>(null);

const instructionsExpanded = ref(false);

const instructionsOverflow = ref(false);

const instructionsPreviewHeight = ref(168);

let instructionsResizeObserver: ResizeObserver | undefined;

function measureInstructions() {
    const element = instructionsContent.value;

    if (!element) {
        return;
    }

    const lineHeight = Number.parseFloat(getComputedStyle(element).lineHeight);
    instructionsPreviewHeight.value = Number.isFinite(lineHeight)
        ? Math.ceil(lineHeight * 6)
        : 168;
    instructionsOverflow.value =
        element.scrollHeight > instructionsPreviewHeight.value + 1;
}

/*
|--------------------------------------------------------------------------
| Table Columns
|--------------------------------------------------------------------------
*/

const allColumns = [
    {
        key: 'select',
        label: 'Select',
        class: 'w-16 text-center',
    },
    {
        key: 'student',
        label: 'Student',
    },
    {
        key: 'submitted_at',
        label: 'Submitted',
        class: 'hidden whitespace-nowrap lg:table-cell',
    },
    {
        key: 'status',
        label: 'Status',
        class: 'text-center',
    },
    {
        key: 'ai_score',
        label: 'AI Score',
        class: 'text-center',
    },
    {
        key: 'final_score',
        label: 'Final Score',
        class: 'text-center',
    },
    {
        key: 'proctoring_alerts',
        label: 'Exam Alerts',
        class: 'text-center',
    },
    {
        key: 'actions',
        label: 'Actions',
        class: 'text-right',
        headerClass: 'text-right',
    },
];

const isQuestionBased = computed(
    () => props.assignment.type === 'mcq' || props.assignment.type === 'mixed',
);

const usesAi = computed(
    () => props.assignment.type === 'essay' || props.assignment.type === 'code',
);

const isMonitored = computed(
    () =>
        props.assignment.category === 'exam' ||
        Boolean(props.assignment.proctoring_enabled),
);

// Columns that never carry data for this assignment are left out.
const columns = computed(() =>
    allColumns.filter(
        (column) =>
            (column.key !== 'ai_score' || usesAi.value) &&
            (column.key !== 'proctoring_alerts' || isMonitored.value),
    ),
);

const activeTab = ref('submissions');

/** Unfiltered counts per status for the whole assignment. */
const statusCounts = ref<Record<string, number>>({});

const totalSubmissions = computed(() =>
    Object.values(statusCounts.value).reduce(
        (sum, count) => sum + Number(count),
        0,
    ),
);

const due = computed(() => dueInfo(props.assignment.due_date));

const needsReviewCount = computed(
    () => (statusCounts.value.pending ?? 0) + (statusCounts.value.grading ?? 0),
);

function selectedRowClass(row: { id: string }): string | undefined {
    return selectedSubmissionIds.value.includes(row.id)
        ? 'bg-primary/5'
        : undefined;
}

// Search term behind the rows on screen (drives the empty state).
const appliedSearch = ref('');

/*
|--------------------------------------------------------------------------
| Load Submissions
|--------------------------------------------------------------------------
*/

async function loadSubmissions(page = 1, perPage?: number) {
    loading.value = true;

    error.value = null;

    try {
        const response = await axios.get<SubmissionsResponse>(
            `/assignments/${props.assignment.id}/submissions/data`,
            {
                params: {
                    page,

                    per_page: perPage ?? pagination.value?.per_page ?? 20,

                    search: search.value || undefined,
                },
            },
        );

        if (response.data.success) {
            submissions.value = response.data.data;
            appliedSearch.value = search.value;

            pagination.value = response.data.pagination;

            if (response.data.status_counts) {
                const counts = response.data.status_counts;
                statusCounts.value = counts;
                gradedCount.value =
                    (counts.graded ?? 0) + (counts.approved ?? 0);
                approvedCount.value = counts.approved ?? 0;
            } else {
                updateCounts();
            }
        } else {
            error.value =
                response.data.message || 'Failed to load submissions.';
        }
    } catch (err: any) {
        console.error('LOAD SUBMISSIONS ERROR:', err);

        error.value =
            err.response?.data?.message ||
            'Failed to load submissions. Please try again.';
    } finally {
        loading.value = false;
    }
}

/*
|--------------------------------------------------------------------------
| Search
|--------------------------------------------------------------------------
*/

function applyFilters() {
    loadSubmissions(1);
}

/*
|--------------------------------------------------------------------------
| Pagination
|--------------------------------------------------------------------------
*/

function changePage(page: number) {
    if (!pagination.value) {
        return;
    }

    if (
        page < 1 ||
        page > pagination.value.last_page ||
        page === pagination.value.current_page
    ) {
        return;
    }

    loadSubmissions(page);
}

function changePerPage(perPage: number) {
    loadSubmissions(1, perPage);
}

/*
|--------------------------------------------------------------------------
| Release Grades
|--------------------------------------------------------------------------
*/

async function releaseAll() {
    if (
        !(await confirmAction({
            title: 'Release grades',
            message: 'Release all grades to students?',
            confirmText: 'Release',
            initialFocus: 'cancel',
        }))
    ) {
        return;
    }

    processingRelease.value = true;

    try {
        const response = await axios.post('/grades/release', {
            assignment_id: props.assignment.id,
        });

        showApiToast(response);

        await loadSubmissions(pagination.value?.current_page ?? 1);
    } catch (error) {
        console.error('RELEASE GRADES ERROR:', error);

        showApiError(error);
    } finally {
        processingRelease.value = false;
    }
}

/*
|--------------------------------------------------------------------------
| Retake requests
|--------------------------------------------------------------------------
*/

function rowStatus(row: Submission) {
    return row.in_progress
        ? { label: 'In progress', tone: 'warning' as const }
        : submissionStatus(row.status);
}

/** Minutes to give back by student; empty means the time that was left. */
const retakeMinutes = ref<Record<string, number | string>>({});

async function answerRetake(row: Submission, approve: boolean) {
    const name = `${row.student.first_name} ${row.student.last_name}`;
    const minutes = retakeMinutes.value[row.student.id] || null;

    if (
        !(await confirmAction({
            title: approve ? 'Approve the retake?' : 'Decline this request?',
            message: approve
                ? `${name} keeps their answers and, on a timed exam, gets ${minutes ? `${minutes} minute(s)` : 'back the time they had left (at least 5 minutes)'}, counted from when they return. The score is removed until they submit again.`
                : `${name} cannot ask again for this attempt.`,
            confirmText: approve ? 'Approve' : 'Decline',
            initialFocus: 'cancel',
        }))
    ) {
        return;
    }

    try {
        showApiToast(
            await axios.post(
                `/submissions/${row.id}/${approve ? 'reopen' : 'retake-decline'}`,
                approve ? { minutes } : {},
            ),
        );
        delete retakeMinutes.value[row.student.id];
        await loadSubmissions(pagination.value?.current_page ?? 1);
    } catch (error) {
        showApiError(error);
    }
}

/*
|--------------------------------------------------------------------------
| Proctoring
|--------------------------------------------------------------------------
*/

function toggleAlerts(submissionId: string) {
    expandedSubmissionId.value =
        expandedSubmissionId.value === submissionId ? null : submissionId;
}

function eventLabel(eventType: string): string {
    return (
        (
            {
                tab_hidden: 'Left exam tab',
                tab_visible: 'Returned to exam tab',
                window_resized: 'Window resized',
                camera_permission_denied: 'Camera permission denied',
                exam_started: 'Exam started',
                heartbeat: 'Connection heartbeat',
                fullscreen_entered: 'Fullscreen enabled',
                fullscreen_exited: 'Fullscreen exited',
                fullscreen_denied: 'Fullscreen permission denied',
                fullscreen_recovered: 'Returned to fullscreen',
                copy_detected: 'Content copied',
                paste_detected: 'Content pasted',
                cut_detected: 'Content cut',
                context_menu_used: 'Context menu used',
                print_screen_suspected: 'Possible screenshot shortcut detected',
                auto_submitted: 'Submitted automatically',
                retake_requested: 'Retake requested',
                retake_declined: 'Retake declined',
                attempt_reopened: 'Attempt reopened by teacher',
                attempt_resumed: 'Student returned to the reopened attempt',
            } as Record<string, string>
        )[eventType] ?? eventType
    );
}

function eventMetadata(event: ProctoringEvent): string {
    if (event.event_type !== 'window_resized' || !event.metadata) {
        return '';
    }

    return `${event.metadata.width ?? '?'} × ${event.metadata.height ?? '?'}`;
}

/*
|--------------------------------------------------------------------------
| Submission Counts
|--------------------------------------------------------------------------
*/

const approvedCount = ref(0);

const gradedCount = ref(0);

function updateCounts() {
    approvedCount.value = submissions.value.filter(
        (submission) => submission.status === 'approved',
    ).length;

    gradedCount.value = submissions.value.filter((submission) =>
        ['graded', 'approved'].includes(submission.status),
    ).length;
}

async function selectEligibleOnPage() {
    const ids = submissions.value
        .filter((submission) => submission.status !== 'approved')
        .map((submission) => submission.id);

    if (!ids.length) {
        return;
    }

    selectionProcessing.value = true;

    try {
        const response = await axios.post(
            `/assignments/${props.assignment.id}/submissions/bulk-approve`,
            { operation: 'preview', mode: 'selected', submission_ids: ids },
        );
        const eligibleIds = response.data.data.eligible_ids as string[];
        selectedSubmissionIds.value = toggleEligibleSelection(
            selectedSubmissionIds.value,
            eligibleIds,
        );
    } catch (requestError) {
        showApiError(requestError);
    } finally {
        selectionProcessing.value = false;
    }
}

async function setSubmissionSelected(
    id: string,
    checked: boolean | 'indeterminate',
) {
    const selected = new Set(selectedSubmissionIds.value);

    if (checked !== true) {
        selected.delete(id);
        selectedSubmissionIds.value = [...selected];

        return;
    }

    selectionProcessing.value = true;

    try {
        const response = await axios.post(
            `/assignments/${props.assignment.id}/submissions/bulk-approve`,
            { operation: 'preview', mode: 'selected', submission_ids: [id] },
        );
        const eligibleIds = response.data.data.eligible_ids as string[];

        if (!eligibleIds.includes(id)) {
            showApiWarning({
                data: {
                    message: 'This submission requires individual review.',
                },
            });

            return;
        }

        selected.add(id);
        selectedSubmissionIds.value = [...selected];
    } catch (requestError) {
        showApiError(requestError);
    } finally {
        selectionProcessing.value = false;
    }
}

async function openBulkReview(mode: 'selected' | 'all') {
    if (mode === 'selected' && selectedSubmissionIds.value.length === 0) {
        return;
    }

    bulkMode.value = mode;
    bulkPreviewLoading.value = true;

    try {
        const response = await axios.post(
            `/assignments/${props.assignment.id}/submissions/bulk-approve`,
            {
                operation: 'preview',
                mode,
                ...(mode === 'selected'
                    ? { submission_ids: selectedSubmissionIds.value }
                    : {}),
            },
        );
        bulkPreview.value = response.data.data as BulkPreview;

        if (mode === 'selected') {
            selectedSubmissionIds.value = [
                ...(bulkPreview.value.eligible_ids ?? []),
            ];
        }

        bulkDialogOpen.value = true;
    } catch (requestError) {
        showApiError(requestError);
    } finally {
        bulkPreviewLoading.value = false;
    }
}

async function confirmBulkApproval() {
    if (!bulkPreview.value?.eligible || bulkApplying.value) {
        return;
    }

    bulkApplying.value = true;

    try {
        const response = await axios.post(
            `/assignments/${props.assignment.id}/submissions/bulk-approve`,
            {
                operation: 'approve',
                mode: bulkMode.value,
                ...(bulkMode.value === 'selected'
                    ? { submission_ids: selectedSubmissionIds.value }
                    : {}),
            },
        );
        const reasons = response.data.data.reasons as Record<string, number>;
        const reasonSummary = Object.entries(reasons)
            .map(([reason, count]) => `${count}: ${reason}`)
            .join('; ');

        if (reasonSummary) {
            response.data.message = `${response.data.message} ${reasonSummary}.`;
        }

        showApiToast(response);
        selectedSubmissionIds.value = [];
        bulkDialogOpen.value = false;
        const counts = response.data.data.status_counts as Record<
            string,
            number
        >;
        statusCounts.value = counts;
        gradedCount.value = (counts.graded ?? 0) + (counts.approved ?? 0);
        approvedCount.value = counts.approved ?? 0;
        await loadSubmissions(pagination.value?.current_page ?? 1);
    } catch (requestError) {
        showApiError(requestError);
    } finally {
        bulkApplying.value = false;
    }
}

/*
|--------------------------------------------------------------------------
| Initial Load
|--------------------------------------------------------------------------
*/

onMounted(async () => {
    loadSubmissions();
    await nextTick();
    measureInstructions();

    if (instructionsContent.value && typeof ResizeObserver !== 'undefined') {
        instructionsResizeObserver = new ResizeObserver(measureInstructions);
        instructionsResizeObserver.observe(instructionsContent.value);
    }
});

onBeforeUnmount(() => instructionsResizeObserver?.disconnect());
</script>

<template>
    <Head :title="`View - ${assignment.title}`" />

    <div class="flex h-full flex-1 flex-col gap-5 p-3 sm:p-4 lg:p-6">
        <SectionBackLink
            class="-mb-2"
            :href="
                assignment.section?.id
                    ? `/sections/${assignment.section.id}/assignments`
                    : '/sections'
            "
            label="Back to Assignments"
        />

        <!-- Header: what it is, when it is due, and the main action -->
        <header
            class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between"
        >
            <div class="min-w-0 space-y-2">
                <div class="flex flex-wrap items-center gap-2">
                    <CategoryBadge :category="assignment.category" />
                    <StatusPill
                        :tone="assignment.is_published ? 'success' : 'neutral'"
                    >
                        {{ assignment.is_published ? 'Published' : 'Draft' }}
                    </StatusPill>
                </div>
                <h1
                    class="text-xl font-semibold tracking-tight break-words sm:text-2xl"
                >
                    {{ assignment.title }}
                </h1>
                <p class="text-sm text-muted-foreground">
                    {{ assignment.section?.subject?.code ?? 'No subject' }}
                    ·
                    {{ assignment.section?.name ?? 'No section' }}
                </p>
                <dl
                    class="flex flex-wrap gap-x-5 gap-y-1 pt-1 text-sm text-muted-foreground"
                >
                    <div class="flex items-center gap-1.5">
                        <dt class="sr-only">Deadline</dt>
                        <Clock class="size-4 shrink-0" aria-hidden="true" />
                        <dd>
                            <span class="text-foreground">{{ due.full }}</span>
                            <span
                                v-if="assignment.due_date"
                                :class="{
                                    'font-medium text-red-600 dark:text-red-400':
                                        due.tone === 'danger',
                                }"
                            >
                                ({{ due.label.toLowerCase() }})</span
                            >
                        </dd>
                    </div>
                    <div>
                        <dt class="sr-only">Format</dt>
                        <dd>{{ typeLabel(assignment.type) }}</dd>
                    </div>
                    <div>
                        <dt class="inline">Max score</dt>
                        <dd class="ml-1 inline font-medium text-foreground">
                            {{ assignment.max_score }}
                        </dd>
                    </div>
                    <div v-if="assignment.duration_minutes">
                        <dt class="inline">Time limit</dt>
                        <dd class="ml-1 inline font-medium text-foreground">
                            {{ assignment.duration_minutes }} min
                        </dd>
                    </div>
                </dl>
            </div>

            <Button variant="outline" class="shrink-0" as-child>
                <Link
                    :href="`/assignments/${assignment.id}/edit?back=assignment`"
                >
                    <Edit class="size-4" aria-hidden="true" />
                    Edit assignment
                </Link>
            </Button>
        </header>

        <!-- Overview: instructions beside the settings -->
        <div class="grid items-start gap-4 lg:grid-cols-[minmax(0,1fr)_20rem]">
            <section
                class="min-w-0 space-y-3 rounded-xl border bg-card p-4 sm:p-5"
                aria-labelledby="instructions-heading"
            >
                <h2 id="instructions-heading" class="text-sm font-semibold">
                    Instructions
                </h2>

                <div
                    id="assignment-instructions-content"
                    ref="instructionsContent"
                    class="rich-text-content text-sm leading-7 text-foreground/90"
                    :class="{
                        'overflow-hidden':
                            instructionsOverflow && !instructionsExpanded,
                    }"
                    :style="{
                        maxHeight:
                            instructionsOverflow && !instructionsExpanded
                                ? `${instructionsPreviewHeight}px`
                                : undefined,
                    }"
                    v-html="
                        sanitizeRichText(
                            assignment.instructions ||
                                'No instructions provided.',
                        )
                    "
                />
                <button
                    v-if="instructionsOverflow"
                    type="button"
                    class="rounded-sm text-sm font-medium text-primary underline-offset-4 hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:outline-none"
                    aria-controls="assignment-instructions-content"
                    :aria-expanded="instructionsExpanded"
                    @click="instructionsExpanded = !instructionsExpanded"
                >
                    {{ instructionsExpanded ? 'Show less' : 'Show more' }}
                </button>

                <div
                    v-if="assignment.rubric && !isQuestionBased"
                    class="space-y-2 border-t pt-4"
                >
                    <h3 class="text-sm font-semibold">
                        Rubric / grading criteria
                    </h3>
                    <div
                        class="rich-text-content text-sm leading-7 text-foreground/90"
                        v-html="sanitizeRichText(assignment.rubric)"
                    />
                </div>
            </section>

            <section
                class="rounded-xl border bg-card p-4 sm:p-5"
                aria-labelledby="settings-heading"
            >
                <h2 id="settings-heading" class="text-sm font-semibold">
                    Settings
                </h2>
                <dl class="mt-2 divide-y text-sm">
                    <div class="flex justify-between gap-4 py-2">
                        <dt class="text-muted-foreground">Period</dt>
                        <dd class="text-right font-medium capitalize">
                            {{ periodLabel(assignment.period) }}
                        </dd>
                    </div>
                    <div class="flex justify-between gap-4 py-2">
                        <dt class="text-muted-foreground">Passing score</dt>
                        <dd class="text-right font-medium">
                            {{ assignment.passing_score ?? 'Not set' }}
                        </dd>
                    </div>
                    <div class="flex justify-between gap-4 py-2">
                        <dt class="text-muted-foreground">Grading component</dt>
                        <dd class="text-right font-medium break-words">
                            {{ componentName() }}
                        </dd>
                    </div>
                    <div class="flex justify-between gap-4 py-2">
                        <dt class="text-muted-foreground">Linked module</dt>
                        <dd class="text-right font-medium break-words">
                            {{ moduleTitle() }}
                        </dd>
                    </div>
                    <div
                        v-if="assignment.type === 'code'"
                        class="flex justify-between gap-4 py-2"
                    >
                        <dt class="text-muted-foreground">Language</dt>
                        <dd class="text-right font-medium capitalize">
                            {{ assignment.language ?? 'Not set' }}
                        </dd>
                    </div>
                    <div
                        v-if="isQuestionBased"
                        class="flex justify-between gap-4 py-2"
                    >
                        <dt class="text-muted-foreground">Answers released</dt>
                        <dd class="text-right font-medium">
                            {{ formatDate(assignment.answer_release_at) }}
                        </dd>
                    </div>
                    <div
                        v-if="isMonitored"
                        class="flex justify-between gap-4 py-2"
                    >
                        <dt class="text-muted-foreground">Exam monitoring</dt>
                        <dd class="text-right font-medium">
                            {{ assignment.proctoring_enabled ? 'On' : 'Off' }}
                        </dd>
                    </div>
                </dl>
            </section>
        </div>

        <div
            v-if="assignment.type === 'mcq' || assignment.type === 'mixed'"
            class="flex flex-wrap items-center justify-between gap-3 rounded-xl border p-4"
        >
            <div class="min-w-0">
                <h2 class="text-sm font-semibold">Live lobby</h2>
                <p class="text-xs text-muted-foreground">
                    Gather students, start them together and monitor the
                    attempt.
                </p>
            </div>
            <Button as-child>
                <Link :href="`/assignments/${assignment.id}/lobby/room`">
                    Open lobby page
                </Link>
            </Button>
        </div>

        <!-- Work at a glance: unfiltered counts for the whole assignment -->
        <section aria-label="Submission summary">
            <dl
                class="grid grid-cols-2 overflow-hidden rounded-xl border bg-card sm:grid-cols-4"
            >
                <div class="border-b p-3 sm:border-b-0 sm:p-4">
                    <dt class="text-xs text-muted-foreground">Submissions</dt>
                    <dd class="mt-1 text-2xl font-semibold tabular-nums">
                        {{ totalSubmissions }}
                    </dd>
                </div>
                <div class="border-b border-l p-3 sm:border-b-0 sm:p-4">
                    <dt class="text-xs text-muted-foreground">Needs review</dt>
                    <dd
                        class="mt-1 text-2xl font-semibold tabular-nums"
                        :class="{
                            'text-amber-700 dark:text-amber-300':
                                needsReviewCount > 0,
                        }"
                    >
                        {{ needsReviewCount }}
                    </dd>
                </div>
                <div class="p-3 sm:border-l sm:p-4">
                    <dt class="text-xs text-muted-foreground">
                        Ready to approve
                    </dt>
                    <dd class="mt-1 text-2xl font-semibold tabular-nums">
                        {{ statusCounts.graded ?? 0 }}
                    </dd>
                </div>
                <div class="border-l p-3 sm:p-4">
                    <dt class="text-xs text-muted-foreground">Approved</dt>
                    <dd class="mt-1 text-2xl font-semibold tabular-nums">
                        {{ approvedCount }}
                    </dd>
                </div>
            </dl>
        </section>

        <Tabs v-model="activeTab" class="gap-4">
            <TabsList v-if="isQuestionBased" class="w-full sm:w-fit">
                <TabsTrigger value="submissions" class="px-4">
                    Submissions
                </TabsTrigger>
                <TabsTrigger value="questions" class="px-4">
                    Questions
                    <span class="text-muted-foreground tabular-nums">
                        {{ assignment.questions.length }}
                    </span>
                </TabsTrigger>
            </TabsList>
            <h2 v-else class="text-lg font-semibold">Submissions</h2>

            <TabsContent value="submissions" class="space-y-4">
                <!-- Assignment-level tools -->
                <div
                    v-if="approvedCount > 0 || assignment.type === 'essay'"
                    class="flex flex-wrap gap-2"
                >
                    <Button
                        v-if="approvedCount > 0"
                        variant="outline"
                        size="sm"
                        :disabled="processingRelease || loading"
                        @click="releaseAll"
                    >
                        <Loader2
                            v-if="processingRelease"
                            class="size-4 animate-spin"
                        />
                        <CheckCircle2 v-else class="size-4" />
                        Release all grades
                    </Button>

                    <Button
                        v-if="assignment.type === 'essay'"
                        variant="outline"
                        size="sm"
                        as-child
                    >
                        <Link
                            :href="`/assignments/${assignment.id}/plagiarism`"
                        >
                            <BarChart2 class="size-4" />
                            {{
                                plagiarismRan
                                    ? 'View plagiarism analysis'
                                    : 'Start plagiarism analysis'
                            }}
                        </Link>
                    </Button>
                </div>

                <AiGradingPanel
                    v-if="usesAi"
                    :assignment-id="assignment.id"
                    mode="batch"
                    @changed="loadSubmissions(pagination?.current_page ?? 1)"
                />

                <BaseTable
                    :columns="columns"
                    :data="submissions"
                    :pagination="pagination ?? undefined"
                    caption="Student submissions"
                    :per-page-options="[10, 20, 25, 50, 100]"
                    :loading="loading"
                    :row-class="selectedRowClass"
                    @update:page="changePage"
                    @update:per-page="changePerPage"
                >
                    <template #toolbar>
                        <div class="flex w-full flex-col gap-3">
                            <form
                                role="search"
                                class="flex w-full gap-2"
                                @submit.prevent="applyFilters"
                            >
                                <div class="relative min-w-0 flex-1">
                                    <Search
                                        class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                                        aria-hidden="true"
                                    />
                                    <Input
                                        v-model="search"
                                        type="search"
                                        placeholder="Search students"
                                        aria-label="Search submissions by student"
                                        class="pl-9"
                                    />
                                </div>
                                <Button
                                    type="submit"
                                    variant="outline"
                                    :disabled="loading"
                                >
                                    Search
                                </Button>
                            </form>

                            <!-- Bulk approval -->
                            <div
                                class="flex flex-wrap items-center gap-2"
                                role="group"
                                aria-label="Bulk approval"
                            >
                                <Button
                                    variant="ghost"
                                    size="sm"
                                    :disabled="
                                        loading ||
                                        bulkPreviewLoading ||
                                        selectionProcessing
                                    "
                                    @click="selectEligibleOnPage"
                                >
                                    Select eligible on this page
                                </Button>
                                <span
                                    class="text-sm text-muted-foreground"
                                    aria-live="polite"
                                >
                                    <template
                                        v-if="selectedSubmissionIds.length"
                                    >
                                        {{ selectedSubmissionIds.length }}
                                        selected
                                    </template>
                                </span>
                                <div class="flex flex-wrap gap-2 sm:ml-auto">
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        :disabled="
                                            !selectedSubmissionIds.length ||
                                            bulkPreviewLoading ||
                                            selectionProcessing ||
                                            bulkApplying
                                        "
                                        @click="openBulkReview('selected')"
                                    >
                                        {{
                                            bulkPreviewLoading &&
                                            bulkMode === 'selected'
                                                ? 'Checking…'
                                                : 'Review & approve selected'
                                        }}
                                    </Button>
                                    <Button
                                        size="sm"
                                        :disabled="
                                            loading ||
                                            bulkPreviewLoading ||
                                            selectionProcessing ||
                                            bulkApplying
                                        "
                                        @click="openBulkReview('all')"
                                    >
                                        {{
                                            bulkPreviewLoading &&
                                            bulkMode === 'all'
                                                ? 'Checking…'
                                                : 'Review & approve all eligible'
                                        }}
                                    </Button>
                                </div>
                            </div>
                        </div>
                    </template>

                    <template #empty>
                        <EmptyState
                            inset
                            :icon="Users"
                            :title="
                                appliedSearch
                                    ? 'No submissions match your search.'
                                    : 'No submissions yet'
                            "
                            :description="
                                appliedSearch
                                    ? undefined
                                    : 'Student work appears here once submitted.'
                            "
                        />
                    </template>

                    <template #header-select>
                        <span class="sr-only"
                            >Select submissions for bulk approval</span
                        >
                    </template>

                    <template #cell-select="{ row }">
                        <div class="flex justify-center">
                            <Checkbox
                                :model-value="
                                    selectedSubmissionIds.includes(row.id)
                                "
                                :disabled="
                                    row.status === 'approved' ||
                                    bulkApplying ||
                                    selectionProcessing
                                "
                                :aria-label="`Select ${row.student.last_name}, ${row.student.first_name}`"
                                @update:model-value="
                                    setSubmissionSelected(row.id, $event)
                                "
                            />
                        </div>
                    </template>

                    <template #cell-student="{ row }">
                        <div class="flex min-w-0 flex-col">
                            <Link
                                :href="`/submissions/${row.id}/grade`"
                                class="font-medium underline-offset-4 hover:underline"
                            >
                                {{ row.student.last_name }},
                                {{ row.student.first_name }}
                            </Link>
                            <span
                                class="font-mono text-xs text-muted-foreground"
                            >
                                {{ row.student.student_no }}
                            </span>
                        </div>
                    </template>

                    <template #cell-submitted_at="{ row }">
                        <span class="text-xs text-muted-foreground">
                            {{
                                row.in_progress
                                    ? 'Not submitted'
                                    : formatDateTime(row.submitted_at)
                            }}
                        </span>
                    </template>

                    <template #cell-status="{ row }">
                        <div class="flex justify-center">
                            <StatusPill :tone="rowStatus(row).tone">
                                <Loader2
                                    v-if="row.status === 'grading'"
                                    class="animate-spin"
                                    aria-hidden="true"
                                />
                                {{ rowStatus(row).label }}
                            </StatusPill>
                        </div>
                    </template>

                    <template #cell-ai_score="{ row }">
                        <div
                            class="text-center text-muted-foreground tabular-nums"
                        >
                            <span v-if="row.ai_feedback">
                                {{ row.ai_feedback.score }} /
                                {{ assignment.max_score }}
                            </span>
                            <span v-else aria-label="No AI score">—</span>
                        </div>
                    </template>

                    <template #cell-final_score="{ row }">
                        <div class="text-center tabular-nums">
                            <span v-if="row.grade" class="font-semibold">
                                {{ row.grade.raw_score }} /
                                {{ row.grade.max_score }}
                            </span>
                            <span
                                v-else
                                class="text-muted-foreground"
                                aria-label="Not graded"
                                >—</span
                            >
                        </div>
                    </template>

                    <template #cell-proctoring_alerts="{ row }">
                        <div class="text-center">
                            <Button
                                v-if="row.proctoring_events.length > 0"
                                variant="outline"
                                size="sm"
                                class="text-amber-700 dark:text-amber-300"
                                :aria-expanded="expandedSubmissionId === row.id"
                                @click="toggleAlerts(row.id)"
                            >
                                {{ row.proctoring_alerts_count }}
                                violation{{
                                    row.proctoring_alerts_count === 1 ? '' : 's'
                                }}
                            </Button>
                            <span v-else class="text-muted-foreground">
                                None
                            </span>
                        </div>
                    </template>

                    <template #cell-actions="{ row }">
                        <div class="flex flex-wrap justify-end gap-1">
                            <template v-if="row.retake_request !== null">
                                <Input
                                    v-if="assignment.duration_minutes"
                                    v-model="retakeMinutes[row.student.id]"
                                    type="number"
                                    min="1"
                                    max="600"
                                    placeholder="Minutes"
                                    title="Minutes to give. Leave empty for the time they had left."
                                    aria-label="Minutes to give"
                                    class="h-8 w-24"
                                />
                                <Button
                                    type="button"
                                    size="sm"
                                    :title="row.retake_request"
                                    @click="answerRetake(row, true)"
                                >
                                    Approve retake
                                </Button>
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="ghost"
                                    @click="answerRetake(row, false)"
                                >
                                    Decline
                                </Button>
                            </template>
                            <Button
                                :variant="
                                    row.status === 'approved'
                                        ? 'ghost'
                                        : 'outline'
                                "
                                size="sm"
                                as-child
                            >
                                <Link :href="`/submissions/${row.id}/grade`">
                                    {{
                                        row.status === 'approved'
                                            ? 'View'
                                            : 'Review'
                                    }}
                                </Link>
                            </Button>
                        </div>
                    </template>

                    <!-- Below 640px -->
                    <template #mobile-card="{ row }">
                        <div class="flex items-start gap-3">
                            <Checkbox
                                class="mt-1"
                                :model-value="
                                    selectedSubmissionIds.includes(row.id)
                                "
                                :disabled="
                                    row.status === 'approved' ||
                                    bulkApplying ||
                                    selectionProcessing
                                "
                                :aria-label="`Select ${row.student.last_name}, ${row.student.first_name}`"
                                @update:model-value="
                                    setSubmissionSelected(row.id, $event)
                                "
                            />
                            <div class="min-w-0 flex-1 space-y-1.5">
                                <div
                                    class="flex items-start justify-between gap-2"
                                >
                                    <Link
                                        :href="`/submissions/${row.id}/grade`"
                                        class="min-w-0 font-medium break-words underline-offset-4 hover:underline"
                                    >
                                        {{ row.student.last_name }},
                                        {{ row.student.first_name }}
                                    </Link>
                                    <span
                                        class="shrink-0 font-semibold tabular-nums"
                                    >
                                        <template v-if="row.grade">
                                            {{ row.grade.raw_score }}/{{
                                                row.grade.max_score
                                            }}
                                        </template>
                                        <span
                                            v-else
                                            class="font-normal text-muted-foreground"
                                            aria-label="Not graded"
                                            >—</span
                                        >
                                    </span>
                                </div>
                                <div
                                    class="flex flex-wrap items-center gap-2 text-xs text-muted-foreground"
                                >
                                    <StatusPill :tone="rowStatus(row).tone">
                                        <Loader2
                                            v-if="row.status === 'grading'"
                                            class="animate-spin"
                                            aria-hidden="true"
                                        />
                                        {{ rowStatus(row).label }}
                                    </StatusPill>
                                    <span class="font-mono">{{
                                        row.student.student_no
                                    }}</span>
                                    <button
                                        v-if="
                                            isMonitored &&
                                            row.proctoring_events.length > 0
                                        "
                                        type="button"
                                        class="font-medium text-amber-700 underline underline-offset-2 dark:text-amber-300"
                                        :aria-expanded="
                                            expandedSubmissionId === row.id
                                        "
                                        @click="toggleAlerts(row.id)"
                                    >
                                        {{ row.proctoring_alerts_count }}
                                        violation{{
                                            row.proctoring_alerts_count === 1
                                                ? ''
                                                : 's'
                                        }}
                                    </button>
                                </div>
                                <p class="text-xs text-muted-foreground">
                                    {{
                                        row.in_progress
                                            ? 'Not submitted'
                                            : `Submitted ${formatDateTime(row.submitted_at)}`
                                    }}
                                </p>
                                <p
                                    v-if="closedReasonText(row.closed_reason)"
                                    class="text-xs font-medium text-amber-700 dark:text-amber-300"
                                >
                                    {{ closedReasonText(row.closed_reason) }}
                                </p>
                                <div
                                    v-if="row.retake_request !== null"
                                    class="space-y-1.5 rounded-lg border border-amber-500 p-2 text-xs"
                                >
                                    <p class="break-words">
                                        <span class="font-semibold"
                                            >Asks to retake:</span
                                        >
                                        {{ row.retake_request }}
                                    </p>
                                    <div class="flex flex-wrap gap-2">
                                        <Input
                                            v-if="assignment.duration_minutes"
                                            v-model="
                                                retakeMinutes[row.student.id]
                                            "
                                            type="number"
                                            min="1"
                                            max="600"
                                            placeholder="Minutes"
                                            title="Minutes to give. Leave empty for the time they had left."
                                            aria-label="Minutes to give"
                                            class="h-8 w-24"
                                        />
                                        <Button
                                            type="button"
                                            size="sm"
                                            @click="answerRetake(row, true)"
                                        >
                                            Approve retake
                                        </Button>
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="ghost"
                                            @click="answerRetake(row, false)"
                                        >
                                            Decline
                                        </Button>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </template>
                </BaseTable>

                <!-- Expanded exam activity for one student -->
                <div
                    v-if="expandedSubmissionId"
                    class="rounded-xl border border-amber-200 bg-amber-50/60 p-4 dark:border-amber-500/30 dark:bg-amber-950/20"
                    role="region"
                    aria-label="Exam activity alerts"
                >
                    <template v-for="sub in submissions" :key="sub.id">
                        <div v-if="expandedSubmissionId === sub.id">
                            <div class="flex items-start justify-between gap-3">
                                <div>
                                    <p class="font-semibold">
                                        Exam activity —
                                        {{ sub.student.last_name }},
                                        {{ sub.student.first_name }}
                                    </p>
                                    <p class="text-xs text-muted-foreground">
                                        Every recorded event. Violations are tab
                                        switches, leaving fullscreen, and copy,
                                        cut or paste; events seconds apart count
                                        once, the same as in the lobby.
                                    </p>
                                    <p
                                        v-if="
                                            closedReasonText(sub.closed_reason)
                                        "
                                        class="mt-1 text-sm font-medium"
                                    >
                                        {{
                                            closedReasonText(sub.closed_reason)
                                        }}
                                    </p>
                                </div>
                                <Button
                                    variant="ghost"
                                    size="sm"
                                    @click="toggleAlerts(sub.id)"
                                >
                                    Close
                                </Button>
                            </div>

                            <ul class="mt-3 space-y-2">
                                <li
                                    v-for="event in sub.proctoring_events"
                                    :key="event.id"
                                    class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 rounded-md border bg-background px-3 py-2 text-sm"
                                >
                                    <span class="font-medium">
                                        {{ eventLabel(event.event_type) }}
                                    </span>
                                    <span
                                        v-if="eventMetadata(event)"
                                        class="text-xs text-muted-foreground"
                                    >
                                        {{ eventMetadata(event) }}
                                    </span>
                                    <time
                                        class="text-xs text-muted-foreground"
                                        :datetime="event.created_at"
                                    >
                                        {{ formatDateTime(event.created_at) }}
                                    </time>
                                </li>
                                <li
                                    v-if="sub.proctoring_events.length === 0"
                                    class="text-sm text-muted-foreground"
                                >
                                    No event details are available.
                                </li>
                            </ul>
                        </div>
                    </template>
                </div>
            </TabsContent>

            <TabsContent v-if="isQuestionBased" value="questions">
                <AssignmentQuestionReview :questions="assignment.questions" />
            </TabsContent>
        </Tabs>

        <p v-if="error" class="text-sm text-destructive" role="alert">
            {{ error }}
        </p>

        <Dialog v-model:open="bulkDialogOpen">
            <DialogContent class="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>Review and approve grades?</DialogTitle>
                    <DialogDescription>
                        {{
                            bulkMode === 'all'
                                ? 'All submissions in this assignment'
                                : 'The selected submissions'
                        }}
                        will be rechecked before saving. Final grades will be
                        saved and marked approved.
                    </DialogDescription>
                </DialogHeader>
                <dl
                    v-if="bulkPreview"
                    class="grid grid-cols-3 divide-x rounded-lg border text-center"
                >
                    <div class="flex flex-col-reverse p-3">
                        <dt class="text-xs text-muted-foreground">Eligible</dt>
                        <dd class="text-xl font-semibold tabular-nums">
                            {{ bulkPreview.eligible }}
                        </dd>
                    </div>
                    <div class="flex flex-col-reverse p-3">
                        <dt class="text-xs text-muted-foreground">
                            Already approved
                        </dt>
                        <dd class="text-xl font-semibold tabular-nums">
                            {{ bulkPreview.already_approved }}
                        </dd>
                    </div>
                    <div class="flex flex-col-reverse p-3">
                        <dt class="text-xs text-muted-foreground">
                            Need individual review
                        </dt>
                        <dd class="text-xl font-semibold tabular-nums">
                            {{ bulkPreview.requires_individual_review }}
                        </dd>
                    </div>
                </dl>
                <p class="text-sm text-muted-foreground">
                    Pending or incomplete grading, unresolved AI errors,
                    unavailable scores, and flagged academic integrity results
                    are skipped.
                </p>
                <DialogFooter class="gap-2">
                    <Button
                        variant="outline"
                        :disabled="bulkApplying"
                        @click="bulkDialogOpen = false"
                        >Cancel</Button
                    >
                    <Button
                        :disabled="bulkApplying || !bulkPreview?.eligible"
                        @click="confirmBulkApproval"
                    >
                        <Loader2
                            v-if="bulkApplying"
                            class="size-4 animate-spin"
                        />
                        Confirm and save grades
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </div>
</template>
