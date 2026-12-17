<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import axios from 'axios';

import {
    Save,
    Lock,
} from 'lucide-vue-next';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';

import ContentSkeleton from '@/components/ContentSkeleton.vue';
import SectionBackLink from '@/components/SectionBackLink.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';

import { confirmAction } from '@/composables/useConfirmDialog';
import {
    showApiToast,
    showApiError,
} from '@/lib/flashToast';

type Student = {
    id: string;
    student_no: string;
    first_name: string;
    last_name: string;
};

type AttendanceRecord = {
    id: string;
    student_id: string;
    status: string;
    remarks: string | null;
};

type AttendanceSession = {
    id: string;
    date: string;
    topic: string | null;
    is_closed: boolean;
};

type Section = {
    id: string;
    name: string;
    subject: {
        code: string;
        name: string;
    };
};

type StudentRow = {
    student: Student;
    record: AttendanceRecord | null;
};

type AttendanceSessionDataResponse = {
    success: boolean;
    message: string;
    data: {
        section: Section;
        session: AttendanceSession;
        students: StudentRow[];
        records: Record<string, AttendanceRecord>;
    };
};

const props = defineProps<{
    section: Section;
    session: AttendanceSession;
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Sections', href: '/sections' },
            { title: 'Attendance', href: '#' },
            { title: 'Session', href: '#' },
        ],
    },
});

/*
|--------------------------------------------------------------------------
| State
|--------------------------------------------------------------------------
*/

const savedMarks = ref('');

const students = ref<StudentRow[]>([]);

const loading = ref(true);
const saving = ref(false);
const bulkUpdating = ref(false);

const session = ref<AttendanceSession>(props.session);

/*
|--------------------------------------------------------------------------
| Attendance state
|--------------------------------------------------------------------------
*/

type StatusMap = Record<string, string>;
type RemarksMap = Record<string, string>;

const statuses = ref<StatusMap>({});
const remarks = ref<RemarksMap>({});

/*
|--------------------------------------------------------------------------
| Status options
|--------------------------------------------------------------------------
*/

const statusOptions = [
    {
        value: 'present',
        label: 'P',
        title: 'Present',
        color: 'bg-success text-success-foreground',
    },
    {
        value: 'late',
        label: 'L',
        title: 'Late',
        color: 'bg-warning text-warning-foreground',
    },
    {
        value: 'absent',
        label: 'A',
        title: 'Absent',
        color: 'bg-destructive text-destructive-foreground',
    },
    {
        value: 'excused',
        label: 'E',
        title: 'Excused',
        color: 'bg-info text-info-foreground',
    },
];

/*
|--------------------------------------------------------------------------
| Load session data
|--------------------------------------------------------------------------
*/

async function loadSession() {
    loading.value = true;

    try {
        const response =
            await axios.get<AttendanceSessionDataResponse>(
                `/sections/${props.section.id}/attendance/${props.session.id}/data`,
            );

        const data = response.data.data;

        students.value = Array.isArray(data?.students)
            ? data.students
            : [];

        if (data?.session) {
            session.value = data.session;
        }

        initializeAttendance();
    } catch (error) {
        students.value = [];

        showApiError(error);
    } finally {
        loading.value = false;
    }
}

/*
|--------------------------------------------------------------------------
| Initialize attendance state
|--------------------------------------------------------------------------
*/

function initializeAttendance() {
    const newStatuses: StatusMap = {};
    const newRemarks: RemarksMap = {};

    students.value.forEach((row) => {
        const studentId = row.student.id;

        newStatuses[studentId] =
            row.record?.status ?? 'present';

        newRemarks[studentId] =
            row.record?.remarks ?? '';
    });

    statuses.value = newStatuses;
    remarks.value = newRemarks;
    savedMarks.value = marks();
}

/** The marks as one string, to tell whether anything is unsaved. */
function marks(): string {
    return JSON.stringify([statuses.value, remarks.value]);
}

const isDirty = computed(
    () => !loading.value && !session.value.is_closed && marks() !== savedMarks.value,
);

/*
|--------------------------------------------------------------------------
| Leaving with unsaved marks
|--------------------------------------------------------------------------
*/

let leaving = false;

const stopGuard = router.on('before', (event) => {
    const visit = event.detail.visit;

    if (leaving || !isDirty.value || visit.prefetch) {
        return;
    }

    event.preventDefault();

    void confirmAction({
        title: 'Leave without saving?',
        message: 'Your attendance changes are not saved yet.',
        confirmText: 'Leave without saving',
        cancelText: 'Stay',
        destructive: true,
    }).then((confirmed) => {
        if (confirmed) {
            leaving = true;
            router.visit(visit.url);
        }
    });
});

