<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import axios from 'axios';
import {
    ClipboardList,
    Copy,
    Eye,
    EyeOff,
    MoreHorizontal,
    Pencil,
    Plus,
    Search,
    Trash2,
} from 'lucide-vue-next';
import { onMounted, ref } from 'vue';

import CategoryBadge from '@/components/assignments/CategoryBadge.vue';
import StatusPill from '@/components/assignments/StatusPill.vue';
import BaseTable from '@/components/BaseTable.vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';
import SectionBackLink from '@/components/SectionBackLink.vue';
import CopyAssignmentDialog from '@/components/sections/CopyAssignmentDialog.vue';
import SectionStandings from '@/components/SectionStandings.vue';
import type { StandingRow } from '@/components/SectionStandings.vue';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';

import { confirmAction } from '@/composables/useConfirmDialog';
import { assignmentTypeLabel, dueInfo } from '@/lib/assignmentDisplay';
import { showApiToast, showApiError } from '@/lib/flashToast';

type Assignment = {
    id: string;
    title: string;
    type: 'essay' | 'mcq' | 'code' | 'mixed';
    period: 'midterm' | 'finals' | null;
    category: 'quiz' | 'exam' | 'activity' | 'project' | null;
    due_date: string | null;
    max_score: number;
    is_published: boolean;
    submissions_count: number;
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

type Pagination = {
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
    has_more_pages: boolean;
};

type AssignmentsResponse = {
    success: boolean;
    message: string;
    data: Assignment[];
    pagination: Pagination;
};

const props = defineProps<{
    section: Section;
    standings?: StandingRow[];
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Sections', href: '/sections' },
            { title: 'Assignments', href: '#' },
        ],
    },
});

/*
|--------------------------------------------------------------------------
| State
|--------------------------------------------------------------------------
*/

const assignments = ref<Assignment[]>([]);
const pagination = ref<Pagination | null>(null);

const search = ref('');
// The term the current results were loaded with (drives the empty state).
const appliedSearch = ref('');
const loading = ref(false);
const error = ref<string | null>(null);

/*
|--------------------------------------------------------------------------
| Table Columns
|--------------------------------------------------------------------------
*/

const columns = [
    { key: 'title', label: 'Assignment' },
    { key: 'due_date', label: 'Deadline', class: 'whitespace-nowrap' },
    {
        key: 'submissions_count',
        label: 'Submissions',
        class: 'hidden text-center md:table-cell',
    },
    {
        key: 'is_published',
        label: 'Status',
        class: 'hidden lg:table-cell',
    },
    {
        key: 'actions',
        label: 'Actions',
        class: 'text-right',
        headerClass: 'text-right',
    },
];

function dueTextClass(date: string | null): string {
    const tone = dueInfo(date).tone;

    if (tone === 'danger') {
        return 'font-medium text-red-600 dark:text-red-400';
    }

    return tone === 'warning'
        ? 'text-amber-700 dark:text-amber-300'
        : 'text-muted-foreground';
}

/*
|--------------------------------------------------------------------------
| Load Assignments
|--------------------------------------------------------------------------
*/

async function loadAssignments(page = 1, perPage?: number) {
    loading.value = true;
    error.value = null;

    try {
        const response = await axios.get<AssignmentsResponse>(
            `/sections/${props.section.id}/assignments/data`,
            {
                params: {
                    page,
                    per_page: perPage ?? pagination.value?.per_page ?? 20,
                    search: search.value || undefined,
                },
            },
        );

        if (response.data.success) {
            assignments.value = response.data.data;
            pagination.value = response.data.pagination;
            appliedSearch.value = search.value;
        } else {
            error.value =
                response.data.message || 'Failed to load assignments.';
        }
    } catch (err: any) {
        console.error('LOAD ASSIGNMENTS ERROR:', err);

        error.value =
            err.response?.data?.message ||
            'Failed to load assignments. Please try again.';
    } finally {
        loading.value = false;
    }
}

/*
|--------------------------------------------------------------------------
| Search & Pagination
|--------------------------------------------------------------------------
*/

function applyFilters() {
    loadAssignments(1);
}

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

    loadAssignments(page);
}

function changePerPage(perPage: number) {
    loadAssignments(1, perPage);
}

/*
|--------------------------------------------------------------------------
| Toggle Publish
|--------------------------------------------------------------------------
*/

