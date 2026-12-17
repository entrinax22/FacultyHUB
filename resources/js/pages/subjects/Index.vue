<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import axios from 'axios';
import {
    AlertCircle,
    BookMarked,
    Pencil,
    Plus,
    Search,
    Trash2,
} from 'lucide-vue-next';
import { computed, onMounted, ref } from 'vue';

import BaseTable from '@/components/BaseTable.vue';

import PageHeader from '@/components/PageHeader.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { confirmAction } from '@/composables/useConfirmDialog';

import {
    showApiToast,
    showApiError,
} from '@/lib/flashToast';

type Subject = {
    id: string;
    code: string;
    name: string;
    description: string | null;
    units: number;
    sections_count: number;
};

type Pagination = {
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
    has_more_pages: boolean;
    next_page_url: string | null;
    previous_page_url: string | null;
    first_page_url: string;
    last_page_url: string;
};

type SubjectsResponse = {
    success: boolean;
    message: string;
    data: Subject[];
    pagination: Pagination;
    filters: {
        search: string | null;
    };
};

const columns = [
    {
        key: 'code',
        label: 'Code',
    },
    {
        key: 'name',
        label: 'Name',
    },
    {
        key: 'units',
        label: 'Units',
        class: 'hidden text-center sm:table-cell',
        headerClass: 'text-center',
    },
    {
        key: 'sections_count',
        label: 'Sections',
        class: 'hidden text-center sm:table-cell',
        headerClass: 'text-center',
    },
    {
        key: 'actions',
        label: 'Actions',
        class: 'text-right',
        headerClass: 'text-right',
    },
];

const subjects = ref<Subject[]>([]);
const pagination = ref<Pagination | null>(null);

const search = ref('');

const loading = ref(false);
const error = ref<string | null>(null);
const deleting = ref<string | null>(null);

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Dashboard', href: '/dashboard' },
            { title: 'Subjects', href: '/subjects' },
        ],
    },
});

/**
 * Load subjects from API
 */
async function loadSubjects(
    page = 1,
    perPage?: number,
) {
    loading.value = true;
    error.value = null;

    try {
        const response = await axios.get<SubjectsResponse>(
            '/subjects/data',
            {
                params: {
                    page,

                    per_page:
                        perPage ??
                        pagination.value?.per_page ??
                        20,

                    search:
                        search.value ||
                        undefined,
                },
            },
        );

        if (response.data.success) {
            subjects.value = response.data.data;
            pagination.value = response.data.pagination;
        } else {
            error.value =
                response.data.message ||
                'Failed to load subjects.';
        }
    } catch (err: any) {
        console.error(
            'Failed to load subjects:',
            err,
        );

        error.value =
            err.response?.data?.message ||
            'Failed to load subjects. Please try again.';

        showApiError(err);
    } finally {
        loading.value = false;
    }
}

/**
 * Apply search filter
 */
function applyFilters() {
    loadSubjects(1);
}

/**
 * Change page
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

    loadSubjects(page);
}

/**
 * Change number of records per page
 */
function changePerPage(perPage: number) {
    loadSubjects(1, perPage);
}

/**
 * Delete subject
 */
const isAdmin = computed(() => usePage().props.auth.role === 'admin');

async function deleteSubject(id: string) {
    if (
        !(await confirmAction({
            title: 'Delete subject',
            message: 'Delete this subject?',
            confirmText: 'Delete',
            destructive: true,
        }))
    ) {
        return;
    }

    deleting.value = id;

    try {
        const response = await axios.delete(
            `/subjects/delete/${id}`,
        );

        showApiToast(response);

        if (response.data.success) {
            await loadSubjects(
                pagination.value?.current_page ?? 1,
                pagination.value?.per_page ?? 20,
            );
        }
    } catch (err: any) {
        console.error(
            'Failed to delete subject:',
            err,
        );

        showApiError(err);
    } finally {
        deleting.value = null;
    }
}

/**
 * Initial load
 */
onMounted(() => {
    loadSubjects();
});
</script>

<template>
    <Head title="Subjects" />

    <div class="flex h-full flex-1 flex-col gap-6 p-3 sm:p-4 lg:p-6">

        <PageHeader
            title="Subjects"
            :description="`${pagination?.total ?? 0} total subjects`"
            :icon="BookMarked"
        >
            <template #actions>
                <Button as-child>
                    <Link href="/subjects/create">
                        <Plus class="mr-2 h-4 w-4" />
                        New subject
                    </Link>
                </Button>
            </template>
        </PageHeader>

        <!-- Error -->
        <Alert v-if="error" variant="destructive">
            <AlertCircle />
            <AlertDescription>{{ error }}</AlertDescription>
        </Alert>

        <!-- Table -->
        <BaseTable
            title-key="name"
            :columns="columns"
            :data="subjects"
            :pagination="pagination ?? undefined"
            empty-text="No subjects found."
            :per-page-options="[10, 20, 25, 50, 100]"
            :loading="loading"
            @update:page="changePage"
            @update:per-page="changePerPage"
        >

            <!-- Toolbar -->
            <template #toolbar>
                <div class="flex w-full flex-wrap gap-3">

                    <!-- Search -->
                    <div class="relative min-w-48 flex-1">
                        <Search
                            class="absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2 text-muted-foreground"
                        />

                        <Input
                            v-model="search"
                            placeholder="Search code, name, or description…"
                            aria-label="Search subjects"
                            class="pl-9"
                            @keydown.enter="applyFilters"
                        />
                    </div>

                    <!-- Search Button -->
                    <Button
                        variant="outline"
                        :disabled="loading"
                        @click="applyFilters"
                    >
                        Search
                    </Button>

                </div>
            </template>

            <!-- Code -->
            <template #cell-code="{ row }">
                <Badge variant="outline">
                    {{ row.code }}
                </Badge>
            </template>

            <!-- Name -->
            <template #cell-name="{ row }">
                <div>
                    <p class="font-medium">
                        {{ row.name }}
                    </p>

                    <p
                        v-if="row.description"
                        class="line-clamp-1 text-xs text-muted-foreground"
                    >
                        {{ row.description }}
                    </p>
                </div>
            </template>

            <!-- Units -->
            <template #cell-units="{ row }">
                <span>
                    {{ row.units }}
                </span>
            </template>

            <!-- Sections -->
            <template #cell-sections_count="{ row }">
                <span>
                    {{ row.sections_count }}
                </span>
            </template>

            <!-- Actions -->
            <template #cell-actions="{ row }">
                <div class="flex justify-end gap-1">

                    <!-- Edit -->
                    <Button
                        v-if="isAdmin"
                        variant="ghost"
                        size="sm"
                        as-child
                    >
                        <Link
                            :href="`/subjects/edit/${row.id}`"
                            aria-label="Edit subject"
                        >
                            <Pencil class="h-4 w-4" />
                        </Link>
                    </Button>

                    <!-- Delete -->
                    <Button
                        v-if="isAdmin"
                        variant="ghost"
                        size="sm"
                        class="text-destructive hover:text-destructive"
                        :disabled="deleting === row.id"
                        aria-label="Delete subject"
                        @click="deleteSubject(row.id)"
                    >
                        <Trash2 class="h-4 w-4" />
                    </Button>

                </div>
            </template>

        </BaseTable>
    </div>
</template>