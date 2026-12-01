<script setup lang="ts">
import { Form, Head, Link, usePage } from '@inertiajs/vue3';
import { BadgeCheck, Mail, UserRound } from 'lucide-vue-next';
import { computed } from 'vue';
import ProfileController from '@/actions/App/Http/Controllers/Settings/ProfileController';
import DeleteUser from '@/components/DeleteUser.vue';
import FormActions from '@/components/FormActions.vue';
import FormField from '@/components/FormField.vue';
import FormSection from '@/components/FormSection.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { getInitials } from '@/composables/useInitials';
import { edit } from '@/routes/profile';
import { send } from '@/routes/verification';

type Props = {
    mustVerifyEmail: boolean;
    status?: string;
};

defineProps<Props>();

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'My profile',
                href: edit(),
            },
        ],
    },
});

const roleLabels: Record<string, string> = {
    admin: 'Administrator',
    faculty: 'Faculty',
    student: 'Student',
};

const page = usePage();
const user = computed(() => page.props.auth.user);
const roleLabel = computed(
    () => roleLabels[user.value.role] ?? user.value.role,
);
const isVerified = computed(() => Boolean(user.value.email_verified_at));
const memberSince = computed(() => {
    const date = new Date(user.value.created_at);

    return Number.isNaN(date.getTime())
        ? null
        : date.toLocaleDateString(undefined, {
              year: 'numeric',
              month: 'long',
              day: 'numeric',
          });
});
</script>

<template>
    <Head title="My profile" />

    <div class="mx-auto flex w-full max-w-3xl min-w-0 flex-col gap-6">
        <PageHeader
            title="My profile"
            description="Review your account details and keep your name up to date."
            :icon="UserRound"
        />

        <!-- Profile overview -->
        <section
            aria-label="Profile overview"
            class="flex min-w-0 flex-col items-start gap-4 rounded-xl border border-border/70 bg-card p-4 shadow-sm sm:flex-row sm:items-center sm:p-6"
        >
            <Avatar class="size-16 shrink-0 overflow-hidden rounded-xl">
                <AvatarImage
                    v-if="user.avatar"
                    :src="user.avatar"
                    :alt="user.name"
                />
                <AvatarFallback
                    class="rounded-xl bg-primary/10 text-lg font-semibold text-primary"
                >
                    {{ getInitials(user.name) }}
                </AvatarFallback>
            </Avatar>

            <div class="min-w-0 flex-1">
                <p
                    class="truncate text-lg font-semibold tracking-tight"
                    data-test="profile-overview-name"
                >
                    {{ user.name }}
                </p>
                <p
                    class="mt-0.5 flex min-w-0 items-center gap-1.5 text-sm text-muted-foreground"
                >
                    <Mail class="size-4 shrink-0" aria-hidden="true" />
                    <span class="truncate">{{ user.email }}</span>
                </p>
                <div class="mt-3 flex flex-wrap gap-2">
                    <Badge variant="secondary">{{ roleLabel }}</Badge>
                    <Badge
                        v-if="mustVerifyEmail"
                        :variant="isVerified ? 'outline' : 'destructive'"
                    >
                        <BadgeCheck
                            v-if="isVerified"
                            class="size-3.5"
                            aria-hidden="true"
                        />
                        {{ isVerified ? 'Email verified' : 'Email unverified' }}
                    </Badge>
                </div>
            </div>
        </section>

        <!-- Personal information -->
        <FormSection
            title="Personal information"
            description="Your name appears on your classes, submissions, and records."
        >
            <Form
                v-bind="ProfileController.update.form()"
                class="space-y-5"
                v-slot="{ errors, processing, reset, clearErrors }"
            >
                <div class="grid gap-5 sm:grid-cols-2">
                    <FormField
                        id="first_name"
                        label="First name"
                        :error="errors.first_name"
                        required
                        v-slot="{ describedBy }"
                    >
                        <Input
                            id="first_name"
                            name="first_name"
                            :default-value="user.first_name ?? ''"
                            required
                            autocomplete="given-name"
                            placeholder="e.g. Maria"
                            :aria-invalid="Boolean(errors.first_name)"
                            :aria-describedby="describedBy"
                        />
                    </FormField>

                    <FormField
                        id="last_name"
                        label="Last name"
                        :error="errors.last_name"
                        required
                        v-slot="{ describedBy }"
                    >
                        <Input
                            id="last_name"
                            name="last_name"
                            :default-value="user.last_name ?? ''"
                            required
                            autocomplete="family-name"
                            placeholder="e.g. Santos"
                            :aria-invalid="Boolean(errors.last_name)"
                            :aria-describedby="describedBy"
                        />
                    </FormField>

                    <FormField
                        id="middle_name"
                        label="Middle name"
                        hint="Optional. Leave blank if not applicable."
                        :error="errors.middle_name"
                        class="sm:col-span-2"
                        v-slot="{ describedBy }"
                    >
                        <Input
                            id="middle_name"
                            name="middle_name"
                            :default-value="user.middle_name ?? ''"
                            autocomplete="additional-name"
                            placeholder="e.g. Reyes"
                            :aria-invalid="Boolean(errors.middle_name)"
                            :aria-describedby="describedBy"
                        />
                    </FormField>

                    <FormField
                        id="email"
                        label="Registered email address"
                        hint="Your email address is used to sign in and can't be changed here."
                        :error="errors.email"
                        class="sm:col-span-2"
                        v-slot="{ describedBy }"
                    >
                        <Input
                            id="email"
                            type="email"
                            :model-value="user.email"
                            readonly
                            disabled
                            autocomplete="username"
                            :aria-describedby="describedBy"
                        />
                    </FormField>
                </div>

                <div
                    v-if="mustVerifyEmail && !isVerified"
                    class="rounded-lg border border-border/70 bg-muted/40 p-3 text-sm"
                >
                    <p class="text-muted-foreground">
                        Your email address is unverified.
                        <Link
                            :href="send()"
                            as="button"
                            class="font-medium text-foreground underline underline-offset-4"
                        >
                            Resend the verification email.
                        </Link>
                    </p>
                    <p
                        v-if="status === 'verification-link-sent'"
                        class="mt-2 font-medium text-green-600 dark:text-green-400"
                        role="status"
                    >
                        A new verification link has been sent to your email
                        address.
                    </p>
                </div>

                <FormActions :processing="processing">
                    <template #cancel>
                        <Button
                            type="button"
                            variant="outline"
                            :disabled="processing"
                            @click="
                                () => {
                                    reset();
                                    clearErrors();
                                }
                            "
                        >
                            Reset
                        </Button>
                    </template>
                </FormActions>
            </Form>
        </FormSection>

        <!-- Account information -->
        <FormSection
            title="Account information"
            description="Details managed by FacultyHUB for your account."
        >
            <dl
                class="grid gap-4 text-sm sm:grid-cols-2"
                data-test="account-information"
            >
                <div class="min-w-0">
                    <dt class="text-muted-foreground">Account role</dt>
                    <dd class="mt-1 font-medium">{{ roleLabel }}</dd>
                </div>
                <div v-if="mustVerifyEmail" class="min-w-0">
                    <dt class="text-muted-foreground">Email status</dt>
                    <dd class="mt-1 font-medium">
                        {{ isVerified ? 'Verified' : 'Not verified' }}
                    </dd>
                </div>
                <div v-if="memberSince" class="min-w-0">
                    <dt class="text-muted-foreground">Member since</dt>
                    <dd class="mt-1 font-medium">{{ memberSince }}</dd>
                </div>
            </dl>
        </FormSection>

        <DeleteUser />
    </div>
</template>
