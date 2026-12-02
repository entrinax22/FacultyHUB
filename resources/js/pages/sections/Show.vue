<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import axios from 'axios';

import {
    Plus,
    Trash2,
    Search,
    Layers,
    ClipboardList,
    BarChart2,
    CalendarCheck,
    X,
    Loader2,
} from 'lucide-vue-next';
import { computed, nextTick, onMounted, ref } from 'vue';

import BaseTable from '@/components/BaseTable.vue';

import PageHeader from '@/components/PageHeader.vue';
import SectionBackLink from '@/components/SectionBackLink.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { Textarea } from '@/components/ui/textarea';

import { confirmAction } from '@/composables/useConfirmDialog';
import {
    showApiToast,
    showApiError,
} from '@/lib/flashToast';

/*
|--------------------------------------------------------------------------
| Types
|--------------------------------------------------------------------------
*/

type Student = {
    id: string;
    name?: string | null;
    email: string;

    student_no?: string | null;
    first_name?: string | null;
    last_name?: string | null;
    course?: string | null;
    year_level?: number | null;
};

type Enrollment = {
    id: string;
    status?: string | null;
    student: Student;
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

type Section = {
    id: string;
    name: string;
    schedule: string | null;
    room: string | null;
    enrollments_count: number;

    semester: {
        id: string;
        name: string;
        school_year: string;
        is_active?: boolean;
    };

    subject: {
        id: string;
        code: string;
        name: string;
    };

    faculty: {
        id: string;
        name: string;
        email?: string;
    };

    enrollments: Enrollment[];
};

type SearchResult = {
    id: string;
    student_no: string;
    first_name: string;
    last_name: string;
    course: string;
    year_level: number;
};

type SectionDataResponse = {
    success: boolean;
    message: string;
    data: Section;
    pagination: Pagination | null;
    filters: {
        search: string | null;
    };
};

type StudentSearchResponse = {
    success: boolean;
    message?: string;
    data: SearchResult[];
};

/*
|--------------------------------------------------------------------------
| Props
|--------------------------------------------------------------------------
*/

const props = defineProps<{
    sectionId: string;
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Dashboard',
                href: '/dashboard',
            },
            {
                title: 'Sections',
                href: '/sections',
            },
        ],
    },
});

/*
|--------------------------------------------------------------------------
| BaseTable Columns
|--------------------------------------------------------------------------
*/

const columns = [
    {
        key: 'student_no',
        label: 'Student No.',
    },
    {
        key: 'student',
        label: 'Student',
    },
    {
        key: 'email',
        label: 'Email',
        class: 'hidden lg:table-cell',
    },
    {
        key: 'course',
        label: 'Course',
        class: 'hidden md:table-cell',
    },
    {
        key: 'year_level',
        label: 'Year',
        class: 'hidden sm:table-cell',
    },
    {
        key: 'status',
        label: 'Status',
    },
    {
        key: 'actions',
        label: 'Actions',
        class: 'text-right',
        headerClass: 'text-right',
    },
];

/*
|--------------------------------------------------------------------------
| State
|--------------------------------------------------------------------------
*/

const section = ref<Section | null>(null);
const enrollments = ref<Enrollment[]>([]);
const loading = ref(true);

/*
|--------------------------------------------------------------------------
| Pagination
|--------------------------------------------------------------------------
*/

const pagination = ref<Pagination>({
    current_page: 1,
    last_page: 1,
    per_page: 20,
    total: 0,
    from: null,
    to: null,
    has_more_pages: false,
    next_page_url: null,
    previous_page_url: null,
    first_page_url: '',
    last_page_url: '',
});

/*
|--------------------------------------------------------------------------
| Roster Search
|--------------------------------------------------------------------------
*/

const rosterSearch = ref('');

/*
|--------------------------------------------------------------------------
| Enrollment Tabs
|--------------------------------------------------------------------------
*/

type EnrollTab = 'single' | 'bulk';

const enrollTab = ref<EnrollTab>('single');

function setEnrollTab(value: string | number) {
    if (value === 'single' || value === 'bulk') {
        enrollTab.value = value;
    }
}

