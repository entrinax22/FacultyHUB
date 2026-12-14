<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ArrowLeft, ClipboardList, Clock, Timer } from 'lucide-vue-next';
import { computed } from 'vue';

import CategoryBadge from '@/components/assignments/CategoryBadge.vue';
import StatusPill from '@/components/assignments/StatusPill.vue';
import EmptyState from '@/components/EmptyState.vue';
import SectionStandings from '@/components/SectionStandings.vue';
import type { StandingRow } from '@/components/SectionStandings.vue';
import { Button } from '@/components/ui/button';
import type { Tone } from '@/lib/assignmentDisplay';
import {
    assignmentTypeLabel,
    dueInfo,
    studentSubmissionStatus,
} from '@/lib/assignmentDisplay';

// raw_score is null until the grade is released.
type Grade = {
    raw_score: number | null;
    max_score: number;
    is_released: boolean;
};

type Submission = {
    id: string;
    status: string;
    // Null while a timed attempt is still in progress.
    submitted_at: string | null;
    grade: Grade | null;
};

type Assignment = {
    id: string;
    title: string;
    type: string;
    category?: string | null;
    // Only a time limit the server enforces; null otherwise.
    duration_minutes?: number | null;
    // Runs as a timed exam attempt (start, timer, one submission).
    is_timed?: boolean;
    max_score: number;
    due_date: string | null;
    is_published: boolean;
    my_submission: Submission | null;
    my_grade: Grade | null;
};

type Section = {
    id: string;
    name: string;
    subject: {
        code: string;
        name: string;
    };
    semester: {
        name: string;
        school_year: string;
    };
};

const props = defineProps<{
    section: Section;
    assignments: Assignment[];
    standings?: StandingRow[];
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'My Classes',
                href: '/my-sections',
            },
            {
                title: 'Assignments',
                href: '#',
            },
        ],
    },
});

type Action = { label: string; href: string; primary: boolean };

type Row = {
    assignment: Assignment;
    status: { label: string; tone: Tone };
    actions: Action[];
};

function isInProgress(assignment: Assignment): boolean {
    return Boolean(
        assignment.my_submission && !assignment.my_submission.submitted_at,
    );
}

function statusFor(assignment: Assignment): { label: string; tone: Tone } {
    const submission = assignment.my_submission;

    if (!submission) {
        return dueInfo(assignment.due_date).pastDue
            ? { label: 'Missed', tone: 'danger' }
            : { label: 'Not started', tone: 'neutral' };
    }

    if (isInProgress(assignment)) {
        return { label: 'In progress', tone: 'warning' };
    }

    return studentSubmissionStatus(
        submission.status,
        Boolean(assignment.my_grade?.is_released),
    );
}

function actionsFor(assignment: Assignment): Action[] {
    const submitHref = `/assignments/${assignment.id}/submit`;
    const submission = assignment.my_submission;
    const isExam = Boolean(assignment.is_timed);

    if (!submission) {
        return dueInfo(assignment.due_date).pastDue
            ? []
            : [
                  {
                      label: isExam ? 'Start exam' : 'Start',
                      href: submitHref,
                      primary: true,
                  },
              ];
    }

    if (isInProgress(assignment)) {
        return [{ label: 'Resume', href: submitHref, primary: true }];
    }

    const actions: Action[] = [];

    // Mirrors the server: mixed assessments and timed exams are single-attempt,
    // and graded or approved work is final. Other work can still be revised.
    const canRevise =
        assignment.type !== 'mixed' &&
        !isExam &&
        !['graded', 'approved'].includes(submission.status);

    if (canRevise) {
        actions.push({
            label: 'Edit submission',
            href: submitHref,
            primary: false,
        });
    }

    actions.push({
        label: 'View result',
        href: `/submissions/${submission.id}`,
        primary: submission.status === 'approved',
    });

    return actions;
}

function toRow(assignment: Assignment): Row {
    return {
        assignment,
        status: statusFor(assignment),
        actions: actionsFor(assignment),
    };
}

const groups = computed(() => {
    const todo: Row[] = [];
    const submitted: Row[] = [];
    const missed: Row[] = [];

    for (const assignment of props.assignments) {
        const row = toRow(assignment);

        if (!assignment.my_submission) {
            (dueInfo(assignment.due_date).pastDue ? missed : todo).push(row);
        } else if (isInProgress(assignment)) {
            todo.push(row);
        } else {
            submitted.push(row);
        }
    }

    // Most urgent first; open-ended work last.
    todo.sort(
        (a, b) =>
            (a.assignment.due_date
                ? Date.parse(a.assignment.due_date)
                : Infinity) -
            (b.assignment.due_date
                ? Date.parse(b.assignment.due_date)
                : Infinity),
    );

    return [
        { key: 'todo', title: 'To do', rows: todo },
        { key: 'submitted', title: 'Submitted', rows: submitted },
        { key: 'missed', title: 'Missed', rows: missed },
    ].filter((group) => group.rows.length > 0);
});

function dueClass(row: Row): string {
    if (row.assignment.my_submission) {
        return 'text-muted-foreground';
    }

    const tone = dueInfo(row.assignment.due_date).tone;

    if (tone === 'danger') {
        return 'font-medium text-red-600 dark:text-red-400';
    }

    return tone === 'warning'
        ? 'font-medium text-amber-700 dark:text-amber-300'
        : 'text-muted-foreground';
}
</script>

