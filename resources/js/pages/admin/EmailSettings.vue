<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import axios from 'axios';
import { Mail } from 'lucide-vue-next';
import { reactive, ref } from 'vue';
import FormActions from '@/components/FormActions.vue';
import FormSection from '@/components/FormSection.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { showApiError, showApiToast } from '@/lib/flashToast';

type Settings = {
    require_student_email_verification: boolean;
    require_password_change_code: boolean;
};

const props = defineProps<{ settings: Settings }>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Admin panel', href: '/admin' },
            { title: 'Email settings', href: '/admin/email-settings' },
        ],
    },
});

const options: { key: keyof Settings; label: string; help: string }[] = [
    {
        key: 'require_student_email_verification',
        label: 'Require students to verify their email',
        help: 'When on, students must verify before they can join or open a class and submit work. When off, no verification email is sent to students. Faculty and admins always verify.',
    },
    {
        key: 'require_password_change_code',
        label: 'Email a code for password changes',
        help: 'When off, only the current password is needed, and no password-changed alert is sent. Forgot password still works by email.',
    },
];

const form = reactive<Settings>({ ...props.settings });
const saving = ref(false);

async function save(): Promise<void> {
    saving.value = true;

    try {
        showApiToast(await axios.put('/admin/email-settings', form));
    } catch (error) {
        showApiError(error);
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <Head title="Email settings" />

    <div class="flex w-full max-w-4xl min-w-0 flex-col gap-6 p-4 lg:p-6">
        <PageHeader
            title="Email settings"
            description="Choose when FacultyHUB relies on email."
            :icon="Mail"
        />

        <form @submit.prevent="save">
            <FormSection title="Email requirements">
                <div
                    v-for="option in options"
                    :key="option.key"
                    class="flex items-start gap-3"
                >
                    <Checkbox
                        :id="option.key"
                        v-model="form[option.key]"
                        :aria-describedby="`${option.key}_help`"
                        class="mt-0.5"
                    />
                    <div class="grid gap-1">
                        <Label :for="option.key">{{ option.label }}</Label>
                        <p
                            :id="`${option.key}_help`"
                            class="text-sm text-muted-foreground"
                        >
                            {{ option.help }}
                        </p>
                    </div>
                </div>

                <FormActions :processing="saving" />
            </FormSection>
        </form>
    </div>
</template>
