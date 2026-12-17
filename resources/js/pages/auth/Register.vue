<script setup lang="ts">
import { Form } from '@inertiajs/vue3';

import InputError from '@/components/InputError.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import TextLink from '@/components/TextLink.vue';

import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';

import { focusFirstError } from '@/lib/focusFirstError';
import { login } from '@/routes';
import { store } from '@/routes/register';

defineOptions({ layout: { wide: true } });

defineProps<{ passwordHint: string }>();
</script>

<template>
    <Form
        v-bind="store.form()"
        :reset-on-success="['password', 'password_confirmation']"
        @error="focusFirstError"
        v-slot="{ errors, processing }"
        class="mx-auto w-full"
    >
        <!-- Page Header -->
        <div class="mb-8">
            <h1 class="text-2xl font-semibold tracking-tight sm:text-3xl">
                Create your student account
            </h1>

            <p
                class="mt-2 max-w-2xl text-sm leading-6 text-muted-foreground sm:text-base"
            >
                Teachers: ask your administrator for teaching access instead.
            </p>
        </div>

        <!-- Student Information -->
        <section>
            <div class="mb-6">
                <div>
                    <h2 class="text-base font-semibold sm:text-lg">
                        Student Information
                    </h2>

                    <p
                        class="mt-0.5 text-xs leading-relaxed text-muted-foreground sm:text-sm"
                    >
                        Use the ID and email your school has on file. We use
                        them to match you to your class list.
                    </p>
                </div>
            </div>

            <div class="grid gap-x-6 gap-y-5 sm:grid-cols-2">
                <!-- Student ID -->
                <div class="grid gap-2 sm:col-span-2">
                    <Label for="student_no"> Student ID </Label>

                    <Input
                        id="student_no"
                        type="text"
                        required
                        autofocus
                        autocomplete="off"
                        name="student_no"
                        :aria-invalid="errors.student_no ? true : undefined"
                        :aria-describedby="
                            errors.student_no ? 'student_no-error' : undefined
                        "
                        placeholder="e.g. 2020-00015"
                        class="h-11"
                    />

                    <InputError
                        id="student_no-error"
                        :message="errors.student_no"
                    />
                </div>

                <!-- First Name -->
                <div class="grid gap-2">
                    <Label for="first_name"> First Name </Label>

                    <Input
                        id="first_name"
                        type="text"
                        required
                        autocomplete="given-name"
                        name="first_name"
                        :aria-invalid="errors.first_name ? true : undefined"
                        :aria-describedby="
                            errors.first_name ? 'first_name-error' : undefined
                        "
                        placeholder="Juan"
                        class="h-11"
                    />

                    <InputError
                        id="first_name-error"
                        :message="errors.first_name"
                    />
                </div>

                <!-- Last Name -->
                <div class="grid gap-2">
                    <Label for="last_name"> Last Name </Label>

                    <Input
                        id="last_name"
                        type="text"
                        required
                        autocomplete="family-name"
                        name="last_name"
                        :aria-invalid="errors.last_name ? true : undefined"
                        :aria-describedby="
                            errors.last_name ? 'last_name-error' : undefined
                        "
                        placeholder="Dela Cruz"
                        class="h-11"
                    />

                    <InputError
                        id="last_name-error"
                        :message="errors.last_name"
                    />
                </div>

                <!-- Email -->
                <div class="grid gap-2 sm:col-span-2">
                    <Label for="email"> Email Address </Label>

                    <Input
                        id="email"
                        type="email"
                        required
                        autocomplete="email"
                        name="email"
                        :aria-invalid="errors.email ? true : undefined"
                        :aria-describedby="
                            errors.email ? 'email-error' : undefined
                        "
                        placeholder="student@example.com"
                        class="h-11"
                    />

                    <InputError id="email-error" :message="errors.email" />
                </div>

                <!-- Course -->
                <div class="grid gap-2">
                    <Label for="course"> Course / Program </Label>

                    <Input
                        id="course"
                        type="text"
                        required
                        autocomplete="off"
                        name="course"
                        :aria-invalid="errors.course ? true : undefined"
                        :aria-describedby="
                            errors.course ? 'course-error' : undefined
                        "
                        placeholder="BS Information Systems"
                        class="h-11"
                    />

                    <InputError id="course-error" :message="errors.course" />
                </div>

                <!-- Year Level -->
                <div class="grid gap-2">
                    <Label for="year_level"> Year Level </Label>

                    <Select name="year_level" required>
                        <SelectTrigger
                            id="year_level"
                            class="data-[size=default]:h-11"
                            :aria-invalid="errors.year_level ? true : undefined"
                            :aria-describedby="
                                errors.year_level
                                    ? 'year_level-error'
                                    : undefined
                            "
                        >
                            <SelectValue placeholder="Select year level" />
                        </SelectTrigger>

                        <SelectContent>
                            <SelectItem value="1"> 1st Year </SelectItem>

                            <SelectItem value="2"> 2nd Year </SelectItem>

                            <SelectItem value="3"> 3rd Year </SelectItem>

                            <SelectItem value="4"> 4th Year </SelectItem>
                        </SelectContent>
                    </Select>

                    <InputError
                        id="year_level-error"
                        :message="errors.year_level"
                    />
                </div>
            </div>
        </section>

        <!-- Divider -->
        <div class="my-8 border-t sm:my-10"></div>

        <!-- Account Security -->
        <section>
            <div class="mb-6">
                <div>
                    <h2 class="text-base font-semibold sm:text-lg">
                        Account Security
                    </h2>

                    <p
                        id="password-hint"
                        class="mt-0.5 text-xs leading-relaxed text-muted-foreground sm:text-sm"
                    >
                        {{ passwordHint }}
                    </p>
                </div>
            </div>

            <div class="grid gap-x-6 gap-y-5 sm:grid-cols-2">
                <!-- Password -->
                <div class="grid gap-2">
                    <Label for="password"> Password </Label>

                    <PasswordInput
                        id="password"
                        required
                        autocomplete="new-password"
                        name="password"
                        class="h-11"
                        :aria-invalid="errors.password ? true : undefined"
                        :aria-describedby="
                            errors.password
                                ? 'password-hint password-error'
                                : 'password-hint'
                        "
                        placeholder="Create a password"
                    />

                    <InputError
                        id="password-error"
                        :message="errors.password"
                    />
                </div>

                <!-- Confirm Password -->
                <div class="grid gap-2">
                    <Label for="password_confirmation">
                        Confirm Password
                    </Label>

                    <PasswordInput
                        id="password_confirmation"
                        required
                        autocomplete="new-password"
                        name="password_confirmation"
                        class="h-11"
                        :aria-invalid="
                            errors.password_confirmation ? true : undefined
                        "
                        :aria-describedby="
                            errors.password_confirmation
                                ? 'password_confirmation-error'
                                : undefined
                        "
                        placeholder="Repeat your password"
                    />

                    <InputError
                        id="password_confirmation-error"
                        :message="errors.password_confirmation"
                    />
                </div>
            </div>
        </section>

        <!-- Actions -->
        <div class="mt-8 border-t pt-6 sm:mt-10 sm:pt-8">
            <Button
                type="submit"
                class="h-11 w-full sm:h-12"
                :disabled="processing"
                :aria-busy="processing"
                data-test="register-user-button"
            >
                <Spinner v-if="processing" class="mr-2" />

                {{ processing ? 'Creating account...' : 'Create account' }}
            </Button>

            <p class="mt-4 text-center text-sm text-muted-foreground">
                See
                <TextLink
                    href="/privacy"
                    class="inline-block py-2 font-medium underline underline-offset-4"
                >
                    how we use your information</TextLink
                >.
            </p>

            <p class="mt-4 text-center text-sm text-muted-foreground">
                Already have an account?

                <TextLink
                    :href="login()"
                    class="inline-block py-2 font-medium underline underline-offset-4"
                >
                    Log in
                </TextLink>
            </p>
        </div>
    </Form>
</template>