<template>
    <Head :title="`Assignments — ${section.name}`" />

    <div
        class="flex min-h-full w-full max-w-4xl flex-1 flex-col gap-6"
        :class="standings?.length ? 'lg:max-w-none' : ''"
    >
        <!-- Header -->
        <div class="flex min-w-0 items-start gap-2 sm:gap-3">
            <Button
                variant="ghost"
                size="icon"
                as-child
                class="-ml-2 size-9 shrink-0"
            >
                <Link
                    :href="`/my-sections/${section.id}`"
                    aria-label="Back to class"
                >
                    <ArrowLeft class="size-4" />
                </Link>
            </Button>

            <div class="min-w-0">
                <h1 class="text-xl font-semibold tracking-tight sm:text-2xl">
                    Assignments
                </h1>
                <p
                    class="mt-1 truncate text-sm text-muted-foreground"
                    :title="`${section.subject.code} · ${section.name} · ${section.semester.name}`"
                >
                    {{ section.subject.code }} · {{ section.name }} ·
                    {{ section.semester.name }}
                </p>
            </div>
        </div>

        <EmptyState
            v-if="assignments.length === 0"
            :icon="ClipboardList"
            title="No assignments posted yet."
            description="New work from your instructor will appear here."
        />

        <div
            class="grid gap-6"
            :class="
                standings?.length
                    ? 'lg:grid-cols-[minmax(0,1fr)_24rem] lg:items-start'
                    : ''
            "
        >
            <div class="min-w-0 space-y-6">
                <section
                    v-for="group in groups"
                    :key="group.key"
                    class="space-y-3"
                    :aria-labelledby="`group-${group.key}`"
                >
                    <h2
                        :id="`group-${group.key}`"
                        class="flex items-center gap-2 text-sm font-semibold"
                    >
                        {{ group.title }}
                        <span
                            class="rounded-full bg-muted px-2 py-0.5 text-xs font-medium text-muted-foreground tabular-nums"
                        >
                            {{ group.rows.length }}
                        </span>
                    </h2>

                    <ul
                        class="divide-y overflow-hidden rounded-xl border bg-card"
                    >
                        <li
                            v-for="row in group.rows"
                            :key="row.assignment.id"
                            class="flex flex-col gap-3 p-4 sm:flex-row sm:items-center sm:justify-between sm:gap-6"
                        >
                            <div class="min-w-0 flex-1 space-y-1.5">
                                <div class="flex flex-wrap items-center gap-2">
                                    <CategoryBadge
                                        :category="row.assignment.category"
                                    />
                                    <StatusPill :tone="row.status.tone">
                                        {{ row.status.label }}
                                    </StatusPill>
                                </div>

                                <h3 class="font-medium break-words">
                                    {{ row.assignment.title }}
                                </h3>

                                <p
                                    class="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground"
                                >
                                    <span
                                        class="flex items-center gap-1"
                                        :class="dueClass(row)"
                                        :title="
                                            dueInfo(row.assignment.due_date)
                                                .full
                                        "
                                    >
                                        <Clock
                                            class="size-3.5 shrink-0"
                                            aria-hidden="true"
                                        />
                                        {{
                                            row.assignment.due_date
                                                ? `${dueInfo(row.assignment.due_date).label} · ${dueInfo(row.assignment.due_date).full}`
                                                : 'No deadline'
                                        }}
                                    </span>
                                    <span>{{
                                        assignmentTypeLabel(row.assignment.type)
                                    }}</span>
                                    <span
                                        v-if="row.assignment.duration_minutes"
                                        class="flex items-center gap-1"
                                    >
                                        <Timer
                                            class="size-3.5 shrink-0"
                                            aria-hidden="true"
                                        />
                                        {{
                                            row.assignment.duration_minutes
                                        }}
                                        min limit
                                    </span>
                                </p>
                            </div>

                            <div
                                class="flex shrink-0 flex-col gap-2 sm:items-end"
                            >
                                <p
                                    v-if="row.assignment.my_grade?.is_released"
                                    class="text-lg font-semibold tabular-nums"
                                >
                                    {{ row.assignment.my_grade.raw_score }}
                                    <span
                                        class="text-sm font-normal text-muted-foreground"
                                    >
                                        /
                                        {{ row.assignment.my_grade.max_score }}
                                    </span>
                                </p>
                                <p
                                    v-else
                                    class="text-xs text-muted-foreground tabular-nums"
                                >
                                    {{ row.assignment.max_score }} points
                                </p>

                                <div
                                    v-if="row.actions.length"
                                    class="flex flex-col gap-2 sm:flex-row"
                                >
                                    <Button
                                        v-for="action in row.actions"
                                        :key="action.label"
                                        size="sm"
                                        :variant="
                                            action.primary
                                                ? 'default'
                                                : 'outline'
                                        "
                                        class="w-full sm:w-auto"
                                        as-child
                                    >
                                        <Link
                                            :href="action.href"
                                            :aria-label="`${action.label}: ${row.assignment.title}`"
                                        >
                                            {{ action.label }}
                                        </Link>
                                    </Button>
                                </div>
                            </div>
                        </li>
                    </ul>
                </section>
            </div>

            <SectionStandings v-if="standings?.length" :rows="standings" />
        </div>
    </div>
</template>