/*
|--------------------------------------------------------------------------
| Single Enrollment
|--------------------------------------------------------------------------
*/

const studentNo = ref('');
const enrollError = ref('');
const enrolling = ref(false);

/*
|--------------------------------------------------------------------------
| Bulk Enrollment
|--------------------------------------------------------------------------
*/

const bulkStudentNos = ref('');
const bulkError = ref('');
const bulkEnrolling = ref(false);

/*
|--------------------------------------------------------------------------
| Student Search
|--------------------------------------------------------------------------
*/

const searchQuery = ref('');
const searchResults = ref<SearchResult[]>([]);
const selectedStudent = ref<SearchResult | null>(null);
const showDropdown = ref(false);
const searchingStudents = ref(false);
const searchFailed = ref(false);
const activeIndex = ref(-1);

let searchTimer: ReturnType<typeof setTimeout> | null = null;
let searchRequestId = 0;

const listboxId = 'enroll-student-listbox';

function optionId(index: number): string {
    return `enroll-student-option-${index}`;
}

const listboxOpen = computed(
    () => showDropdown.value && searchResults.value.length > 0,
);

const activeDescendant = computed(() =>
    listboxOpen.value && activeIndex.value >= 0
        ? optionId(activeIndex.value)
        : undefined,
);

/*
| Polite status text for assistive technology: search progress, result
| counts, empty and failed searches, and the current selection.
*/
const searchStatus = computed(() => {
    if (selectedStudent.value) {
        return `Selected ${selectedStudent.value.last_name}, ${selectedStudent.value.first_name}.`;
    }

    if (!searchQuery.value.trim()) {
        return '';
    }

    if (searchingStudents.value) {
        return 'Searching students…';
    }

    if (!showDropdown.value) {
        return '';
    }

    if (searchFailed.value) {
        return 'Student search is unavailable. Try again.';
    }

    const count = searchResults.value.length;

    if (count === 0) {
        return 'No matching students found.';
    }

    return `${count} ${count === 1 ? 'student' : 'students'} found. Use the up and down arrow keys to choose, then press Enter.`;
});

/*
|--------------------------------------------------------------------------
| Student Display Helpers
|--------------------------------------------------------------------------
*/

function getStudentName(student: Student): string {
    if (student.name) {
        return student.name;
    }

    if (student.last_name || student.first_name) {
        return [
            student.last_name,
            student.first_name,
        ]
            .filter(Boolean)
            .join(', ');
    }

    return student.email || 'Unknown Student';
}

function getStudentNumber(student: Student): string {
    return student.student_no ?? '—';
}

function getStudentCourse(student: Student): string {
    return student.course ?? '—';
}

function getStudentYear(student: Student): string {
    return student.year_level
        ? `Year ${student.year_level}`
        : '—';
}

/*
|--------------------------------------------------------------------------
| Load Section
|--------------------------------------------------------------------------
*/

async function loadSection(
    page = 1,
    perPage?: number,
) {
    loading.value = true;

    try {
        const response =
            await axios.get<SectionDataResponse>(
                `/sections/data/${props.sectionId}`,
                {
                    params: {
                        page,
                        per_page:
                            perPage ??
                            pagination.value.per_page,
                        search:
                            rosterSearch.value.trim() ||
                            undefined,
                    },
                },
            );

        if (response.data.success) {
            section.value =
                response.data.data;

            enrollments.value =
                response.data.data.enrollments ?? [];

            if (response.data.pagination) {
                pagination.value =
                    response.data.pagination;
            }
        } else {
            showApiError(response.data.message);
        }
    } catch (error) {
        console.error(
            'Failed to load section:',
            error,
        );

        section.value = null;
        enrollments.value = [];

        showApiError(error);
    } finally {
        loading.value = false;
    }
}

/*
|--------------------------------------------------------------------------
| Roster Search
|--------------------------------------------------------------------------
*/

function applyRosterSearch() {
    loadSection(
        1,
        pagination.value.per_page,
    );
}

/*
|--------------------------------------------------------------------------
| Pagination
|--------------------------------------------------------------------------
*/

