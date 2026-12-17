<script setup lang="ts">
import { Form, Head, Link } from '@inertiajs/vue3';

import AuthStatusMessage from '@/components/AuthStatusMessage.vue';
import BrandLogo from '@/components/BrandLogo.vue';
import InputError from '@/components/InputError.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import TextLink from '@/components/TextLink.vue';

import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';

import { focusFirstError } from '@/lib/focusFirstError';
import { home, register } from '@/routes';
import { store } from '@/routes/login';
import { request } from '@/routes/password';

defineProps<{
    status?: string;
    canResetPassword: boolean;
    canRegister: boolean;
}>();
</script>

<template>
    <Head title="Log in" />

    <div
        class="min-h-svh bg-muted px-4 py-6 sm:px-6 lg:px-10 lg:py-10 xl:px-12"
    >
        <div
            class="mx-auto flex min-h-[calc(100svh-3rem)] w-full max-w-6xl items-center justify-center lg:min-h-[calc(100svh-5rem)]"
        >
            <!-- =========================================================
                 SINGLE LOGIN CARD
            ========================================================== -->
            <div
                class="w-full animate-rise overflow-hidden rounded-3xl border bg-background shadow-xl"
            >
                <div class="grid lg:grid-cols-[0.9fr_1.1fr]">
                    <!-- =================================================
                         BRANDING PANEL
                    ================================================== -->
                    <section
                        class="relative hidden min-h-[650px] overflow-hidden bg-gradient-to-br from-[#88af91] to-[#cee2b1] lg:flex dark:from-[#15281c] dark:to-[#1e2922]"
                    >
                        <!-- Decorative shapes -->
                        <div
                            class="absolute -top-32 -right-32 size-96 rounded-full bg-[#15281c]/10 blur-3xl dark:bg-white/5"
                        />

                        <div
                            class="absolute -bottom-40 -left-32 size-[28rem] rounded-full bg-[#cee2b1]/25 blur-3xl dark:bg-black/20"
                        />

                        <div
                            class="absolute top-1/2 right-12 size-44 -translate-y-1/2 rounded-full border border-[#15281c]/20 dark:border-[#cee2b1]/15"
                        />

                        <div
                            class="absolute right-28 bottom-28 size-20 rounded-full border border-[#15281c]/20 dark:border-[#cee2b1]/15"
                        />

                        <!-- Branding content -->
                        <div
                            class="relative z-10 flex w-full flex-col gap-24 p-10 xl:p-14"
                        >
                            <!-- Logo -->
                            <Link
                                :href="home()"
                                class="group flex w-fit items-center gap-3"
                            >
                                <BrandLogo
                                    class-name="h-auto w-56 [&_img]:object-left"
                                />
                            </Link>

                            <!-- Main message -->
                            <div class="max-w-md">
                                <p
                                    class="text-4xl leading-[1.05] font-bold tracking-tight text-[#15281c] xl:text-5xl dark:text-[#cee2b1]"
                                >
                                    Your learning,
                                    <br />
                                    all in one place.
                                </p>

                                <p
                                    class="mt-6 max-w-sm text-sm leading-6 text-[#15281c] dark:text-white/80"
                                >
                                    Classes, modules, assignments and grades for
                                    students and teachers.
                                </p>
                            </div>
                        </div>
                    </section>

                    <!-- =================================================
                         LOGIN FORM
                    ================================================== -->
                    <section
                        class="flex min-h-[650px] items-center px-6 py-10 sm:px-10 lg:px-12 xl:px-16"
                    >
                        <div class="mx-auto w-full max-w-md">
                            <!-- Mobile brand -->
                            <Link
                                :href="home()"
                                class="mb-10 flex w-fit items-center gap-2.5 lg:hidden"
                            >
                                <BrandLogo
                                    class-name="h-auto w-44 [&_img]:object-left"
                                />
                            </Link>

                            <!-- Heading -->
                            <div class="mb-8">
                                <h1
                                    class="text-2xl font-semibold tracking-tight sm:text-3xl"
                                >
                                    Sign in to your account
                                </h1>

                                <p
                                    class="mt-2 text-sm leading-6 text-muted-foreground"
                                >
                                    Enter your email and password to continue to
                                    FacultyHUB.
                                </p>
                            </div>

                            <!-- Status -->
                            <AuthStatusMessage :message="status" class="mb-6" />

                            <!-- Form -->
                            <Form
                                v-bind="store.form()"
                                :reset-on-success="['password']"
                                @error="focusFirstError"
                                v-slot="{ errors, processing }"
                                class="flex w-full flex-col gap-6"
                            >
                                <div class="grid gap-5">
                                    <!-- Email -->
                                    <div class="grid gap-2">
                                        <Label for="email">
                                            Email address
                                        </Label>

                                        <Input
                                            id="email"
                                            type="email"
                                            name="email"
                                            required
                                            autofocus
                                            autocomplete="email"
                                            placeholder="email@example.com"
                                            class="h-11"
                                            :aria-invalid="
                                                errors.email ? true : undefined
                                            "
                                            :aria-describedby="
                                                errors.email
                                                    ? 'email-error'
                                                    : undefined
                                            "
                                        />

                                        <InputError
                                            id="email-error"
                                            :message="errors.email"
                                        />
                                    </div>

                                    <!-- Password -->
                                    <div class="grid gap-2">
                                        <Label for="password"> Password </Label>

                                        <PasswordInput
                                            id="password"
                                            name="password"
                                            required
                                            autocomplete="current-password"
                                            placeholder="Enter your password"
                                            class="h-11"
                                            :aria-invalid="
                                                errors.password
                                                    ? true
                                                    : undefined
                                            "
                                            :aria-describedby="
                                                errors.password
                                                    ? 'password-error'
                                                    : undefined
                                            "
                                        />

                                        <InputError
                                            id="password-error"
                                            :message="errors.password"
                                        />
                                    </div>

                                    <!-- Remember -->
                                    <div
                                        class="flex flex-wrap items-center justify-between gap-x-3"
                                    >
                                        <Label
                                            for="remember"
                                            class="flex cursor-pointer items-center gap-3 py-3 text-sm font-normal"
                                        >
                                            <Checkbox
                                                id="remember"
                                                name="remember"
                                            />

                                            <span>Remember me</span>
                                        </Label>

                                        <TextLink
                                            v-if="canResetPassword"
                                            :href="request()"
                                            class="inline-block py-3 text-sm font-medium"
                                        >
                                            Forgot password?
                                        </TextLink>
                                    </div>

                                    <!-- Submit -->
                                    <Button
                                        type="submit"
                                        class="mt-1 h-11 w-full sm:h-12"
                                        :disabled="processing"
                                        :aria-busy="processing"
                                        data-test="login-button"
                                    >
                                        <Spinner
                                            v-if="processing"
                                            class="mr-2"
                                        />

                                        {{
                                            processing
                                                ? 'Logging in...'
                                                : 'Log in'
                                        }}
                                    </Button>
                                </div>

                                <!-- Register -->
                                <div
                                    v-if="canRegister"
                                    class="border-t pt-6 text-center text-sm text-muted-foreground"
                                >
                                    Don't have an account?

                                    <TextLink
                                        :href="register()"
                                        class="inline-block py-2 font-medium underline underline-offset-4"
                                    >
                                        Create a student account
                                    </TextLink>

                                    <p class="mt-1">
                                        Teachers: ask your administrator for
                                        teaching access.
                                    </p>
                                </div>
                            </Form>
                        </div>
                    </section>
                </div>
            </div>
        </div>
    </div>
</template>