function warnBeforeUnload(event: BeforeUnloadEvent) {
    if (isDirty.value) {
        event.preventDefault();
    }
}

onMounted(() => window.addEventListener('beforeunload', warnBeforeUnload));

onBeforeUnmount(() => {
    stopGuard();
    window.removeEventListener('beforeunload', warnBeforeUnload);
});

/*
|--------------------------------------------------------------------------
| Set individual status
|--------------------------------------------------------------------------
*/

function setStatus(
    studentId: string,
    status: string,
) {
    if (session.value.is_closed) {
        return;
    }

    statuses.value[studentId] = status;
}

/*
|--------------------------------------------------------------------------
| Mark all students
|--------------------------------------------------------------------------
*/

async function markAll(status: string) {
    if (
        session.value.is_closed ||
        bulkUpdating.value
    ) {
        return;
    }

    const title =
        statusOptions.find((option) => option.value === status)?.title ??
        status;

    if (
        !(await confirmAction({
            title: `Mark everyone ${title.toLowerCase()}?`,
            message:
                'This replaces the mark of every student in this session and saves right away. Remarks stay.',
            confirmText: `Mark all ${title.toLowerCase()}`,
        }))
    ) {
        return;
    }

    bulkUpdating.value = true;

    try {
        const response = await axios.post(
            `/attendance-sessions/${session.value.id}/mark-all`,
            {
                status,
            },
        );

        students.value.forEach((row) => {
            statuses.value[row.student.id] = status;
        });

        // Only the marks were saved; remarks typed meanwhile are still unsaved.
        const [, savedRemarks] = JSON.parse(savedMarks.value);
        savedMarks.value = JSON.stringify([statuses.value, savedRemarks]);

        showApiToast(response);
    } catch (error) {
        showApiError(error);
    } finally {
        bulkUpdating.value = false;
    }
}

/*
|--------------------------------------------------------------------------
| Save attendance
|--------------------------------------------------------------------------
*/

async function save(): Promise<boolean> {
    if (
        session.value.is_closed ||
        saving.value
    ) {
        return false;
    }

    saving.value = true;

    const records = students.value.map((row) => ({
        student_id: row.student.id,
        status:
            statuses.value[row.student.id] ??
            'present',
        remarks:
            remarks.value[row.student.id] ?? '',
    }));

    try {
        const response = await axios.post(
            `/attendance-sessions/${session.value.id}/bulk`,
            {
                records,
            },
        );

        showApiToast(response);

        await loadSession();

        return true;
    } catch (error) {
        showApiError(error);

        return false;
    } finally {
        saving.value = false;
    }
}

/*
|--------------------------------------------------------------------------
| Close session
|--------------------------------------------------------------------------
*/

async function closeSession() {
    if (session.value.is_closed) {
        return;
    }

    if (
        !(await confirmAction({
            title: 'Close session',
            message: isDirty.value
                ? 'Your changes will be saved, then the session becomes read-only.'
                : 'The session will become read-only.',
            confirmText: 'Close session',
            destructive: true,
        }))
    ) {
        return;
    }

    if (isDirty.value && !(await save())) {
        return;
    }

    try {
        const response = await axios.post(
            `/attendance-sessions/${session.value.id}/close`,
        );

        showApiToast(response);

        session.value.is_closed = true;
    } catch (error) {
        showApiError(error);
    }
}

/*
|--------------------------------------------------------------------------
| Summary
|--------------------------------------------------------------------------
*/

const summary = computed(() => {
    const counts = {
        present: 0,
        late: 0,
        absent: 0,
        excused: 0,
    };

    Object.values(statuses.value).forEach((status) => {
        if (
            status in counts
        ) {
            counts[
                status as keyof typeof counts
            ]++;
        }
    });

    return counts;
});

/*
|--------------------------------------------------------------------------
| Status button styling
|--------------------------------------------------------------------------
*/

function statusButtonClass(
    studentId: string,
    value: string,
): string {
    const active =
        statuses.value[studentId] === value;

    const option = statusOptions.find(
        (item) => item.value === value,
    );

    if (!option) {
        return 'bg-transparent text-muted-foreground border-input hover:bg-muted/40';
    }

    return active
        ? `${option.color} border-transparent`
        : 'bg-transparent text-muted-foreground border-input hover:bg-muted/40';
}

