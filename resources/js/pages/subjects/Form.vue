<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import axios from 'axios';
import { BookMarked } from 'lucide-vue-next';
import { ref } from 'vue';

import FormField from '@/components/FormField.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';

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
};

const props = defineProps<{
    subject?: Subject;
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Dashboard', href: '/dashboard' },
            { title: 'Subjects', href: '/subjects' },
        ],
    },
});

/*
|--------------------------------------------------------------------------
| Form
|--------------------------------------------------------------------------
*/

const form = ref({
    code: props.subject?.code ?? '',
    name: props.subject?.name ?? '',
    description: props.subject?.description ?? '',
    units: props.subject?.units ?? 3,
});

/*
|--------------------------------------------------------------------------
| State
|--------------------------------------------------------------------------
*/

const processing = ref(false);

const errors = ref<{
    code?: string;
    name?: string;
    description?: string;
    units?: string;
}>({});

/*
|--------------------------------------------------------------------------
| Submit
|--------------------------------------------------------------------------
*/

async function submit() {
    processing.value = true;
    errors.value = {};

    try {
        let response;

        /*
        |--------------------------------------------------------------------------
        | Update
        |--------------------------------------------------------------------------
        */

        if (props.subject) {
            response = await axios.put(
                `/subjects/update/${props.subject.id}`,
                form.value
            );
        } else {

        /*
        |--------------------------------------------------------------------------
        | Create
        |--------------------------------------------------------------------------
        */

            response = await axios.post(
                '/subjects/store',
                form.value
            );
        }

        /*
        |--------------------------------------------------------------------------
        | API Response
        |--------------------------------------------------------------------------
        */

        showApiToast(response);

        if (response.data.success) {
            window.location.href = '/subjects';
        }

    } catch (error: any) {

        /*
        |--------------------------------------------------------------------------
        | Validation Error
        |--------------------------------------------------------------------------
        */

        if (error.response?.status === 422) {
            const validationErrors =
                error.response.data.errors ?? {};

            errors.value = {
                code: validationErrors.code?.[0],
                name: validationErrors.name?.[0],
                description: validationErrors.description?.[0],
                units: validationErrors.units?.[0],
            };

            return;
        }

        /*
        |--------------------------------------------------------------------------
        | Other API Error
        |--------------------------------------------------------------------------
        */

        console.error('SUBJECT FORM ERROR:', error);

        showApiError(error);

    } finally {
        processing.value = false;
    }
}
</script>

<template>
    <Head :title="subject ? 'Edit Subject' : 'New Subject'" />

    <div class="flex h-full flex-1 flex-col gap-6 p-3 sm:p-4 lg:p-6">

        <PageHeader
            :title="subject ? 'Edit Subject' : 'New Subject'"
            :description="
                subject
                    ? 'Update subject details'
                    : 'Add a new subject to the system'
            "
            :icon="BookMarked"
        />

        <!-- Form -->
        <form
            @submit.prevent="submit"
            class="max-w-xl space-y-5 rounded-xl border bg-card p-6 shadow-sm"
        >

            <!-- Subject Code -->
            <FormField
                id="code"
                label="Subject Code"
                :error="errors.code"
                required
                v-slot="{ id, describedBy }"
            >
                <Input
                    :id="id"
                    :aria-describedby="describedBy"
                    :aria-invalid="Boolean(errors.code)"
                    v-model="form.code"
                    placeholder="e.g. IT 224"
                    required
                />
            </FormField>

            <!-- Subject Name -->
            <FormField
                id="name"
                label="Subject Name"
                :error="errors.name"
                required
                v-slot="{ id, describedBy }"
            >
                <Input
                    :id="id"
                    :aria-describedby="describedBy"
                    :aria-invalid="Boolean(errors.name)"
                    v-model="form.name"
                    placeholder="e.g. Web Development"
                    required
                />
            </FormField>

            <!-- Description -->
            <FormField
                id="description"
                label="Description"
                hint="Optional"
                :error="errors.description"
                v-slot="{ id, describedBy }"
            >
                <textarea
                    :id="id"
                    :aria-describedby="describedBy"
                    :aria-invalid="Boolean(errors.description)"
                    v-model="form.description"
                    rows="3"
                    placeholder="Brief description of this subject"
                    class="flex min-h-[80px] w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-sm placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring"
                ></textarea>
            </FormField>

            <!-- Units -->
            <FormField
                id="units"
                label="Units"
                :error="errors.units"
                required
                class="max-w-[140px]"
                v-slot="{ id, describedBy }"
            >
                <Input
                    :id="id"
                    :aria-describedby="describedBy"
                    :aria-invalid="Boolean(errors.units)"
                    type="number"
                    v-model.number="form.units"
                    min="0.5"
                    max="10"
                    step="0.5"
                    required
                />
            </FormField>

            <!-- Buttons -->
            <div class="flex gap-3 border-t pt-5">

                <Button
                    type="submit"
                    :disabled="processing"
                >
                    {{
                        processing
                            ? 'Saving...'
                            : subject
                                ? 'Update Subject'
                                : 'Create Subject'
                    }}
                </Button>

                <Button
                    variant="outline"
                    as-child
                >
                    <Link href="/subjects">
                        Cancel
                    </Link>
                </Button>

            </div>
        </form>
    </div>
</template>
