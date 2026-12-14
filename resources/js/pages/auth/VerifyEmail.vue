<script setup lang="ts">
import { Form, Head } from '@inertiajs/vue3';
import AuthStatusMessage from '@/components/AuthStatusMessage.vue';
import InputError from '@/components/InputError.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import TextLink from '@/components/TextLink.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { logout } from '@/routes';
import { send } from '@/routes/verification';

defineOptions({
    layout: {
        title: 'Verify email',
        description:
            'Please verify your email address by clicking on the link we just emailed to you.',
    },
});

defineProps<{
    status?: string;
    email: string;
    isStudent: boolean;
}>();
</script>

<template>
    <Head title="Email verification" />

    <AuthStatusMessage
        v-if="status === 'verification-link-sent'"
        class="mb-4 text-center"
        message="A new verification link has been sent to the email address you provided during registration."
    />

    <AuthStatusMessage
        v-if="status === 'verification-link-failed'"
        class="mb-4 text-center"
        message="Your email was updated, but the link could not be sent. Use the button below to try again."
    />

    <p class="mb-4 text-center text-sm break-words text-muted-foreground">
        Sent to <span class="font-medium text-foreground">{{ email }}</span>
    </p>

    <Form
        v-bind="send.form()"
        class="space-y-6 text-center"
        v-slot="{ processing }"
    >
        <Button :disabled="processing" variant="secondary">
            <Spinner v-if="processing" />
            Resend verification email
        </Button>

        <TextLink
            v-if="isStudent"
            href="/my-sections"
            class="mx-auto block text-sm"
        >
            Go to My classes
        </TextLink>

        <TextLink :href="logout()" as="button" class="mx-auto block text-sm">
            Log out
        </TextLink>
    </Form>

    <details v-if="isStudent" class="mt-6 text-sm">
        <summary class="cursor-pointer text-center text-muted-foreground">
            Wrong email address?
        </summary>
        <Form
            action="/email/correct"
            method="patch"
            class="mt-4 space-y-4"
            reset-on-success
            :reset-on-error="['current_password']"
            v-slot="{ errors, processing }"
        >
            <div class="grid gap-2">
                <Label for="email">Correct email address</Label>
                <Input id="email" type="email" name="email" required />
                <InputError :message="errors.email" />
            </div>
            <div class="grid gap-2">
                <Label for="current_password">Current password</Label>
                <PasswordInput
                    id="current_password"
                    name="current_password"
                    autocomplete="current-password"
                    required
                />
                <InputError :message="errors.current_password" />
            </div>
            <Button class="w-full" :disabled="processing">
                <Spinner v-if="processing" />
                Update email and resend
            </Button>
        </Form>
    </details>
</template>
