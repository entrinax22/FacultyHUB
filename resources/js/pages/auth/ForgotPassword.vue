<script setup lang="ts">
import { Form, Head } from '@inertiajs/vue3';
import AuthStatusMessage from '@/components/AuthStatusMessage.vue';
import InputError from '@/components/InputError.vue';
import TextLink from '@/components/TextLink.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { focusFirstError } from '@/lib/focusFirstError';
import { login } from '@/routes';
import { email } from '@/routes/password';

defineOptions({
    layout: {
        title: 'Forgot your password?',
        description:
            'Enter your account email and we will send a secure, single-use reset link.',
    },
});

defineProps<{ status?: string }>();
</script>

<template>
    <Head title="Forgot password" />

    <div>
        <AuthStatusMessage :message="status" class="mb-6" />

        <Form
            v-bind="email.form()"
            class="space-y-6"
            @error="focusFirstError"
            v-slot="{ errors, processing }"
        >
            <div class="grid gap-2">
                <Label for="email">Email address</Label>
                <Input
                    id="email"
                    name="email"
                    type="email"
                    autocomplete="email"
                    autofocus
                    required
                    class="h-11"
                    :aria-invalid="errors.email ? true : undefined"
                    :aria-describedby="errors.email ? 'email-error' : undefined"
                />
                <InputError id="email-error" :message="errors.email" />
            </div>

            <Button
                type="submit"
                class="h-11 w-full"
                :disabled="processing"
                :aria-busy="processing"
            >
                <Spinner v-if="processing" class="mr-2" />
                {{ processing ? 'Sending link...' : 'Email reset link' }}
            </Button>
        </Form>

        <div
            class="mt-8 border-t pt-6 text-center text-sm text-muted-foreground"
        >
            Remember your password?
            <TextLink
                :href="login()"
                class="inline-block py-2 font-medium underline underline-offset-4"
            >
                Log in
            </TextLink>
        </div>
    </div>
</template>
