<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import axios from 'axios';
import { CalendarDays } from 'lucide-vue-next';
import { ref } from 'vue';

import FormField from '@/components/FormField.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';


import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';

import {
    showApiToast,
    showApiError,
} from '@/lib/flashToast';

type Semester = {
    id: string;
    name: string;
    school_year: string;
    start_date: string;
    end_date: string;
};

type SemesterForm = {
    name: string;
    school_year: string;
    start_date: string;
    end_date: string;
};

const props = defineProps<{
    semester?: Semester;
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Dashboard', href: '/dashboard' },
            { title: 'Semesters', href: '/admin/semesters' },
        ],
    },
});

const semesterNames = [
    '1st Semester',
    '2nd Semester',
    'Summer',
];

const form = ref<SemesterForm>({
    name: props.semester?.name ?? '',
    school_year: props.semester?.school_year ?? '',
    start_date: props.semester?.start_date ?? '',
    end_date: props.semester?.end_date ?? '',
});

const errors = ref<Record<string, string>>({});
const processing = ref(false);

function clearErrors() {
    errors.value = {};
}

function getValidationErrors(error: any) {
    if (error.response?.status === 422) {
        errors.value =
            error.response.data.errors ?? {};
    }
}

async function submit() {
    clearErrors();

    processing.value = true;

    try {
        let response;

        if (props.semester) {
            response = await axios.put(
                `/admin/semesters/update/${props.semester.id}`,
                form.value,
            );
        } else {
            response = await axios.post(
                '/admin/semesters/store',
                form.value,
            );
        }

        showApiToast(response);

        if (response.data.success) {
            window.location.href =
                '/admin/semesters';
        }
    } catch (error: any) {
        console.error(
            'Failed to save semester:',
            error,
        );

        getValidationErrors(error);

        if (error.response?.status !== 422) {
            showApiError(error);
        }
    } finally {
        processing.value = false;
    }
}
</script>

<template>
    <Head
        :title="
            semester
                ? 'Edit Semester'
                : 'New Semester'
        "
    />

    <div class="flex h-full flex-1 flex-col gap-6 p-3 sm:p-4 lg:p-6">
        <PageHeader
            :title="semester ? 'Edit Semester' : 'New Semester'"
            :description="
                semester
                    ? 'Update semester details'
                    : 'Create a new academic semester'
            "
            :icon="CalendarDays"
        />

        <!-- Form card -->
        <form
            class="max-w-xl space-y-5 rounded-xl border bg-card p-6 shadow-sm"
            @submit.prevent="submit"
        >
            <!-- Semester Name -->
            <FormField
                id="name"
                label="Semester Name"
                :error="errors.name"
                required
                v-slot="{ id, describedBy }"
            >
                <Select
                    v-model="form.name"
                    required
                >
                    <SelectTrigger
                        :id="id"
                        :aria-describedby="describedBy"
                        :aria-invalid="Boolean(errors.name)"
                    >
                        <SelectValue
                            placeholder="Select semester"
                        />
                    </SelectTrigger>

                    <SelectContent>
                        <SelectItem
                            v-for="name in semesterNames"
                            :key="name"
                            :value="name"
                        >
                            {{ name }}
                        </SelectItem>
                    </SelectContent>
                </Select>
            </FormField>

            <!-- School Year -->
            <FormField
                id="school_year"
                label="School Year"
                :error="errors.school_year"
                required
                v-slot="{ id, describedBy }"
            >
                <Input
                    :id="id"
                    :aria-describedby="describedBy"
                    :aria-invalid="Boolean(errors.school_year)"
                    v-model="form.school_year"
                    placeholder="e.g. 2025-2026"
                    maxlength="20"
                    required
                />
            </FormField>

            <!-- Dates -->
            <div class="grid grid-cols-2 gap-4">
                <FormField
                    id="start_date"
                    label="Start Date"
                    :error="errors.start_date"
                    required
                    v-slot="{ id, describedBy }"
                >
                    <Input
                        :id="id"
                        :aria-describedby="describedBy"
                        :aria-invalid="Boolean(errors.start_date)"
                        v-model="form.start_date"
                        type="date"
                        required
                    />
                </FormField>

                <FormField
                    id="end_date"
                    label="End Date"
                    :error="errors.end_date"
                    required
                    v-slot="{ id, describedBy }"
                >
                    <Input
                        :id="id"
                        :aria-describedby="describedBy"
                        :aria-invalid="Boolean(errors.end_date)"
                        v-model="form.end_date"
                        type="date"
                        required
                    />
                </FormField>
            </div>

            <!-- Actions -->
            <div
                class="flex gap-3 border-t pt-5"
            >
                <Button
                    type="submit"
                    :disabled="processing"
                >
                    {{
                        processing
                            ? 'Saving...'
                            : semester
                              ? 'Update Semester'
                              : 'Create Semester'
                    }}
                </Button>

                <Button
                    variant="outline"
                    as-child
                >
                    <Link
                        href="/admin/semesters"
                    >
                        Cancel
                    </Link>
                </Button>
            </div>
        </form>
    </div>
</template>