function handlePageChange(page: number) {
    if (
        page < 1 ||
        page > pagination.value.last_page ||
        page === pagination.value.current_page
    ) {
        return;
    }

    loadSection(
        page,
        pagination.value.per_page,
    );
}

function handlePerPageChange(
    perPage: number,
) {
    loadSection(
        1,
        perPage,
    );
}

/*
|--------------------------------------------------------------------------
| Student Search
|--------------------------------------------------------------------------
*/

function onSearchInput() {
    selectedStudent.value = null;
    studentNo.value = '';
    enrollError.value = '';
    activeIndex.value = -1;

    const q = searchQuery.value.trim();

    if (searchTimer) {
        clearTimeout(searchTimer);
    }

    if (!q) {
        searchRequestId++;
        searchResults.value = [];
        searchFailed.value = false;
        showDropdown.value = false;
        searchingStudents.value = false;

        return;
    }

    searchingStudents.value = true;

    searchTimer = setTimeout(
        async () => {
            // Ignore responses that arrive after a newer search started.
            const requestId = ++searchRequestId;

            try {
                const response =
                    await axios.get<StudentSearchResponse>(
                        `/sections/${props.sectionId}/students/search`,
                        {
                            params: {
                                q,
                            },
                        },
                    );

                if (requestId !== searchRequestId) {
                    return;
                }

                searchResults.value =
                    response.data.data ?? [];
                searchFailed.value = false;
                showDropdown.value = true;
            } catch (error) {
                if (requestId !== searchRequestId) {
                    return;
                }

                console.error(
                    'Failed to search students:',
                    error,
                );

                searchResults.value = [];
                searchFailed.value = true;
                showDropdown.value = true;
            } finally {
                if (requestId === searchRequestId) {
                    searchingStudents.value = false;
                }
            }
        },
        250,
    );
}

function selectStudent(
    student: SearchResult,
) {
    selectedStudent.value = student;

    studentNo.value =
        student.student_no;

    searchQuery.value =
        `${student.student_no} — ${student.last_name}, ${student.first_name}`;

    showDropdown.value = false;
    activeIndex.value = -1;
}

function closeListbox() {
    showDropdown.value = false;
    activeIndex.value = -1;
}

function moveActive(step: 1 | -1) {
    const count = searchResults.value.length;

    // Once a student is chosen the field shows that student; the earlier
    // results are stale until the user edits the search again.
    if (!count || selectedStudent.value) {
        return;
    }

    if (!showDropdown.value) {
        showDropdown.value = true;
        activeIndex.value = step === 1 ? 0 : count - 1;
    } else {
        activeIndex.value =
            activeIndex.value < 0
                ? step === 1
                    ? 0
                    : count - 1
                : (activeIndex.value + step + count) % count;
    }

    nextTick(() => {
        document
            .getElementById(optionId(activeIndex.value))
            ?.scrollIntoView({ block: 'nearest' });
    });
}

/*
| Keyboard model follows the WAI-ARIA combobox pattern: focus stays in the
| input while aria-activedescendant points at the highlighted option.
*/
function onSearchKeydown(event: KeyboardEvent) {
    switch (event.key) {
        case 'ArrowDown':
            event.preventDefault();
            moveActive(1);
            break;
        case 'ArrowUp':
            event.preventDefault();
            moveActive(-1);
            break;
        case 'Enter':
            if (listboxOpen.value && activeIndex.value >= 0) {
                event.preventDefault();
                selectStudent(searchResults.value[activeIndex.value]);
            }

            break;
        case 'Escape':
            if (showDropdown.value) {
                event.preventDefault();
                closeListbox();
            } else if (searchQuery.value) {
                event.preventDefault();
                clearSelection();
            }

            break;
    }
}

/*
| Scrolling the highlighted option into view fires a synthetic mousemove
| under a resting pointer; only a pointer that actually moved may take over
| the keyboard highlight.
*/
function onOptionPointerMove(event: MouseEvent, index: number) {
    if (event.movementX === 0 && event.movementY === 0) {
        return;
    }

    activeIndex.value = index;
}

function onSearchBlur() {
    setTimeout(closeListbox, 150);
}

