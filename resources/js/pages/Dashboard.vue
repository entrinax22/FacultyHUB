<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import { CheckCircle2, Layers, Plus } from 'lucide-vue-next';
import { computed } from 'vue';

import ClassNotebook from '@/components/ClassNotebook.vue';
import EmptyState from '@/components/EmptyState.vue';
import HomeBanner from '@/components/HomeBanner.vue';
import { Button } from '@/components/ui/button';
import { dashboard } from '@/routes';

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Dashboard', href: dashboard() }],
    },
});

type Section = {
    id: string;
    name: string;
    schedule: string | null;
    enrollments_count: number;
    subject_code: string | null;
    subject_name: string | null;
    cover: number;
    attendance: {
        id: string;
        date: string;
        attended: number;
        total: number;
    } | null;
};

type Deadline = {
    id: string;
    title: string;
    due_date: string;
    submitted_count: number;
    students_count: number;
    section_name: string;
    cover: number;
};

type RecentSubmission = {
    id: string;
    student: string;
    title: string;
    section_name: string | null;
    submitted_at: string | null;
};

type ToGrade = {
    id: string;
    title: string;
    waiting_count: number;
    section_name: string | null;
    subject_code: string | null;
    cover: number;
};

type LiveLobby = {
    id: string;
    number: number;
    assignment_id: string;
    title: string;
    section_name: string | null;
    participants_count: number;
    ends_at: string | null;
    cover: number;
};

const props = withDefaults(
    defineProps<{
        activeSemester?: { name: string; school_year: string } | null;
        mySections?: Section[];
        stats?: {
            sections: number;
            students: number;
            modules: number;
            assignments: number;
        };
        toGrade?: ToGrade[];
        liveLobbies?: LiveLobby[];
        deadlines?: Deadline[];
        recentSubmissions?: RecentSubmission[];
    }>(),
    {
        activeSemester: null,
        mySections: () => [],
        stats: () => ({
            sections: 0,
            students: 0,
            modules: 0,
            assignments: 0,
        }),
        toGrade: () => [],
        liveLobbies: () => [],
        deadlines: () => [],
        recentSubmissions: () => [],
    },
);

const page = usePage();
const firstName = computed(() => page.props.auth.user.name.split(' ')[0]);
const bannerStats = computed(() => [
    { label: 'sections', value: props.stats.sections },
    { label: 'students', value: props.stats.students },
    { label: 'assignments', value: props.stats.assignments },
    { label: 'modules', value: props.stats.modules },
]);

function dateTime(value: string): string {
    return new Date(value).toLocaleString([], {
        weekday: 'short',
        month: 'short',
        day: 'numeric',
        hour: 'numeric',
        minute: '2-digit',
    });
}

/** A plain calendar date, so it must not shift with the time zone. */
function day(value: string): string {
    return new Date(`${value}T00:00:00`).toLocaleDateString([], {
        weekday: 'short',
        month: 'short',
        day: 'numeric',
    });
}

function plural(count: number, word: string): string {
    return `${count} ${word}${count === 1 ? '' : 's'}`;
}

function endTime(value: string): string {
    return new Date(value).toLocaleTimeString([], {
        hour: 'numeric',
        minute: '2-digit',
    });
}
</script>

