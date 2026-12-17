<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { login, register } from '@/routes';

defineProps<{ user: boolean; canRegister: boolean }>();
</script>

<template>
    <footer class="border-t border-border/60 bg-background py-8">
        <div
            class="mx-auto flex max-w-7xl flex-col gap-4 px-4 text-sm text-muted-foreground sm:flex-row sm:items-center sm:justify-between sm:px-6 lg:px-8"
        >
            <div>
                <p>
                    Need help signing in? Ask your teacher or your school
                    administrator.
                </p>
                <p class="mt-1">
                    © {{ new Date().getFullYear() }} FacultyHUB LMS
                </p>
            </div>
            <nav aria-label="Footer" class="flex flex-wrap gap-x-6">
                <Link
                    href="/privacy"
                    class="py-2.5 font-medium text-foreground underline-offset-4 hover:underline"
                    >Privacy</Link
                >
                <Link
                    v-if="!user"
                    :href="login()"
                    class="py-2.5 font-medium text-foreground underline-offset-4 hover:underline"
                    >Log in</Link
                >
                <Link
                    v-if="!user && canRegister"
                    :href="register()"
                    class="py-2.5 font-medium text-foreground underline-offset-4 hover:underline"
                    >Create a student account</Link
                >
            </nav>
        </div>
    </footer>
</template>