function onSearchFocus() {
    if (searchResults.value.length && !selectedStudent.value) {
        showDropdown.value = true;
    }
}

function clearSelection() {
    if (searchTimer) {
        clearTimeout(searchTimer);
        searchTimer = null;
    }

    searchRequestId++;
    selectedStudent.value = null;
    studentNo.value = '';
    searchQuery.value = '';
    searchResults.value = [];
    searchFailed.value = false;
    searchingStudents.value = false;
    enrollError.value = '';
    closeListbox();
}

function clearSelectionAndFocus() {
    clearSelection();
    nextTick(() => {
        document.getElementById('enroll-student-search')?.focus();
    });
}

/*
|--------------------------------------------------------------------------
| Single Enrollment
|--------------------------------------------------------------------------
*/

async function enrollStudent() {
    if (
        !section.value ||
        !selectedStudent.value
    ) {
        return;
    }

    enrollError.value = '';
    enrolling.value = true;

    try {
        const response = await axios.post(
            `/sections/${props.sectionId}/enroll`,
            {
                student_no: studentNo.value,
            },
        );

        showApiToast(response);

        clearSelection();

        await loadSection(
            1,
            pagination.value.per_page,
        );
    } catch (error: any) {
        console.error(
            'Failed to enroll student:',
            error,
        );

        if (
            error.response?.status === 422
        ) {
            enrollError.value =
                error.response.data.errors
                    ?.student_no?.[0] ??
                error.response.data.message ??
                'Unable to enroll student.';
        } else {
            showApiError(error);
        }
    } finally {
        enrolling.value = false;
    }
}

/*
|--------------------------------------------------------------------------
| Bulk Enrollment
|--------------------------------------------------------------------------
*/

async function submitBulk() {
    if (!section.value) {
        return;
    }

    if (!bulkStudentNos.value.trim()) {
        return;
    }

    bulkError.value = '';
    bulkEnrolling.value = true;

    try {
        const response = await axios.post(
            `/sections/${props.sectionId}/bulk-enroll`,
            {
                student_nos:
                    bulkStudentNos.value,
            },
        );

        showApiToast(response);

        bulkStudentNos.value = '';

        await loadSection(
            1,
            pagination.value.per_page,
        );
    } catch (error: any) {
        console.error(
            'Failed to bulk enroll students:',
            error,
        );

        if (
            error.response?.status === 422
        ) {
            bulkError.value =
                error.response.data.errors
                    ?.student_nos?.[0] ??
                error.response.data.message ??
                'Unable to enroll students.';
        } else {
            showApiError(error);
        }
    } finally {
        bulkEnrolling.value = false;
    }
}

/*
|--------------------------------------------------------------------------
| Unenroll
|--------------------------------------------------------------------------
*/

const unenrollingId =
    ref<string | null>(null);

async function unenroll(
    enrollment: Enrollment,
) {
    const studentName =
        getStudentName(
            enrollment.student,
        );

    if (
        !(await confirmAction({
            title: 'Remove student from section',
            message: `Remove ${studentName} from this section?`,
            confirmText: 'Remove',
            destructive: true,
        }))
    ) {
        return;
    }

    if (unenrollingId.value) {
        return;
    }

    unenrollingId.value =
        enrollment.id;

    try {
        const response =
            await axios.delete(
                `/enrollments/${enrollment.id}`,
            );

        showApiToast(response);

        await loadSection(
            pagination.value.current_page,
            pagination.value.per_page,
        );
    } catch (error) {
        console.error(
            'Failed to remove student:',
            error,
        );

        showApiError(error);
    } finally {
        unenrollingId.value = null;
    }
}

/*
|--------------------------------------------------------------------------
| Initial Load
|--------------------------------------------------------------------------
*/

onMounted(() => {
    loadSection();
});
</script>

