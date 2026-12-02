<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import axios from 'axios';
import { GraduationCap } from 'lucide-vue-next';
import { ref } from 'vue';

import FormField from '@/components/FormField.vue';
import PageHeader from '@/components/PageHeader.vue';
import SectionBackLink from '@/components/SectionBackLink.vue';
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

type Student = {
    id: string;
    student_no: string;
    first_name: string;
    last_name: string;
    email: string;
    course: string;
    year_level: number;
};

const props = defineProps<{
    student?: Student;
}>();

const sectionContextId = new URLSearchParams(
    usePage().url.split('?')[1] ?? '',
).get('section_id');
const studentBackHref = props.student && sectionContextId
    ? `/students/${props.student.id}?section_id=${encodeURIComponent(sectionContextId)}`
    : '/students';

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Dashboard',
                href: '/dashboard',
            },
            {
                title: 'Students',
                href: '/students',
            },
        ],
    },
});

const isEdit = !!props.student;

const form = ref({
    student_no: props.student?.student_no ?? '',
    first_name: props.student?.first_name ?? '',
    last_name: props.student?.last_name ?? '',
    email: props.student?.email ?? '',
    course: props.student?.course ?? '',
    year_level: props.student?.year_level?.toString() ?? '1',
});

const errors = ref<Record<string, string>>({});
const processing = ref(false);

function clearError(field: string) {
    if (errors.value[field]) {
        delete errors.value[field];
    }
}

async function submit() {
    if (processing.value) {
        return;
    }

    processing.value = true;
    errors.value = {};

    try {
        const response = isEdit
            ? await axios.put(
                `/students/update/${props.student!.id}`,
                form.value,
            )
            : await axios.post(
                '/students/store',
                form.value,
            );

        showApiToast(response);

        window.location.href = studentBackHref;
    } catch (error: any) {
        console.error('Failed to save student:', error);

        if (error.response?.status === 422) {
            errors.value = error.response.data.errors ?? {};
        } else {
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
            isEdit
                ? 'Edit Student'
                : 'Add Student'
        "
    />

    <div class="flex h-full flex-1 flex-col gap-6 p-3 sm:p-4 lg:p-6">

        <!-- Header -->
        <SectionBackLink
            class="-mb-3"
            :href="studentBackHref"
            :label="sectionContextId ? 'Back to Student' : 'Back to Students'"
        />
        <PageHeader
            :title="isEdit ? 'Edit Student' : 'Add Student'"
            :description="
                isEdit ? 'Update student information' : 'Register a new student'
            "
            :icon="GraduationCap"
        />

        <!-- Form -->
        <form
            @submit.prevent="submit"
            class="max-w-xl space-y-5 rounded-xl border bg-card p-6 shadow-sm"
        >

            <!-- Student Number -->
            <FormField
                id="student_no"
                label="Student Number"
                :error="errors.student_no"
                required
                v-slot="{ id, describedBy }"
            >
                <Input
                    :id="id"
                    :aria-describedby="describedBy"
                    :aria-invalid="Boolean(errors.student_no)"
                    v-model="form.student_no"
                    placeholder="e.g. 2023-00001"
                    required
                    :disabled="processing"
                    @input="clearError('student_no')"
                />
            </FormField>

            <!-- First Name + Last Name -->
            <div class="grid grid-cols-2 gap-4">

                <FormField
                    id="first_name"
                    label="First Name"
                    :error="errors.first_name"
                    required
                    v-slot="{ id, describedBy }"
                >
                    <Input
                        :id="id"
                        :aria-describedby="describedBy"
                        :aria-invalid="Boolean(errors.first_name)"
                        v-model="form.first_name"
                        placeholder="Juan"
                        required
                        :disabled="processing"
                        @input="clearError('first_name')"
                    />
                </FormField>

                <FormField
                    id="last_name"
                    label="Last Name"
                    :error="errors.last_name"
                    required
                    v-slot="{ id, describedBy }"
                >
                    <Input
                        :id="id"
                        :aria-describedby="describedBy"
                        :aria-invalid="Boolean(errors.last_name)"
                        v-model="form.last_name"
                        placeholder="Dela Cruz"
                        required
                        :disabled="processing"
                        @input="clearError('last_name')"
                    />
                </FormField>

            </div>

            <!-- Email -->
            <FormField
                id="email"
                label="Email Address"
                :error="errors.email"
                required
                v-slot="{ id, describedBy }"
            >
                <Input
                    :id="id"
                    :aria-describedby="describedBy"
                    :aria-invalid="Boolean(errors.email)"
                    type="email"
                    v-model="form.email"
                    placeholder="juan@school.edu.ph"
                    required
                    :disabled="processing"
                    @input="clearError('email')"
                />
            </FormField>

            <!-- Course + Year Level -->
            <div class="grid grid-cols-2 gap-4">

                <!-- Course -->
                <FormField
                    id="course"
                    label="Course / Program"
                    :error="errors.course"
                    required
                    v-slot="{ id, describedBy }"
                >
                    <Input
                        :id="id"
                        :aria-describedby="describedBy"
                        :aria-invalid="Boolean(errors.course)"
                        v-model="form.course"
                        placeholder="e.g. BSIT"
                        required
                        :disabled="processing"
                        @input="clearError('course')"
                    />
                </FormField>

                <!-- Year Level -->
                <FormField
                    id="year-level"
                    label="Year Level"
                    :error="errors.year_level"
                    v-slot="{ id, describedBy }"
                >
                    <Select
                        v-model="form.year_level"
                        :disabled="processing"
                        @update:model-value="clearError('year_level')"
                    >
                        <SelectTrigger
                            :id="id"
                            :aria-describedby="describedBy"
                            :aria-invalid="Boolean(errors.year_level)"
                        >
                            <SelectValue
                                placeholder="Select year"
                            />
                        </SelectTrigger>

                        <SelectContent>
                            <SelectItem value="1">
                                1st Year
                            </SelectItem>

                            <SelectItem value="2">
                                2nd Year
                            </SelectItem>

                            <SelectItem value="3">
                                3rd Year
                            </SelectItem>

                            <SelectItem value="4">
                                4th Year
                            </SelectItem>

                            <SelectItem value="5">
                                5th Year
                            </SelectItem>
                        </SelectContent>
                    </Select>
                </FormField>

            </div>

            <!-- Actions -->
            <div class="flex gap-3 border-t pt-5">

                <Button
                    type="submit"
                    :disabled="processing"
                >
                    {{
                        processing
                            ? 'Saving...'
                            : isEdit
                                ? 'Update Student'
                                : 'Add Student'
                    }}
                </Button>

                <Button
                    variant="outline"
                    type="button"
                    as-child
                    :disabled="processing"
                >
                    <Link :href="studentBackHref">
                        Cancel
                    </Link>
                </Button>

            </div>

        </form>
    </div>
</template>