<template>
    <Head title="Dashboard" />

    <div class="stagger flex flex-1 flex-col gap-6 p-3 sm:p-4 lg:p-6">
        <HomeBanner
            :title="`Welcome back, ${firstName}`"
            :description="
                activeSemester
                    ? `${activeSemester.name} ${activeSemester.school_year}`
                    : 'No active semester. Ask an administrator to set one.'
            "
            :stats="bannerStats"
        >
            <Button as-child>
                <Link href="/sections/create">
                    <Plus class="size-4" aria-hidden="true" />
                    New section
                </Link>
            </Button>
        </HomeBanner>

        <section
            v-if="liveLobbies.length"
            aria-labelledby="live-title"
            class="space-y-3"
        >
            <h2
                id="live-title"
                class="flex items-center gap-2 font-semibold"
            >
                <span
                    class="size-2 animate-pulse rounded-full bg-success"
                    aria-hidden="true"
                />
                Exams running now
            </h2>
            <ul class="divide-y rounded-xl border bg-card">
                <li
                    v-for="lobby in liveLobbies"
                    :key="lobby.id"
                    class="flex flex-wrap items-center gap-3 p-4"
                >
                    <span
                        class="notebook-swatch h-8 w-6 shrink-0"
                        :class="`cover-${lobby.cover}`"
                        aria-hidden="true"
                    />
                    <div class="min-w-0 flex-1 basis-48">
                        <p class="font-medium break-words">{{ lobby.title }}</p>
                        <p class="text-sm text-muted-foreground">
                            {{ lobby.section_name }}, lobby {{ lobby.number }}.
                            {{ plural(lobby.participants_count, 'student') }}
                            <template v-if="lobby.ends_at"
                                >until {{ endTime(lobby.ends_at) }}</template
                            >
                        </p>
                    </div>
                    <Button as-child>
                        <Link
                            :href="`/assignments/${lobby.assignment_id}/lobbies/${lobby.id}`"
                        >
                            Open lobby
                        </Link>
                    </Button>
                </li>
            </ul>
        </section>

        <div
            class="grid min-w-0 gap-6 xl:grid-cols-[minmax(0,1fr)_21rem] xl:items-start"
        >
            <div class="flex min-w-0 flex-col gap-6">
                <section aria-labelledby="grade-title" class="space-y-3">
                    <h2 id="grade-title" class="font-semibold">
                        Waiting for you to grade
                    </h2>
                    <ul
                        v-if="toGrade.length"
                        class="divide-y rounded-xl border bg-card"
                    >
                        <li
                            v-for="item in toGrade"
                            :key="item.id"
                            class="relative flex items-center gap-3 p-4 hover:bg-muted/50"
                        >
                            <span
                                class="notebook-swatch h-8 w-6 shrink-0"
                                :class="`cover-${item.cover}`"
                                aria-hidden="true"
                            />
                            <div class="min-w-0 flex-1">
                                <Link
                                    :href="`/assignments/${item.id}`"
                                    class="rounded-sm font-medium break-words outline-none after:absolute after:inset-0 focus-visible:underline focus-visible:underline-offset-4"
                                >
                                    {{ item.title }}
                                </Link>
                                <p class="text-sm text-muted-foreground">
                                    {{ item.section_name }}, {{ item.subject_code }}
                                </p>
                            </div>
                            <p class="shrink-0 text-right text-sm">
                                <span class="text-lg font-semibold tabular-nums">{{
                                    item.waiting_count
                                }}</span>
                                to check
                            </p>
                        </li>
                    </ul>
                    <p
                        v-else
                        class="flex items-center gap-2 rounded-xl border bg-card p-4 text-sm text-muted-foreground"
                    >
                        <CheckCircle2
                            class="size-4 shrink-0 text-success"
                            aria-hidden="true"
                        />
                        No submitted work is waiting.
                    </p>
                </section>

                <section aria-labelledby="sections-title" class="space-y-3">
                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                        <h2 id="sections-title" class="font-semibold">My sections</h2>
                    </div>

                    <EmptyState
                        v-if="mySections.length === 0"
                        :icon="Layers"
                        title="No sections this semester"
                        description="Create a section to add students, modules and assignments."
                    >
                        <Button variant="outline" as-child>
                            <Link href="/sections/create">New section</Link>
                        </Button>
                    </EmptyState>

                    <div
                        v-else
                        class="grid gap-4 sm:grid-cols-2 2xl:grid-cols-3"
                    >
                        <ClassNotebook
                            v-for="section in mySections"
                            :key="section.id"
                            :name="section.name"
                            :subject-code="section.subject_code"
                            :subject-name="section.subject_name"
                            :cover="section.cover"
                            :href="`/sections/show/${section.id}`"
                        >
                            <div class="text-sm text-muted-foreground">
                                <p>
                                    {{ plural(section.enrollments_count, 'student') }}
                                </p>
                                <p v-if="section.schedule">{{ section.schedule }}</p>
                                <p v-if="section.attendance">
                                    Attendance {{ day(section.attendance.date) }}:
                                    <Link
                                        :href="`/sections/${section.id}/attendance/${section.attendance.id}`"
                                        class="font-medium text-foreground underline underline-offset-4"
                                        >{{ section.attendance.attended }} of
                                        {{ section.attendance.total }} came</Link
                                    >
                                </p>
                                <p v-else>No attendance taken yet</p>
                            </div>
                            <div class="mt-auto flex flex-wrap gap-2">
                                <Button variant="outline" size="sm" as-child>
                                    <Link :href="`/sections/${section.id}/assignments`"
                                        >Assignments</Link
                                    >
                                </Button>
                                <Button variant="outline" size="sm" as-child>
                                    <Link :href="`/sections/${section.id}/attendance`"
                                        >Attendance</Link
                                    >
                                </Button>
                                <Button variant="outline" size="sm" as-child>
                                    <Link :href="`/sections/${section.id}/class-record`"
                                        >Class record</Link
                                    >
                                </Button>
                            </div>
                        </ClassNotebook>
                    </div>
                </section>
            </div>

            <div class="grid min-w-0 gap-6 sm:grid-cols-2 xl:grid-cols-1">
                <section aria-labelledby="due-title" class="min-w-0 space-y-3">
                    <h2 id="due-title" class="font-semibold">
                        Upcoming deadlines
                    </h2>
                    <ul
                        v-if="deadlines.length"
                        class="divide-y rounded-xl border bg-card"
                    >
                        <li
                            v-for="item in deadlines"
                            :key="item.id"
                            class="relative flex gap-3 p-4 hover:bg-muted/50"
                        >
                            <span
                                class="notebook-swatch mt-0.5 h-7 w-5 shrink-0"
                                :class="`cover-${item.cover}`"
                                aria-hidden="true"
                            />
                            <div class="min-w-0 text-sm">
                                <Link
                                    :href="`/assignments/${item.id}`"
                                    class="rounded-sm font-medium break-words outline-none after:absolute after:inset-0 focus-visible:underline focus-visible:underline-offset-4"
                                    >{{ item.title }}</Link
                                >
                                <p class="text-muted-foreground">
                                    {{ dateTime(item.due_date) }}
                                </p>
                                <p class="text-muted-foreground">
                                    {{ item.section_name }},
                                    {{ item.submitted_count }} of
                                    {{ item.students_count }} submitted
                                </p>
                            </div>
                        </li>
                    </ul>
                    <p
                        v-else
                        class="rounded-xl border border-dashed p-4 text-sm text-muted-foreground"
                    >
                        Nothing is due soon. Assignments with a deadline show
                        here.
                    </p>
                </section>

                <section
                    aria-labelledby="recent-title"
                    class="min-w-0 space-y-3"
                >
                    <h2 id="recent-title" class="font-semibold">
                        Latest submissions
                    </h2>
                    <ul
                        v-if="recentSubmissions.length"
                        class="divide-y rounded-xl border bg-card"
                    >
                        <li
                            v-for="item in recentSubmissions"
                            :key="item.id"
                            class="relative p-4 text-sm hover:bg-muted/50"
                        >
                            <Link
                                :href="`/submissions/${item.id}/grade`"
                                class="rounded-sm font-medium break-words outline-none after:absolute after:inset-0 focus-visible:underline focus-visible:underline-offset-4"
                                >{{ item.student }}</Link
                            >
                            <p class="break-words text-muted-foreground">
                                {{ item.title }}, {{ item.section_name }}
                            </p>
                            <p
                                v-if="item.submitted_at"
                                class="text-muted-foreground"
                            >
                                {{ dateTime(item.submitted_at) }}
                            </p>
                        </li>
                    </ul>
                    <p
                        v-else
                        class="rounded-xl border border-dashed p-4 text-sm text-muted-foreground"
                    >
                        No submissions yet.
                    </p>
                </section>
            </div>
        </div>
    </div>
</template>
