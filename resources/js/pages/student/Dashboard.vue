<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { BookOpen, CheckCircle2 } from 'lucide-vue-next';

import ClassNotebook from '@/components/ClassNotebook.vue';
import EmptyState from '@/components/EmptyState.vue';
import HomeBanner from '@/components/HomeBanner.vue';
import { Button } from '@/components/ui/button';

type Enrollment = {
    id: string;
    section: {
        id: string;
        name: string;
        cover: number;
        schedule: string | null;
        subject: { code: string; name: string } | null;
        faculty: { name: string } | null;
    };
};

type Todo = {
    id: string;
    title: string;
    category: string | null;
    due_date: string | null;
    in_progress: boolean;
    section_name: string | null;
    subject_code: string | null;
    cover: number;
};

type RecentGrade = {
    id: string;
    raw_score: number;
    max_score: number;
    assignment_title: string | null;
    subject_code: string | null;
    section_id: string | null;
};

type NewModule = {
    id: string;
    section_id: string;
    title: string;
    section_name: string | null;
    cover: number;
};

defineProps<{
    student: { first_name: string; last_name: string };
    enrollments: Enrollment[];
    todo: Todo[];
    todoCount: number;
    recentGrades: RecentGrade[];
    newModules: NewModule[];
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'My classes', href: '/my-sections' }],
    },
});

const DAY = 1000 * 60 * 60 * 24;

function isUrgent(item: Todo): boolean {
    return (
        item.in_progress ||
        (item.due_date !== null &&
            new Date(item.due_date).getTime() - Date.now() < DAY)
    );
}

function dueText(date: string | null): string {
    if (!date) {
        return 'No deadline';
    }

    return `Due ${new Date(date).toLocaleString([], {
        weekday: 'short',
        month: 'short',
        day: 'numeric',
        hour: 'numeric',
        minute: '2-digit',
    })}`;
}

function actionLabel(item: Todo): string {
    if (item.in_progress) {
        return 'Resume';
    }

    return item.category === 'exam' ? 'Start exam' : 'Start';
}
</script>