/*
|--------------------------------------------------------------------------
| Date formatting
|--------------------------------------------------------------------------
*/

function formatDate(
    date: string,
    long = false,
): string {
    return new Date(date).toLocaleDateString(
        'en-PH',
        long
            ? {
                  weekday: 'long',
                  month: 'long',
                  day: 'numeric',
                  year: 'numeric',
              }
            : {
                  month: 'short',
                  day: 'numeric',
                  year: 'numeric',
              },
    );
}

/*
|--------------------------------------------------------------------------
| Initial load
|--------------------------------------------------------------------------
*/

onMounted(() => {
    loadSession();
});
</script>

<template>
    <Head
        :title="`Attendance — ${formatDate(session.date)}`"
    />

    <div class="flex h-full flex-1 flex-col gap-4 p-3 sm:p-4 lg:p-6">

        <!-- Header -->
        <SectionBackLink
            class="-mb-3"
            :href="`/sections/${section.id}/attendance`"
            label="Back to attendance"
        />
        <div
            class="flex flex-wrap items-start justify-between gap-3"
        >
            <div class="flex items-start gap-3">



                <!-- Session information -->
                <div>
                    <h1
                        class="text-xl font-semibold sm:text-2xl"
                    >
                        {{
                            formatDate(
                                session.date,
                                true,
                            )
                        }}
                    </h1>

                    <p
                        v-if="session.topic"
                        class="text-sm text-muted-foreground"
                    >
                        {{ session.topic }}
                    </p>
                </div>
            </div>

            <!-- Header actions -->
            <div class="flex gap-2">

                <Badge
                    v-if="session.is_closed"
                    variant="secondary"
                >
                    Closed
                </Badge>

                <template v-else>
                    <Button
                        variant="outline"
                        size="sm"
                        :disabled="
                            saving ||
                            bulkUpdating
                        "
                        @click="closeSession"
                    >
                        <Lock
                            class="mr-1.5 h-4 w-4"
                        />
                        Close session
                    </Button>

                    <Button
                        size="sm"
                        class="hidden md:inline-flex"
                        :disabled="
                            saving ||
                            bulkUpdating
                        "
                        @click="save"
                    >
                        <Save
                            class="mr-1.5 h-4 w-4"
                        />

                        {{
                            saving
                                ? 'Saving…'
                                : 'Save attendance'
                        }}
                    </Button>
                </template>
            </div>
        </div>

        <!-- Loading -->
        <ContentSkeleton
            v-if="loading"
            label="Loading attendance"
        />

        <template v-else>

            <!-- Summary + bulk actions -->
            <div
                class="flex flex-wrap items-center gap-4"
            >
                <!-- Status counts -->
                <div
                    class="flex flex-wrap gap-3 text-sm"
                >
                    <span
                        class="flex items-center gap-1 text-success"
                    >
                        <span class="font-bold">
                            {{ summary.present }}
                        </span>
                        Present
                    </span>

                    <span
                        class="flex items-center gap-1 text-warning"
                    >
                        <span class="font-bold">
                            {{ summary.late }}
                        </span>
                        Late
                    </span>

                    <span
                        class="flex items-center gap-1 text-destructive"
                    >
                        <span class="font-bold">
                            {{ summary.absent }}
                        </span>
                        Absent
                    </span>

                    <span
                        class="flex items-center gap-1 text-info"
                    >
                        <span class="font-bold">
                            {{ summary.excused }}
                        </span>
                        Excused
                    </span>
                </div>

                <!-- Bulk actions -->
                <div
                    v-if="!session.is_closed"
                    class="ml-auto flex items-center gap-2"
                >
                    <span
                        class="text-xs text-muted-foreground"
                    >
                        Mark all:
                    </span>

                    <Button
                        v-for="option in statusOptions"
                        :key="option.value"
                        variant="outline"
                        size="sm"
                        class="min-h-9"
                        :disabled="
                            bulkUpdating ||
                            saving
                        "
                        @click="
                            markAll(option.value)
                        "
                    >
                        {{ option.title }}
                    </Button>
                </div>
            </div>

            <!-- Empty state -->
            <div
                v-if="students.length === 0"
                class="rounded-xl border border-dashed p-12 text-center text-sm text-muted-foreground"
            >
                No active students are enrolled
                in this section.
            </div>

            <!-- Attendance table -->
            <div
                v-else
                class="overflow-x-auto rounded-xl border"
            >
                <table class="w-full text-sm max-sm:block">
                    <thead
                        class="border-b bg-muted/50 max-sm:sr-only"
                    >
                        <tr>
                            <th
                                class="px-4 py-2.5 text-left font-medium text-muted-foreground"
                            >
                                #
                            </th>

                            <th
                                class="px-4 py-2.5 text-left font-medium text-muted-foreground"
                            >
                                Student
                            </th>

                            <th
                                class="px-4 py-2.5 text-center font-medium text-muted-foreground"
                            >
                                Status
                            </th>

                            <th
                                class="px-4 py-2.5 text-left font-medium text-muted-foreground"
                            >
                                Remarks
                            </th>
                        </tr>
                    </thead>

                    <tbody class="divide-y max-sm:block">
                        <tr
                            v-for="(row, index) in students"
                            :key="row.student.id"
                            class="transition-colors hover:bg-muted/20 max-sm:block max-sm:space-y-3 max-sm:p-4"
                            :class="{
                                'bg-destructive/5':
                                    statuses[
                                        row.student.id
                                    ] === 'absent',

                                'bg-warning/5':
                                    statuses[
                                        row.student.id
                                    ] === 'late',

                                'bg-info/5':
                                    statuses[
                                        row.student.id
                                    ] === 'excused',
                            }"
                        >
                            <!-- Number -->
                            <td
                                class="px-4 py-2 text-center text-xs text-muted-foreground max-sm:hidden"
                            >
                                {{ index + 1 }}
                            </td>

                            <!-- Student -->
                            <td class="px-4 py-2 max-sm:block max-sm:p-0">
                                <p class="font-medium">
                                    {{
                                        row.student.last_name
                                    }},
                                    {{
                                        row.student.first_name
                                    }}
                                </p>

                                <p
                                    class="font-mono text-xs text-muted-foreground"
                                >
                                    {{
                                        row.student.student_no
                                    }}
                                </p>
                            </td>

                            <!-- Status -->
                            <td class="px-4 py-2 max-sm:block max-sm:p-0">
                                <div
                                    class="flex gap-2 sm:justify-center sm:gap-1"
                                >
                                    <button
                                        v-for="option in statusOptions"
                                        :key="option.value"
                                        type="button"
                                        :title="option.title"
                                        :aria-label="`${option.title}: ${row.student.first_name} ${row.student.last_name}`"
                                        :aria-pressed="
                                            statuses[row.student.id] ===
                                            option.value
                                        "
                                        :disabled="
                                            session.is_closed ||
                                            saving ||
                                            bulkUpdating
                                        "
                                        class="size-11 rounded-md border text-sm font-bold outline-none transition-[color,background-color,border-color,scale] duration-[120ms] active:scale-90 focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:opacity-60 sm:size-9"
                                        :class="
                                            statusButtonClass(
                                                row.student.id,
                                                option.value,
                                            )
                                        "
                                        @click="
                                            setStatus(
                                                row.student.id,
                                                option.value,
                                            )
                                        "
                                    >
                                        {{ option.label }}
                                    </button>
                                </div>
                            </td>

                            <!-- Remarks -->
                            <td class="px-4 py-2 max-sm:block max-sm:p-0">
                                <Input
                                    v-model="
                                        remarks[
                                            row.student.id
                                        ]
                                    "
                                    :aria-label="`Remark for ${row.student.first_name} ${row.student.last_name}`"
                                    placeholder="Optional remark"
                                    :disabled="
                                        session.is_closed ||
                                        saving ||
                                        bulkUpdating
                                    "
                                    class="h-10 sm:h-9"
                                />
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <!-- Bottom save -->
            <div
                v-if="!session.is_closed"
                class="sticky bottom-16 flex flex-wrap items-center gap-3 border-t bg-background py-3 md:bottom-0"
            >
                <Button
                    :disabled="
                        saving ||
                        bulkUpdating ||
                        students.length === 0
                    "
                    @click="save"
                >
                    <Save
                        class="mr-1.5 h-4 w-4"
                    />

                    {{
                        saving
                            ? 'Saving…'
                            : 'Save attendance'
                    }}
                </Button>

                <p class="self-center text-sm text-muted-foreground">
                    <span
                        v-if="isDirty"
                        class="inline-block animate-drop font-medium text-foreground"
                        >You have unsaved changes.&nbsp;</span
                    >
                    P is present, L is late, A is absent, E is excused.
                </p>
            </div>
        </template>
    </div>
</template>