<template>
    <Head
        :title="section?.name ?? 'Section'"
    />

    <!-- ============================================================= -->
    <!-- LOADING -->
    <!-- ============================================================= -->

    <div
        v-if="loading && !section"
        class="flex min-h-full flex-1 items-center justify-center p-6"
    >
        <div
            class="flex items-center gap-2 text-sm text-muted-foreground"
        >
            <Loader2
                class="h-4 w-4 animate-spin"
            />

            Loading section...
        </div>
    </div>

    <!-- ============================================================= -->
    <!-- CONTENT -->
    <!-- ============================================================= -->

    <div
        v-else-if="section"
        class="flex min-h-full flex-1 flex-col gap-5 p-3 sm:gap-6 sm:p-4 lg:p-6"
    >
        <SectionBackLink href="/sections" label="Back to Sections" class="-mb-2" />
        <PageHeader
            :title="section.name"
            :description="`${section.subject.code} - ${section.subject.name}`"
            class="[&_h1]:break-words [&_p]:break-words"
        >
            <template #actions>
                <Button variant="outline" size="sm" as-child>
                    <Link :href="`/sections/edit/${section.id}?back=section`">
                        Edit Section
                    </Link>
                </Button>
            </template>
        </PageHeader>

        <nav aria-label="Section navigation" class="flex flex-wrap items-center gap-2 border-b pb-3">
            <span aria-current="page" class="inline-flex min-h-10 items-center rounded-md bg-muted px-3 text-sm font-semibold text-foreground">
                Overview
            </span>
            <Button variant="outline" size="sm" as-child class="min-h-10">
                <Link :href="`/sections/${section.id}/modules`">
                    <Layers class="mr-1.5 size-4" aria-hidden="true" /> Modules
                </Link>
            </Button>
            <Button variant="outline" size="sm" as-child class="min-h-10">
                <Link :href="`/sections/${section.id}/assignments`">
                    <ClipboardList class="mr-1.5 size-4" aria-hidden="true" /> Assignments
                </Link>
            </Button>
            <Button variant="outline" size="sm" as-child class="min-h-10">
                <Link :href="`/sections/${section.id}/attendance`">
                    <CalendarCheck class="mr-1.5 size-4" aria-hidden="true" /> Attendance
                </Link>
            </Button>
            <Button variant="outline" size="sm" as-child class="min-h-10">
                <Link :href="`/sections/${section.id}/class-record`">
                    <BarChart2 class="mr-1.5 size-4" aria-hidden="true" /> Class Record
                </Link>
            </Button>
        </nav>

        <!-- ========================================================= -->
        <!-- SECTION INFO -->
        <!-- ========================================================= -->

        <div
            class="grid gap-4 rounded-xl border bg-card p-4 sm:grid-cols-2 lg:grid-cols-5"
        >
            <div class="min-w-0">
                <p
                    class="text-xs text-muted-foreground"
                >
                    Semester
                </p>

                <p class="truncate font-medium">
                    {{ section.semester.name }}
                </p>

                <p
                    class="text-xs text-muted-foreground"
                >
                    {{ section.semester.school_year }}
                </p>
            </div>

            <div
                v-if="section.schedule"
                class="min-w-0"
            >
                <p
                    class="text-xs text-muted-foreground"
                >
                    Schedule
                </p>

                <p
                    class="break-words font-medium"
                >
                    {{ section.schedule }}
                </p>
            </div>

            <div
                v-if="section.room"
                class="min-w-0"
            >
                <p
                    class="text-xs text-muted-foreground"
                >
                    Room
                </p>

                <p
                    class="break-words font-medium"
                >
                    {{ section.room }}
                </p>
            </div>

            <div class="min-w-0">
                <p
                    class="text-xs text-muted-foreground"
                >
                    Faculty
                </p>

                <p class="truncate font-medium">
                    {{ section.faculty.name }}
                </p>
            </div>

            <div class="min-w-0">
                <p
                    class="text-xs text-muted-foreground"
                >
                    Enrolled
                </p>

                <p class="font-medium">
                    {{ section.enrollments_count }}
                    student{{
                        section.enrollments_count !== 1
                            ? 's'
                            : ''
                    }}
                </p>
            </div>
        </div>

        <!-- ========================================================= -->
        <!-- ENROLL STUDENTS -->
        <!-- ========================================================= -->

        <section
            aria-labelledby="enroll-students-heading"
            class="space-y-4 rounded-xl border bg-card p-4 sm:p-5"
        >
            <Tabs
                :model-value="enrollTab"
                class="gap-4"
                @update:model-value="setEnrollTab"
            >
                <!-- Enrollment Header -->

                <div
                    class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between"
                >
                    <div class="space-y-1">
                        <h2 id="enroll-students-heading" class="font-semibold">
                            Enroll Students
                        </h2>

                        <p class="text-sm text-muted-foreground">
                            Add one student by search, or paste a list of
                            student numbers.
                        </p>
                    </div>

                    <TabsList
                        aria-label="Enrollment method"
                        class="grid w-full grid-cols-2 sm:w-auto"
                    >
                        <TabsTrigger value="single" class="px-3">
                            Single student
                        </TabsTrigger>

                        <TabsTrigger value="bulk" class="px-3">
                            Paste list
                        </TabsTrigger>
                    </TabsList>
                </div>

                <!-- ================================================= -->
                <!-- SINGLE ENROLL -->
                <!-- ================================================= -->

                <TabsContent value="single" class="space-y-1.5">
                    <Label for="enroll-student-search"> Student </Label>

                    <div class="flex flex-col gap-3 sm:flex-row sm:items-start">
                        <div class="relative min-w-0 flex-1">
                            <Search
                                class="pointer-events-none absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2 text-muted-foreground"
                                aria-hidden="true"
                            />

                            <Input
                                id="enroll-student-search"
                                v-model="searchQuery"
                                role="combobox"
                                aria-autocomplete="list"
                                :aria-expanded="listboxOpen"
                                :aria-controls="listboxId"
                                :aria-activedescendant="activeDescendant"
                                :aria-invalid="enrollError ? true : undefined"
                                :aria-describedby="
                                    enrollError
                                        ? 'enroll-student-hint enroll-student-error'
                                        : 'enroll-student-hint'
                                "
                                class="w-full pr-10 pl-9"
                                placeholder="e.g. 2020-00001 or Dela Cruz"
                                autocomplete="off"
                                spellcheck="false"
                                @input="onSearchInput"
                                @keydown="onSearchKeydown"
                                @blur="onSearchBlur"
                                @focus="onSearchFocus"
                            />

                            <!-- Searching / Clear -->

                            <Loader2
                                v-if="searchingStudents"
                                class="absolute top-1/2 right-3 h-4 w-4 -translate-y-1/2 animate-spin text-muted-foreground"
                                aria-hidden="true"
                            />

                            <button
                                v-else-if="searchQuery"
                                type="button"
                                class="absolute top-1/2 right-1.5 flex size-7 -translate-y-1/2 items-center justify-center rounded-md text-muted-foreground transition-colors hover:bg-muted hover:text-foreground focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none"
                                :aria-label="
                                    selectedStudent
                                        ? 'Clear selected student'
                                        : 'Clear search'
                                "
                                @click="clearSelectionAndFocus"
                            >
                                <X class="h-4 w-4" aria-hidden="true" />
                            </button>

                            <!-- Results -->

                            <ul
                                v-show="listboxOpen"
                                :id="listboxId"
                                role="listbox"
                                aria-label="Matching students"
                                class="absolute top-full left-0 z-50 mt-1 max-h-72 w-full overflow-y-auto rounded-xl border bg-popover p-1 text-popover-foreground shadow-lg"
                            >
                                <li
                                    v-for="(student, index) in searchResults"
                                    :id="optionId(index)"
                                    :key="student.id"
                                    role="option"
                                    :aria-selected="index === activeIndex"
                                    class="flex cursor-pointer flex-col gap-1 rounded-lg px-3 py-2.5 text-sm sm:flex-row sm:items-center sm:gap-3"
                                    :class="
                                        index === activeIndex
                                            ? 'bg-accent text-accent-foreground'
                                            : ''
                                    "
                                    @mousemove="onOptionPointerMove($event, index)"
                                    @mousedown.prevent="selectStudent(student)"
                                >
                                    <span
                                        class="shrink-0 font-mono text-xs whitespace-nowrap text-muted-foreground sm:min-w-24"
                                    >
                                        {{ student.student_no }}
                                    </span>

                                    <span class="font-medium">
                                        {{ student.last_name }},
                                        {{ student.first_name }}
                                    </span>

                                    <span
                                        class="text-xs text-muted-foreground sm:ml-auto"
                                    >
                                        {{ student.course }}
                                        · Year
                                        {{ student.year_level }}
                                    </span>
                                </li>
                            </ul>

                            <!-- No Results / Search Failed (announced via the status region) -->

                            <div
                                v-if="
                                    showDropdown &&
                                    !searchingStudents &&
                                    searchResults.length === 0 &&
                                    searchQuery.trim().length >= 1
                                "
                                aria-hidden="true"
                                class="absolute top-full left-0 z-50 mt-1 w-full rounded-xl border bg-popover px-4 py-3 text-sm shadow-lg"
                                :class="
                                    searchFailed
                                        ? 'text-destructive'
                                        : 'text-muted-foreground'
                                "
                            >
                                {{
                                    searchFailed
                                        ? 'Student search is unavailable. Try again.'
                                        : 'No matching students found.'
                                }}
                            </div>
                        </div>

                        <Button
                            class="w-full shrink-0 sm:w-auto"
                            :disabled="!selectedStudent || enrolling"
                            @click="enrollStudent"
                        >
                            <Loader2
                                v-if="enrolling"
                                class="mr-2 h-4 w-4 animate-spin"
                            />

                            <Plus v-else class="mr-2 h-4 w-4" />

                            {{ enrolling ? 'Enrolling...' : 'Enroll' }}
                        </Button>
                    </div>

                    <p
                        id="enroll-student-hint"
                        class="text-xs text-muted-foreground"
                    >
                        Type a student number or name, then choose a match.
                    </p>

                    <p
                        v-if="enrollError"
                        id="enroll-student-error"
                        role="alert"
                        class="text-sm text-destructive"
                    >
                        {{ enrollError }}
                    </p>

                    <p class="sr-only" role="status">
                        {{ searchStatus }}
                    </p>
                </TabsContent>

                <!-- ================================================= -->
                <!-- BULK ENROLL -->
                <!-- ================================================= -->

                <TabsContent value="bulk" class="space-y-1.5">
                    <Label for="bulk-student-nos"> Student numbers </Label>

                    <Textarea
                        id="bulk-student-nos"
                        v-model="bulkStudentNos"
                        rows="5"
                        spellcheck="false"
                        :aria-invalid="bulkError ? true : undefined"
                        :aria-describedby="
                            bulkError
                                ? 'bulk-student-nos-hint bulk-student-nos-error'
                                : 'bulk-student-nos-hint'
                        "
                        placeholder="2020-00001&#10;2020-00002&#10;2020-00003"
                        class="min-h-[120px] resize-y font-mono"
                    />

                    <p
                        id="bulk-student-nos-hint"
                        class="text-xs text-muted-foreground"
                    >
                        One student number per line, or separate them with
                        commas or semicolons.
                    </p>

                    <p
                        v-if="bulkError"
                        id="bulk-student-nos-error"
                        role="alert"
                        class="text-sm text-destructive"
                    >
                        {{ bulkError }}
                    </p>

                    <div class="pt-1.5">
                        <Button
                            class="w-full sm:w-auto"
                            :disabled="!bulkStudentNos.trim() || bulkEnrolling"
                            @click="submitBulk"
                        >
                            <Loader2
                                v-if="bulkEnrolling"
                                class="mr-2 h-4 w-4 animate-spin"
                            />

                            <Plus v-else class="mr-2 h-4 w-4" />

                            {{ bulkEnrolling ? 'Enrolling...' : 'Enroll All' }}
                        </Button>
                    </div>
                </TabsContent>
            </Tabs>
        </section>

        <!-- ========================================================= -->
        <!-- STUDENT LIST -->
        <!-- ========================================================= -->

        <BaseTable
            :columns="columns"
            :data="enrollments"
            :pagination="pagination ?? undefined"
            empty-text="No students enrolled yet."
            :per-page-options="[10, 20, 25, 50, 100]"
            :loading="loading"
            @update:page="handlePageChange"
            @update:per-page="handlePerPageChange"
        >
            <!-- ===================================================== -->
            <!-- TOOLBAR -->
            <!-- ===================================================== -->

            <template #toolbar>
                <div
                    class="flex w-full flex-wrap gap-3"
                >
                    <!-- Search -->

                    <div
                        class="relative min-w-48 flex-1"
                    >
                        <Search
                            class="absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2 text-muted-foreground"
                        />

                        <Input
                            v-model="rosterSearch"
                            placeholder="Search student..."
                            class="pl-9"
                            @keydown.enter="
                                applyRosterSearch
                            "
                        />
                    </div>

                    <!-- Search Button -->

                    <Button
                        variant="outline"
                        :disabled="loading"
                        @click="
                            applyRosterSearch
                        "
                    >
                        Search
                    </Button>
                </div>
            </template>

            <!-- ===================================================== -->
            <!-- STUDENT NUMBER -->
            <!-- ===================================================== -->

            <template
                #cell-student_no="{ row }"
            >
                <span
                    class="font-mono text-xs"
                >
                    {{
                        getStudentNumber(
                            row.student,
                        )
                    }}
                </span>
            </template>

            <!-- ===================================================== -->
            <!-- STUDENT -->
            <!-- ===================================================== -->

            <template
                #cell-student="{ row }"
            >
                <Link
                        :href="`/students/${row.student.id}?section_id=${encodeURIComponent(section.id)}`"
                    class="font-medium hover:underline"
                >
                    {{
                        getStudentName(
                            row.student,
                        )
                    }}
                </Link>
            </template>

            <!-- ===================================================== -->
            <!-- EMAIL -->
            <!-- ===================================================== -->

            <template
                #cell-email="{ row }"
            >
                <span
                    class="text-muted-foreground"
                >
                    {{ row.student.email }}
                </span>
            </template>

            <!-- ===================================================== -->
            <!-- COURSE -->
            <!-- ===================================================== -->

            <template
                #cell-course="{ row }"
            >
                <span>
                    {{
                        getStudentCourse(
                            row.student,
                        )
                    }}
                </span>
            </template>

            <!-- ===================================================== -->
            <!-- YEAR -->
            <!-- ===================================================== -->

            <template
                #cell-year_level="{ row }"
            >
                <span>
                    {{
                        getStudentYear(
                            row.student,
                        )
                    }}
                </span>
            </template>

            <!-- ===================================================== -->
            <!-- STATUS -->
            <!-- ===================================================== -->

            <template
                #cell-status="{ row }"
            >
                <Badge
                    :variant="
                        row.status === 'active'
                            ? 'default'
                            : 'secondary'
                    "
                    class="text-xs capitalize"
                >
                    {{
                        row.status ??
                        'active'
                    }}
                </Badge>
            </template>

            <!-- ===================================================== -->
            <!-- ACTIONS -->
            <!-- ===================================================== -->

            <template
                #cell-actions="{ row }"
            >
                <div class="text-right">
                    <Button
                        variant="ghost"
                        size="sm"
                        class="text-destructive hover:text-destructive"
                        :disabled="
                            unenrollingId ===
                            row.id
                        "
                        :aria-label="
                            `Remove ${getStudentName(row.student)}`
                        "
                        @click="
                            unenroll(row)
                        "
                    >
                        <Loader2
                            v-if="
                                unenrollingId ===
                                row.id
                            "
                            class="h-4 w-4 animate-spin"
                        />

                        <Trash2
                            v-else
                            class="h-4 w-4"
                        />
                    </Button>
                </div>
            </template>
        </BaseTable>
    </div>

    <!-- ============================================================= -->
    <!-- FAILED TO LOAD -->
    <!-- ============================================================= -->

    <div
        v-else
        class="flex min-h-full flex-1 items-center justify-center p-6"
    >
        <div
            class="rounded-xl border border-dashed p-8 text-center"
        >
            <p class="font-medium">
                Unable to load section.
            </p>

            <Button
                variant="outline"
                class="mt-4"
                @click="loadSection"
            >
                Try Again
            </Button>
        </div>
    </div>
</template>
