<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import axios from 'axios';
import { Eye, GraduationCap, Pencil, Plus, Trash2 } from 'lucide-vue-next';
import { computed, ref, onMounted } from 'vue';

import BaseTable from '@/components/BaseTable.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';

import { confirmAction } from '@/composables/useConfirmDialog';
import { showApiToast, showApiError } from '@/lib/flashToast';

type Student = {
    id: string;
    student_no: string;
    first_name: string;
    last_name: string;
    email: string;
    course: string;
    year_level: number;
    enrollments_count: number;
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

type StudentsResponse = {
    success: boolean;
    message: string;
    data: Student[];
    pagination: Pagination;
};

const columns = [
    {
        key: 'student_no',
        label: 'Student No.',
    },
    {
        key: 'name',
        label: 'Name',
    },
    {
        key: 'email',
        label: 'Email',
        class: 'hidden lg:table-cell',
    },
    {
        key: 'course_year',
        label: 'Course / Year',
        class: 'hidden md:table-cell',
    },
    {
        key: 'enrollments_count',
        label: 'Enrollments',
        class: 'hidden sm:table-cell',
        align: 'center',
    },
    {
        key: 'actions',
        label: 'Actions',
        align: 'right',
    },
];

const students = ref<Student[]>([]);
const pagination = ref<Pagination | null>(null);

const search = ref('');
const loading = ref(false);

let searchTimeout: ReturnType<typeof setTimeout> | null = null;

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Dashboard', href: '/dashboard' },
            { title: 'Students', href: '/students' },
        ],
    },
});

async function fetchStudents(
    page = 1,
    perPage = pagination.value?.per_page ?? 20,
) {
    loading.value = true;

    try {
        const response = await axios.get<StudentsResponse>('/students/data', {
            params: {
                page,
                per_page: perPage,
                search: search.value || undefined,
            },
        });

        students.value = response.data.data ?? [];
        pagination.value = response.data.pagination;
    } catch (error) {
        console.error('Failed to load students:', error);
        showApiError(error);
    } finally {
        loading.value = false;
    }
}

function changePage(page: number) {
    fetchStudents(page, pagination.value?.per_page ?? 20);
}

function changePerPage(perPage: number) {
    fetchStudents(1, perPage);
}

function handleSearch() {
    if (searchTimeout) {
        clearTimeout(searchTimeout);
    }

    searchTimeout = setTimeout(() => {
        fetchStudents(1, pagination.value?.per_page ?? 20);
    }, 300);
}

const isAdmin = computed(() => usePage().props.auth.role === 'admin');

async function deleteStudent(id: string, name: string) {
    if (
        !(await confirmAction({
            title: 'Remove student',
            message: `Remove ${name} from the system? This cannot be undone.`,
            confirmText: 'Remove',
            destructive: true,
        }))
    ) {
        return;
    }

    try {
        const response = await axios.delete(`/students/delete/${id}`);

        showApiToast(response);

        await fetchStudents(
            pagination.value?.current_page ?? 1,
            pagination.value?.per_page ?? 20,
        );
    } catch (error) {
        console.error('Student delete error:', error);
        showApiError(error);
    }
}

onMounted(() => {
    fetchStudents();
});
</script>

<template>
    <Head title="Students" />

    <div class="flex h-full flex-1 flex-col gap-6 p-3 sm:p-4 lg:p-6">
        <PageHeader
            title="Students"
            :description="
                pagination ? `${pagination.total} total students` : undefined
            "
            :icon="GraduationCap"
        >
            <template #actions>
                <Button as-child>
                    <Link href="/students/create">
                        <Plus class="mr-2 h-4 w-4" />
                        Add student
                    </Link>
                </Button>
            </template>
        </PageHeader>

        <!-- Table -->
        <BaseTable
            title-key="name"
            :columns="columns"
            :data="students"
            :pagination="pagination ?? undefined"
            empty-text="No students found."
            :per-page-options="[10, 20, 25, 50, 100]"
            :loading="loading"
            @update:page="changePage"
            @update:per-page="changePerPage"
        >
            <!-- Search -->
            <template #toolbar>
                <div class="w-full max-w-sm">
                    <Input
                        v-model="search"
                        placeholder="Search by name, ID, email, course..."
                        aria-label="Search students"
                        @input="handleSearch"
                    />
                </div>
            </template>

            <!-- Student Number -->
            <template #cell-student_no="{ row }">
                <span class="font-mono text-xs">
                    {{ row.student_no }}
                </span>
            </template>

            <!-- Name -->
            <template #cell-name="{ row }">
                <Link
                    :href="`/students/${row.id}`"
                    class="font-medium hover:underline"
                >
                    {{ row.last_name }}, {{ row.first_name }}
                </Link>
            </template>

            <!-- Email -->
            <template #cell-email="{ row }">
                <span class="text-muted-foreground">
                    {{ row.email }}
                </span>
            </template>

            <!-- Course / Year -->
            <template #cell-course_year="{ row }">
                <span class="text-muted-foreground">
                    {{ row.course }} — Year {{ row.year_level }}
                </span>
            </template>

            <!-- Enrollments -->
            <template #cell-enrollments_count="{ row }">
                <div class="text-center text-muted-foreground">
                    {{ row.enrollments_count }}
                </div>
            </template>

            <!-- Actions -->
            <template #cell-actions="{ row }">
                <div class="flex justify-end gap-1">
                    <!-- View -->
                    <Button variant="ghost" size="sm" as-child>
                        <Link
                            :href="`/students/${row.id}`"
                            aria-label="View student"
                        >
                            <Eye class="h-4 w-4" />
                        </Link>
                    </Button>

                    <!-- Edit -->
                    <Button v-if="isAdmin" variant="ghost" size="sm" as-child>
                        <Link
                            :href="`/students/edit/${row.id}`"
                            aria-label="Edit student"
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
                        aria-label="Delete student"
                        @click="
                            deleteStudent(
                                row.id,
                                `${row.first_name} ${row.last_name}`,
                            )
                        "
                    >
                        <Trash2 class="h-4 w-4" />
                    </Button>
                </div>
            </template>
        </BaseTable>
    </div>
</template>
