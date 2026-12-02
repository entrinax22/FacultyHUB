<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import axios from 'axios';
import { Layers } from 'lucide-vue-next';
import { reactive, ref } from 'vue';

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

import { showApiToast, showApiError } from '@/lib/flashToast';

type Semester = {
    id: string;
    name: string;
    school_year: string;
    is_active: boolean;
};

type Subject = {
    id: string;
    code: string;
    name: string;
};

type Section = {
    id: string;
    name: string;
    semester_id: string;
    subject_id: string;
    schedule: string | null;
    room: string | null;
};

type FormErrors = Record<string, string>;

const props = defineProps<{
    section?: Section;
    semesters: Semester[];
    subjects: Subject[];
}>();

const backToSection = Boolean(
    props.section &&
        new URLSearchParams(usePage().url.split('?')[1] ?? '').get('back') ===
            'section',
);
const sectionBackHref = backToSection
    ? `/sections/show/${props.section!.id}`
    : '/sections';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Dashboard', href: '/dashboard' },
            { title: 'Sections', href: '/sections' },
        ],
    },
});

/*
|--------------------------------------------------------------------------
| FORM
|--------------------------------------------------------------------------
*/
const form = reactive({
    name: props.section?.name ?? '',
    semester_id: props.section?.semester_id ?? '',
    subject_id: props.section?.subject_id ?? '',
    schedule: props.section?.schedule ?? '',
    room: props.section?.room ?? '',
});

const errors = ref<FormErrors>({});
const processing = ref(false);

/*
|--------------------------------------------------------------------------
| SUBMIT
|--------------------------------------------------------------------------
*/

async function submit() {
    processing.value = true;
    errors.value = {};

    try {
        let response;

        if (props.section) {
            response = await axios.put(
                `/sections/update/${props.section.id}`,
                form,
            );
        } else {
            response = await axios.post('/sections/store', form);
        }

        showApiToast(response);

        window.location.href = sectionBackHref;
    } catch (error: any) {
        if (error.response?.status === 422) {
            errors.value = error.response.data.errors ?? {};

            return;
        }

        console.error('Section save error:', error);
        showApiError(error);
    } finally {
        processing.value = false;
    }
}
</script>

<template>
    <Head :title="section ? 'Edit Section' : 'New Section'" />

    <div
        class="flex min-h-full flex-1 flex-col gap-5 p-3 sm:gap-6 sm:p-4 lg:p-6"
    >
        <!-- HEADER -->
        <SectionBackLink
            class="-mb-3"
            :href="sectionBackHref"
            :label="backToSection ? 'Back to Section' : 'Back to Sections'"
        />
        <PageHeader
            :title="section ? 'Edit Section' : 'New Section'"
            :description="
                section
                    ? 'Update section details'
                    : 'Create a new class section'
            "
            :icon="Layers"
        />

        <!-- FORM -->
        <form
            @submit.prevent="submit"
            class="w-full max-w-xl space-y-5 rounded-xl border bg-card p-4 shadow-sm sm:p-6"
        >
            <!-- SECTION NAME -->
            <FormField
                id="name"
                label="Section Name"
                :error="errors.name"
                required
                v-slot="{ id, describedBy }"
            >
                <Input
                    :id="id"
                    :aria-describedby="describedBy"
                    :aria-invalid="Boolean(errors.name)"
                    v-model="form.name"
                    class="w-full"
                    placeholder="e.g. BSIT 2-A"
                    required
                />
            </FormField>

            <!-- SEMESTER -->
            <FormField
                id="semester-id"
                label="Semester"
                :error="errors.semester_id"
                required
                v-slot="{ id, describedBy }"
            >
                <Select v-model="form.semester_id" required>
                    <SelectTrigger
                        class="w-full"
                        :id="id"
                        :aria-describedby="describedBy"
                        :aria-invalid="Boolean(errors.semester_id)"
                    >
                        <SelectValue placeholder="Select a semester" />
                    </SelectTrigger>

                    <SelectContent>
                        <SelectItem
                            v-for="sem in semesters"
                            :key="sem.id"
                            :value="sem.id"
                        >
                            {{ sem.name }} {{ sem.school_year }}

                            <span
                                v-if="sem.is_active"
                                class="ml-1 text-xs text-green-600"
                            >
                                (Active)
                            </span>
                        </SelectItem>
                    </SelectContent>
                </Select>
            </FormField>

            <!-- SUBJECT -->
            <FormField
                id="subject-id"
                label="Subject"
                :error="errors.subject_id"
                required
                v-slot="{ id, describedBy }"
            >
                <Select v-model="form.subject_id" required>
                    <SelectTrigger
                        class="w-full"
                        :id="id"
                        :aria-describedby="describedBy"
                        :aria-invalid="Boolean(errors.subject_id)"
                    >
                        <SelectValue placeholder="Select a subject" />
                    </SelectTrigger>

                    <SelectContent>
                        <SelectItem
                            v-for="sub in subjects"
                            :key="sub.id"
                            :value="sub.id"
                        >
                            {{ sub.code }} — {{ sub.name }}
                        </SelectItem>
                    </SelectContent>
                </Select>
            </FormField>

            <!-- SCHEDULE / ROOM -->
            <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 sm:gap-4">
                <FormField
                    id="schedule"
                    label="Schedule"
                    hint="Optional"
                    :error="errors.schedule"
                    class="min-w-0"
                    v-slot="{ id, describedBy }"
                >
                    <Input
                        :id="id"
                        :aria-describedby="describedBy"
                        :aria-invalid="Boolean(errors.schedule)"
                        v-model="form.schedule"
                        class="w-full"
                        placeholder="e.g. MWF 1:00–2:30 PM"
                    />
                </FormField>

                <FormField
                    id="room"
                    label="Room"
                    hint="Optional"
                    :error="errors.room"
                    class="min-w-0"
                    v-slot="{ id, describedBy }"
                >
                    <Input
                        :id="id"
                        :aria-describedby="describedBy"
                        :aria-invalid="Boolean(errors.room)"
                        v-model="form.room"
                        class="w-full"
                        placeholder="e.g. Room 301"
                    />
                </FormField>
            </div>

            <!-- ACTIONS -->
            <div
                class="flex flex-col-reverse gap-2 border-t pt-5 sm:flex-row sm:gap-3"
            >
                <Button
                    type="submit"
                    class="w-full sm:w-auto"
                    :disabled="processing"
                >
                    {{ section ? 'Update Section' : 'Create Section' }}
                </Button>

                <Button variant="outline" class="w-full sm:w-auto" as-child>
                    <Link :href="sectionBackHref"> Cancel </Link>
                </Button>
            </div>
        </form>
    </div>
</template>