async function togglePublish(assignment: Assignment) {
    if (
        assignment.is_published &&
        !(await confirmAction({
            title: 'Unpublish assignment',
            message: `Students will no longer see "${assignment.title}". Existing submissions are kept.`,
            confirmText: 'Unpublish',
        }))
    ) {
        return;
    }

    try {
        const response = await axios.post(
            `/assignments/${assignment.id}/toggle-publish`,
        );

        showApiToast(response);

        await loadAssignments(pagination.value?.current_page ?? 1);
    } catch (error) {
        console.error('TOGGLE ASSIGNMENT PUBLISH ERROR:', error);

        showApiError(error);
    }
}

const copying = ref<Assignment | null>(null);

/*
|--------------------------------------------------------------------------
| Delete Assignment
|--------------------------------------------------------------------------
*/

async function deleteAssignment(assignment: Assignment) {
    if (
        !(await confirmAction({
            title: 'Delete assignment',
            message: `Delete "${assignment.title}"? All submissions will be removed.`,
            confirmText: 'Delete',
            destructive: true,
        }))
    ) {
        return;
    }

    try {
        const response = await axios.delete(`/assignments/${assignment.id}`);

        showApiToast(response);

        const currentPage = pagination.value?.current_page ?? 1;
        const total = pagination.value?.total ?? 0;
        const perPage = pagination.value?.per_page ?? 20;

        const newLastPage = Math.max(
            1,
            Math.ceil(Math.max(total - 1, 0) / perPage),
        );

        await loadAssignments(Math.min(currentPage, newLastPage));
    } catch (error) {
        console.error('DELETE ASSIGNMENT ERROR:', error);

        showApiError(error);
    }
}

onMounted(() => {
    loadAssignments();
});
</script>