<template>
    <Head title="My classes" />

    <div class="stagger flex flex-1 flex-col gap-6">
        <HomeBanner
            :title="`Hi, ${student.first_name}`"
            :description="
                todoCount
                    ? 'Here is what needs your attention.'
                    : 'You are all caught up.'
            "
            :stats="[
                { label: 'to do', value: todoCount },
                {
                    label: enrollments.length === 1 ? 'class' : 'classes',
                    value: enrollments.length,
                },
            ]"
        />

        <div
            v-if="enrollments.length"
            class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_20rem] lg:items-start"
        >
            <!-- Open work, running exams first -->
            <section aria-labelledby="todo-title" class="min-w-0 space-y-3">
                <h2 id="todo-title" class="font-semibold">To do</h2>

                <ul v-if="todo.length" class="divide-y rounded-xl border bg-card">
                    <li
                        v-for="item in todo"
                        :key="item.id"
                        class="flex flex-wrap items-center gap-3 p-4"
                    >
                        <span
                            class="notebook-swatch h-8 w-6 shrink-0"
                            :class="`cover-${item.cover}`"
                            aria-hidden="true"
                        />
                        <div class="min-w-0 flex-1 basis-44">
                            <p class="font-medium break-words">
                                {{ item.title }}
                            </p>
                            <p class="text-sm text-muted-foreground">
                                {{ item.subject_code }}, {{ item.section_name }}
                            </p>
                            <p
                                class="text-sm"
                                :class="
                                    isUrgent(item)
                                        ? 'font-medium text-destructive'
                                        : 'text-muted-foreground'
                                "
                            >
                                <template v-if="item.in_progress"
                                    >In progress. </template
                                >{{ dueText(item.due_date) }}
                            </p>
                        </div>
                        <Button
                            :variant="item.in_progress ? 'default' : 'outline'"
                            class="min-h-11 w-full sm:min-h-10 sm:w-auto"
                            as-child
                        >
                            <Link
                                :href="`/assignments/${item.id}/submit`"
                                :aria-label="`${actionLabel(item)}: ${item.title}`"
                            >
                                {{ actionLabel(item) }}
                            </Link>
                        </Button>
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
                    Nothing to do. New work from your teachers will show here.
                </p>

                <p
                    v-if="todoCount > todo.length"
                    class="text-sm text-muted-foreground"
                >
                    {{ todoCount - todo.length }} more in your classes below.
                </p>
            </section>

            <div class="grid min-w-0 gap-6 sm:grid-cols-2 lg:grid-cols-1">
            <section
                aria-labelledby="modules-title"
                class="min-w-0 space-y-3"
            >
                <h2 id="modules-title" class="font-semibold">Modules to read</h2>
                <ul
                    v-if="newModules.length"
                    class="divide-y rounded-xl border bg-card"
                >
                    <li
                        v-for="item in newModules"
                        :key="item.id"
                        class="relative flex gap-3 p-4 text-sm hover:bg-muted/50"
                    >
                        <span
                            class="notebook-swatch mt-0.5 h-7 w-5 shrink-0"
                            :class="`cover-${item.cover}`"
                            aria-hidden="true"
                        />
                        <div class="min-w-0">
                            <Link
                                :href="`/my-sections/${item.section_id}/modules/${item.id}`"
                                class="rounded-sm font-medium break-words outline-none after:absolute after:inset-0 focus-visible:underline focus-visible:underline-offset-4"
                                >{{ item.title }}</Link
                            >
                            <p class="text-muted-foreground">
                                {{ item.section_name }}
                            </p>
                        </div>
                    </li>
                </ul>
                <p
                    v-else
                    class="rounded-xl border border-dashed p-4 text-sm text-muted-foreground"
                >
                    No new modules to read.
                </p>
            </section>

            <section
                aria-labelledby="grades-title"
                class="min-w-0 space-y-3"
            >
                <h2 id="grades-title" class="font-semibold">New grades</h2>
                <p
                    v-if="!recentGrades.length"
                    class="rounded-xl border border-dashed p-4 text-sm text-muted-foreground"
                >
                    No grades released in the last 7 days.
                </p>
                <ul v-else class="divide-y rounded-xl border bg-card">
                    <li
                        v-for="grade in recentGrades"
                        :key="grade.id"
                        class="relative flex items-center justify-between gap-3 p-4 hover:bg-muted/50"
                    >
                        <div class="min-w-0">
                            <Link
                                :href="
                                    grade.section_id
                                        ? `/my-sections/${grade.section_id}/grades`
                                        : '/my-sections'
                                "
                                class="block rounded-sm font-medium break-words outline-none after:absolute after:inset-0 focus-visible:underline focus-visible:underline-offset-4"
                            >
                                {{ grade.assignment_title ?? 'Grade' }}
                            </Link>
                            <p class="text-sm text-muted-foreground">
                                {{ grade.subject_code }}
                            </p>
                        </div>
                        <p class="shrink-0 tabular-nums">
                            <span class="text-lg font-semibold">{{
                                grade.raw_score
                            }}</span>
                            <span class="text-sm text-muted-foreground">
                                / {{ grade.max_score }}</span
                            >
                        </p>
                    </li>
                </ul>
            </section>
            </div>
        </div>

        <section aria-labelledby="classes-title" class="space-y-3">
            <h2 id="classes-title" class="font-semibold">Classes</h2>

            <EmptyState
                v-if="enrollments.length === 0"
                :icon="BookOpen"
                title="You have not joined a class yet"
                description="Find your class and enroll to see its modules and assignments."
            >
                <Button as-child>
                    <Link href="/my-sections/browse">Browse classes</Link>
                </Button>
            </EmptyState>

            <div v-else class="grid min-w-0 gap-4 sm:grid-cols-2 xl:grid-cols-3">
                <ClassNotebook
                    v-for="{ id, section } in enrollments"
                    :key="id"
                    :name="section.subject?.name ?? section.name"
                    :subject-code="section.subject?.code ?? null"
                    :subject-name="section.name"
                    :cover="section.cover"
                    :href="`/my-sections/${section.id}/assignments`"
                >
                    <div class="text-sm text-muted-foreground">
                        <p v-if="section.faculty">{{ section.faculty.name }}</p>
                        <p v-if="section.schedule">{{ section.schedule }}</p>
                    </div>
                    <div class="mt-auto flex flex-wrap gap-2">
                        <Button variant="outline" class="min-h-11 sm:min-h-10" as-child>
                            <Link
                                :href="`/my-sections/${section.id}/assignments`"
                                >Assignments</Link
                            >
                        </Button>
                        <Button variant="outline" class="min-h-11 sm:min-h-10" as-child>
                            <Link :href="`/my-sections/${section.id}`"
                                >Modules</Link
                            >
                        </Button>
                        <Button variant="outline" class="min-h-11 sm:min-h-10" as-child>
                            <Link :href="`/my-sections/${section.id}/grades`"
                                >Grades</Link
                            >
                        </Button>
                    </div>
                </ClassNotebook>
            </div>
        </section>
    </div>
</template>
