<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import axios from 'axios';
import {
    Plus,
    Trash2,
    Lock,
    BarChart2,
    Loader2,
    ClipboardList,
} from 'lucide-vue-next';
import { onMounted, ref } from 'vue';

import BaseTable from '@/components/BaseTable.vue';
import EmptyState from '@/components/EmptyState.vue';
import InputError from '@/components/InputError.vue';
import SectionBackLink from '@/components/SectionBackLink.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { confirmAction } from '@/composables/useConfirmDialog';
import { showApiToast, showApiError } from '@/lib/flashToast';

type Session = {
    id: string;
    section_id?: string;
    created_by?: string | null;
    date: string;
    topic: string | null;
    is_closed: boolean;
    records_count: number;
    present_count: number;
    absent_count: number;
    late_count: number;
};

type Section = {
    id: string;
    name: string;
    subject: {
        id: string;
        code: string;
        name: string;
    } | null;
    semester: {
        id: string;
        name: string;
        school_year: string;
    } | null;
};

type AttendanceData = {
    section: Section;
    sessions: Session[];
    student_count: number;
};

type AttendanceDataResponse = {
    success: boolean;
    message: string;
    data: AttendanceData;
};

const props = defineProps<{
    section: Section;
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Sections', href: '/sections' },
            { title: 'Attendance', href: '#' },
        ],
    },
});

const sessions = ref<Session[]>([]);
const studentCount = ref(0);

const loading = ref(true);

const sessionColumns = [
    { key: 'date', label: 'Date' },
    { key: 'topic', label: 'Topic' },
    { key: 'present_count', label: 'Present', align: 'center' as const },
    { key: 'late_count', label: 'Late', align: 'center' as const },
    { key: 'absent_count', label: 'Absent', align: 'center' as const },
    { key: 'rate', label: 'Rate', align: 'center' as const },
    { key: 'status', label: 'Status', align: 'center' as const },
    { key: 'actions', label: 'Actions', align: 'right' as const },
];
const submitting = ref(false);
const showForm = ref(false);

const form = ref({
    date: new Date().toISOString().slice(0, 10),
    topic: '',
});

const errors = ref<{
    date?: string;
    topic?: string;
}>({});

/*
|--------------------------------------------------------------------------
| Load attendance data
|--------------------------------------------------------------------------
*/

async function loadAttendance() {
    loading.value = true;

    try {
        const response = await axios.get<AttendanceDataResponse>(
            `/sections/${props.section.id}/attendance/data`,
        );

        const data = response.data.data;

        sessions.value = Array.isArray(data?.sessions)
            ? data.sessions
            : [];

        studentCount.value = Number(
            data?.student_count ?? 0,
        );
    } catch (error) {
        sessions.value = [];
        studentCount.value = 0;

        showApiError(error);
    } finally {
        loading.value = false;
    }
}

/*
|--------------------------------------------------------------------------
| Open attendance session
|--------------------------------------------------------------------------
*/

async function openSession() {
    if (submitting.value) {
        return;
    }

    submitting.value = true;
    errors.value = {};

    try {
        const response = await axios.post(
            `/sections/${props.section.id}/attendance`,
            {
                date: form.value.date,
                topic: form.value.topic || null,
            },
        );

        showApiToast(response);

        showForm.value = false;

        form.value = {
            date: new Date().toISOString().slice(0, 10),
            topic: '',
        };

        await loadAttendance();
    } catch (error: any) {
        if (error.response?.status === 422) {
            errors.value = error.response.data.errors ?? {};
        }

        showApiError(error);
    } finally {
        submitting.value = false;
    }
}

/*
|--------------------------------------------------------------------------
| Delete attendance session
|--------------------------------------------------------------------------
*/

async function deleteSession(sessionId: string) {
    if (
        !(await confirmAction({
            title: 'Delete session',
            message:
                'Delete this attendance session? All records will be removed.',
            confirmText: 'Delete',
            destructive: true,
        }))
    ) {
        return;
    }

    try {
        const response = await axios.delete(
            `/attendance-sessions/${sessionId}`,
        );

        showApiToast(response);

        await loadAttendance();
    } catch (error) {
        showApiError(error);
    }
}

/*
|--------------------------------------------------------------------------
| Close attendance session
|--------------------------------------------------------------------------
*/