<template>
    <Head :title="`Assignments — ${section.name}`" />

    <div class="flex h-full flex-1 flex-col gap-5 p-3 sm:p-4 lg:p-6">
        <SectionBackLink
            class="-mb-2"
            :href="`/sections/show/${section.id}`"
            label="Back to Section"
        />

        <PageHeader
            title="Assignments"
            :description="`${section.subject.code} · ${section.name} · ${section.semester.name} ${section.semester.school_year}`"
        >
            <template #actions>
                <Button as-child>
                    <Link :href="`/sections/${section.id}/assignments/create`">
                        <Plus class="size-4" aria-hidden="true" />
                        New assignment
                    </Link>
                </Button>
            </template>
        </PageHeader>

        <BaseTable
            :columns="columns"
            :data="assignments"
            :pagination="pagination ?? undefined"
            caption="Assignments in this section"
            :per-page-options="[10, 20, 25, 50, 100]"
            :loading="loading"
            @update:page="changePage"
            @update:per-page="changePerPage"
        >
            <template #toolbar>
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
                            placeholder="Search by title"
                            aria-label="Search assignments"
                            class="pl-9"
                        />
                    </div>
                    <Button type="submit" variant="outline" :disabled="loading">
                        Search
                    </Button>
                </form>
            </template>

            <template #empty>
                <EmptyState
                    inset
                    :icon="ClipboardList"
                    :title="
                        appliedSearch
                            ? 'No assignments match your search.'
                            : 'No assignments yet'
                    "
                    :description="
                        appliedSearch
                            ? undefined
                            : 'Create a quiz, exam, activity or project for this section.'
                    "
                />
            </template>

            <!-- Assignment: title, category, kind and points -->
            <template #cell-title="{ row }">
                <div class="flex min-w-0 flex-col gap-1">
                    <Link
                        :href="`/assignments/${row.id}`"
                        class="font-medium break-words underline-offset-4 hover:underline focus-visible:underline"
                    >
                        {{ row.title }}
                    </Link>
                    <div
                        class="flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-muted-foreground"
                    >
                        <CategoryBadge :category="row.category" />
                        <span>{{ assignmentTypeLabel(row.type) }}</span>
                        <span v-if="row.period" class="capitalize"
                            >· {{ row.period }}</span
                        >
                        <span>· {{ row.max_score }} pts</span>
                        <span v-if="!row.is_published" class="lg:hidden"
                            >· Draft</span
                        >
                    </div>
                </div>
            </template>

            <template #cell-due_date="{ row }">
                <div class="flex flex-col gap-0.5">
                    <span>{{ dueInfo(row.due_date).full }}</span>
                    <span
                        v-if="row.due_date"
                        class="text-xs"
                        :class="dueTextClass(row.due_date)"
                    >
                        {{ dueInfo(row.due_date).label }}
                    </span>
                </div>
            </template>

            <template #cell-submissions_count="{ row }">
                <Link
                    :href="`/assignments/${row.id}`"
                    class="tabular-nums underline-offset-4 hover:underline"
                    :aria-label="`${row.submissions_count} submissions for ${row.title}`"
                >
                    {{ row.submissions_count }}
                </Link>
            </template>

            <template #cell-is_published="{ row }">
                <StatusPill :tone="row.is_published ? 'success' : 'neutral'">
                    {{ row.is_published ? 'Published' : 'Draft' }}
                </StatusPill>
            </template>

            <template #cell-actions="{ row }">
                <div class="flex justify-end gap-1">
                    <Button variant="outline" size="sm" as-child>
                        <Link :href="`/assignments/${row.id}`">Open</Link>
                    </Button>
                    <DropdownMenu>
                        <DropdownMenuTrigger as-child>
                            <Button
                                variant="ghost"
                                size="icon"
                                class="size-8"
                                :disabled="loading"
                                :aria-label="`More actions for ${row.title}`"
                            >
                                <MoreHorizontal class="size-4" />
                            </Button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="end" class="w-44">
                            <DropdownMenuItem as-child>
                                <Link
                                    :href="`/assignments/${row.id}/edit?back=assignments`"
                                >
                                    <Pencil class="size-4" />
                                    Edit
                                </Link>
                            </DropdownMenuItem>
                            <DropdownMenuItem @select="togglePublish(row)">
                                <EyeOff
                                    v-if="row.is_published"
                                    class="size-4"
                                />
                                <Eye v-else class="size-4" />
                                {{ row.is_published ? 'Unpublish' : 'Publish' }}
                            </DropdownMenuItem>
                            <DropdownMenuItem @select="copying = row">
                                <Copy class="size-4" />
                                Copy to sections
                            </DropdownMenuItem>
                            <DropdownMenuSeparator />
                            <DropdownMenuItem
                                variant="destructive"
                                @select="deleteAssignment(row)"
                            >
                                <Trash2 class="size-4" />
                                Delete
                            </DropdownMenuItem>
                        </DropdownMenuContent>
                    </DropdownMenu>
                </div>
            </template>

            <!-- Below 640px: one readable card per assignment -->
            <template #mobile-card="{ row }">
                <div class="flex items-start gap-2">
                    <div class="min-w-0 flex-1 space-y-1.5">
                        <Link
                            :href="`/assignments/${row.id}`"
                            class="block font-medium break-words underline-offset-4 hover:underline"
                        >
                            {{ row.title }}
                        </Link>
                        <div
                            class="flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-muted-foreground"
                        >
                            <CategoryBadge :category="row.category" />
                            <StatusPill
                                :tone="row.is_published ? 'success' : 'neutral'"
                            >
                                {{ row.is_published ? 'Published' : 'Draft' }}
                            </StatusPill>
                            <span>{{ assignmentTypeLabel(row.type) }}</span>
                        </div>
                        <p class="text-xs text-muted-foreground">
                            <span
                                :class="dueTextClass(row.due_date)"
                                :title="dueInfo(row.due_date).full"
                                >{{ dueInfo(row.due_date).label }}</span
                            >
                            · {{ row.submissions_count }} submission{{
                                row.submissions_count === 1 ? '' : 's'
                            }}
                            · {{ row.max_score }} pts
                        </p>
                    </div>
                    <DropdownMenu>
                        <DropdownMenuTrigger as-child>
                            <Button
                                variant="ghost"
                                size="icon"
                                class="-mr-2 size-9 shrink-0"
                                :disabled="loading"
                                :aria-label="`Actions for ${row.title}`"
                            >
                                <MoreHorizontal class="size-4" />
                            </Button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="end" class="w-44">
                            <DropdownMenuItem as-child>
                                <Link
                                    :href="`/assignments/${row.id}/edit?back=assignments`"
                                >
                                    <Pencil class="size-4" />
                                    Edit
                                </Link>
                            </DropdownMenuItem>
                            <DropdownMenuItem @select="togglePublish(row)">
                                <EyeOff
                                    v-if="row.is_published"
                                    class="size-4"
                                />
                                <Eye v-else class="size-4" />
                                {{ row.is_published ? 'Unpublish' : 'Publish' }}
                            </DropdownMenuItem>
                            <DropdownMenuItem @select="copying = row">
                                <Copy class="size-4" />
                                Copy to sections
                            </DropdownMenuItem>
                            <DropdownMenuSeparator />
                            <DropdownMenuItem
                                variant="destructive"
                                @select="deleteAssignment(row)"
                            >
                                <Trash2 class="size-4" />
                                Delete
                            </DropdownMenuItem>
                        </DropdownMenuContent>
                    </DropdownMenu>
                </div>
            </template>
        </BaseTable>

        <p v-if="error" class="text-sm text-destructive" role="alert">
            {{ error }}
        </p>

        <SectionStandings v-if="standings?.length" :rows="standings" />

        <CopyAssignmentDialog v-model="copying" :section-id="section.id" />
    </div>
</template>
