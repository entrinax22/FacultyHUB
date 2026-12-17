<script setup lang="ts">
import axios from 'axios';
import { nextTick, reactive, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { showApiError, showApiToast } from '@/lib/flashToast';
import { focusFirstError } from '@/lib/focusFirstError';

const open = defineModel<boolean>('open', { required: true });
const emit = defineEmits<{ created: [] }>();

const fields = [
    { name: 'first_name', label: 'First name', type: 'text' },
    { name: 'last_name', label: 'Last name', type: 'text' },
    { name: 'email', label: 'Email address', type: 'email' },
] as const;

type Field = (typeof fields)[number]['name'];

const form = reactive<Record<Field, string>>({
    first_name: '',
    last_name: '',
    email: '',
});
const errors = ref<Partial<Record<Field, string>>>({});
const saving = ref(false);

watch(open, (isOpen) => {
    if (isOpen) {
        Object.assign(form, { first_name: '', last_name: '', email: '' });
        errors.value = {};
    }
});

async function save() {
    if (saving.value) {
        return;
    }

    saving.value = true;
    errors.value = {};

    try {
        const response = await axios.post('/admin/users/teachers', form);

        showApiToast(response);
        open.value = false;
        emit('created');
    } catch (error) {
        const messages =
            axios.isAxiosError(error) && error.response?.status === 422
                ? (error.response.data?.errors as
                      | Record<string, string[]>
                      | undefined)
                : undefined;

        if (!messages) {
            showApiError(error);

            return;
        }

        const first = Object.fromEntries(
            Object.entries(messages).map(([name, list]) => [name, list[0]]),
        );
        errors.value = first;
        await nextTick();
        focusFirstError(first);
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="sm:max-w-md">
            <form class="grid gap-5" novalidate @submit.prevent="save">
                <DialogHeader>
                    <DialogTitle>Create teacher account</DialogTitle>
                    <DialogDescription>
                        We email the teacher a link to set their own password.
                    </DialogDescription>
                </DialogHeader>

                <div
                    v-for="field in fields"
                    :key="field.name"
                    class="grid gap-2"
                >
                    <Label :for="field.name">{{ field.label }}</Label>
                    <Input
                        :id="field.name"
                        v-model="form[field.name]"
                        :name="field.name"
                        :type="field.type"
                        autocomplete="off"
                        required
                        class="h-11"
                        :aria-invalid="errors[field.name] ? true : undefined"
                        :aria-describedby="
                            errors[field.name]
                                ? `${field.name}-error`
                                : undefined
                        "
                    />
                    <InputError
                        :id="`${field.name}-error`"
                        :message="errors[field.name]"
                    />
                </div>

                <DialogFooter>
                    <Button
                        type="button"
                        variant="outline"
                        class="h-11"
                        :disabled="saving"
                        @click="open = false"
                    >
                        Cancel
                    </Button>
                    <Button
                        type="submit"
                        class="h-11"
                        :disabled="saving"
                        :aria-busy="saving"
                    >
                        <Spinner v-if="saving" />
                        {{ saving ? 'Sending link...' : 'Create and send link' }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