async function closeSession(sessionId: string) {
    if (
        !(await confirmAction({
            title: 'Close session',
            message: 'Close this session? It will become read-only.',
            confirmText: 'Close session',
            destructive: true,
        }))
    ) {
        return;
    }

    try {
        const response = await axios.post(
            `/attendance-sessions/${sessionId}/close`,
        );

        showApiToast(response);

        await loadAttendance();
    } catch (error) {
        showApiError(error);
    }
}

/*
|--------------------------------------------------------------------------
| Attendance rate
|--------------------------------------------------------------------------
*/

function attendanceRate(session: Session): number {
    if (!studentCount.value) {
        return 0;
    }

    return Math.round(
        (
            (session.present_count + session.late_count) /
            studentCount.value
        ) * 100,
    );
}

/*
|--------------------------------------------------------------------------
| Average attendance
|--------------------------------------------------------------------------
*/

function averageAttendance(): number {
    if (!sessions.value.length) {
        return 0;
    }

    const total = sessions.value.reduce(
        (sum, session) =>
            sum + attendanceRate(session),
        0,
    );

    return Math.round(
        total / sessions.value.length,
    );
}

/*
|--------------------------------------------------------------------------
| Date formatting
|--------------------------------------------------------------------------
*/

function formatDate(date: string): string {
    return new Date(date).toLocaleDateString(
        'en-PH',
        {
            weekday: 'short',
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
    loadAttendance();
});
</script>

<template>
    <Head :title="`Attendance — ${section.name}`" />

    <div class="flex h-full flex-1 flex-col gap-6 p-3 sm:p-4 lg:p-6">

        <!-- Header -->
        <SectionBackLink
            class="-mb-3"
            :href="`/sections/show/${section.id}`"
            label="Back to Section"
        />
        <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
            <div class="flex min-w-0 flex-col gap-3 sm:flex-row sm:items-start">

                <div>
                <h1 class="text-2xl font-semibold">
                    Attendance
                </h1>

                <p class="text-sm text-muted-foreground">
                    {{ section.subject?.code ?? '—' }}
                    ·
                    {{ section.name }}
                    ·
                    {{ section.semester?.name ?? '—' }}
                </p>
                </div>
            </div>

            <div class="flex gap-2">

                <!-- Summary -->
                <Button
                    variant="outline"
                    size="sm"
                    as-child
                >
                    <Link
                        :href="`/sections/${section.id}/attendance/summary`"
                    >
                        <BarChart2 class="mr-1.5 h-4 w-4" />
                        Summary
                    </Link>
                </Button>

                <!-- Open Session -->
                <Button
                    size="sm"
                    @click="showForm = !showForm"
                >
                    <Plus class="mr-2 h-4 w-4" />
                    Open Session
                </Button>
            </div>
        </div>

        <!-- New Session Form -->
        <div
            v-if="showForm"
            class="space-y-4 rounded-xl border bg-muted/10 p-4"
        >
            <h2 class="text-sm font-medium">
                New Attendance Session
            </h2>

            <div class="flex flex-wrap gap-4">

                <!-- Date -->
                <div class="grid gap-1.5">
                    <Label
                        for="date"
                        class="text-xs"
                    >
                        Date
                    </Label>

                    <Input
                        id="date"
                        v-model="form.date"
                        type="date"
                        class="w-44"
                        required
                    />

                    <InputError
                        :message="errors.date"
                    />
                </div>

                <!-- Topic -->
                <div class="grid flex-1 gap-1.5">
                    <Label
                        for="topic"
                        class="text-xs"
                    >
                        Topic
                        <span class="text-muted-foreground">
                            (optional)
                        </span>
                    </Label>

                    <Input
                        id="topic"
                        v-model="form.topic"
                        placeholder="e.g. Introduction to Arrays"
                    />

                    <InputError
                        :message="errors.topic"
                    />
                </div>
            </div>

            <div class="flex gap-2">
                <Button
                    :disabled="submitting"
                    @click="openSession"
                >
                    {{
                        submitting
                            ? 'Opening...'
                            : 'Open Session'
                    }}
                </Button>

                <Button
                    variant="ghost"
                    :disabled="submitting"
                    @click="showForm = false"
                >
                    Cancel
                </Button>
            </div>

            <p class="text-xs text-muted-foreground">
                All enrolled students will be pre-marked as Present.
            </p>
        </div>

        <!-- Loading -->
        <div
            v-if="loading"
            class="flex items-center justify-center rounded-xl border p-12 text-sm text-muted-foreground"
        >
            <div class="flex items-center gap-2">
                <Loader2 class="h-4 w-4 animate-spin" />
                Loading attendance sessions...
            </div>
        </div>

        <template v-else>

            <!-- Stats -->
            <div
                v-if="sessions.length"
                class="grid grid-cols-3 gap-3"
            >
                <div class="rounded-xl border p-3 text-center">
                    <p class="text-2xl font-bold">
                        {{ sessions.length }}
                    </p>

                    <p class="text-xs text-muted-foreground">
                        Sessions
                    </p>
                </div>

                <div class="rounded-xl border p-3 text-center">
                    <p class="text-2xl font-bold">
                        {{ studentCount }}
                    </p>

                    <p class="text-xs text-muted-foreground">
                        Students
                    </p>
                </div>

                <div class="rounded-xl border p-3 text-center">
                    <p class="text-2xl font-bold text-green-600">
                        {{ averageAttendance() }}%
                    </p>

                    <p class="text-xs text-muted-foreground">
                        Avg. Attendance
                    </p>
                </div>
            </div>

            <!-- Session List -->
            <BaseTable
                :columns="sessionColumns"
                :data="sessions"
                :show-page-size="false"
                :show-pagination="false"
                caption="Attendance sessions"
                table-class="min-w-[720px]"
            >
                <template #empty>
                    <EmptyState
                        inset
                        :icon="ClipboardList"
                        title="No attendance sessions yet."
                        description="Open your first session above."
                    />
                </template>

                <template #cell-date="{ row }">
                    <span class="font-medium">{{ formatDate(row.date) }}</span>
                </template>

                <template #cell-topic="{ row }">
                    <span class="text-muted-foreground">{{
                        row.topic || '—'
                    }}</span>
                </template>

                <template #cell-present_count="{ row }">
                    <span class="font-medium text-green-600">{{
                        row.present_count
                    }}</span>
                </template>

                <template #cell-late_count="{ row }">
                    <span class="font-medium text-orange-500">{{
                        row.late_count
                    }}</span>
                </template>

                <template #cell-absent_count="{ row }">
                    <span class="font-medium text-red-600">{{
                        row.absent_count
                    }}</span>
                </template>

                <template #cell-rate="{ row }">
                    <div class="flex items-center justify-center gap-1.5">
                        <div
                            class="h-1.5 w-16 overflow-hidden rounded-full bg-muted"
                        >
                            <div
                                class="h-full rounded-full bg-green-500"
                                :style="{
                                    width: `${Math.min(attendanceRate(row), 100)}%`,
                                }"
                            />
                        </div>

                        <span class="text-xs">{{ attendanceRate(row) }}%</span>
                    </div>
                </template>

                <template #cell-status="{ row }">
                    <Badge :variant="row.is_closed ? 'secondary' : 'default'">
                        {{ row.is_closed ? 'Closed' : 'Open' }}
                    </Badge>
                </template>

                <template #cell-actions="{ row }">
                    <div class="flex justify-end gap-1">
                        <!-- Goes to the Inertia page, not the /data endpoint. -->
                        <Button variant="outline" size="sm" as-child>
                            <Link
                                :href="`/sections/${section.id}/attendance/${row.id}`"
                            >
                                {{ row.is_closed ? 'View' : 'Take Attendance' }}
                            </Link>
                        </Button>

                        <Button
                            v-if="!row.is_closed"
                            variant="ghost"
                            size="sm"
                            title="Close session"
                            :aria-label="`Close session on ${formatDate(row.date)}`"
                            @click="closeSession(row.id)"
                        >
                            <Lock class="h-4 w-4" />
                        </Button>

                        <Button
                            variant="ghost"
                            size="sm"
                            class="text-destructive hover:text-destructive"
                            title="Delete session"
                            :aria-label="`Delete session on ${formatDate(row.date)}`"
                            @click="deleteSession(row.id)"
                        >
                            <Trash2 class="h-4 w-4" />
                        </Button>
                    </div>
                </template>
            </BaseTable>
        </template>
    </div>
</template>
