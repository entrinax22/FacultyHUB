<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import {
    BookOpen,
    ChevronDown,
    ChevronRight,
    CircleUserRound,
    Compass,
} from 'lucide-vue-next';
import { computed } from 'vue';

import AppLogo from '@/components/AppLogo.vue';
import ClassHeader from '@/components/ClassHeader.vue';
import ConfirmDialog from '@/components/ConfirmDialog.vue';
import MobileTabBar from '@/components/MobileTabBar.vue';
import NotificationBell from '@/components/NotificationBell.vue';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Toaster } from '@/components/ui/sonner';
import UserMenuContent from '@/components/UserMenuContent.vue';
import { useCurrentClass } from '@/composables/useCurrentClass';
import { focusMode } from '@/composables/useFocusMode';

import type { BreadcrumbItem } from '@/types';

withDefaults(
    defineProps<{
        breadcrumbs?: BreadcrumbItem[];
    }>(),
    {
        breadcrumbs: () => [],
    },
);

const page = usePage();
const { currentClass } = useCurrentClass();
const user = computed(() => page.props.auth.user);
const needsVerification = computed(
    () => page.props.auth.needs_email_verification,
);
const currentPath = computed(() => page.url.split('?')[0] ?? '');
const inMyClasses = computed(
    () =>
        currentClass.value !== null ||
        (currentPath.value.startsWith('/my-sections') &&
            !currentPath.value.startsWith('/my-sections/browse')),
);
const inBrowse = computed(() =>
    currentPath.value.startsWith('/my-sections/browse'),
);

const tabs = computed(() => [
    {
        title: 'My classes',
        href: '/my-sections',
        icon: BookOpen,
        active: inMyClasses.value,
    },
    {
        title: 'Browse classes',
        href: '/my-sections/browse',
        icon: Compass,
        active: inBrowse.value,
    },
    {
        title: 'Profile',
        href: '/settings/profile',
        icon: CircleUserRound,
        active: currentPath.value.startsWith('/settings'),
    },
]);
</script>

<template>
    <div class="min-h-screen bg-background text-foreground">
        <header v-if="!focusMode" class="bg-sidebar text-sidebar-foreground">
            <div
                class="mx-auto flex h-16 max-w-screen-2xl items-center justify-between gap-4 px-4 sm:px-6 lg:px-8"
            >
                <Link
                    href="/my-sections"
                    class="flex min-w-0 items-center gap-3 rounded-md outline-none focus-visible:ring-2 focus-visible:ring-sidebar-primary"
                    aria-label="FacultyHUB student portal, my classes"
                >
                    <AppLogo />
                    <span
                        class="hidden border-l border-sidebar-border pl-3 text-xs font-medium text-sidebar-foreground/75 sm:block"
                        >Student portal</span
                    >
                </Link>

                <div class="flex shrink-0 items-center gap-1">
                    <NotificationBell
                        endpoint="/student/notifications"
                        variant="student"
                    />

                    <DropdownMenu>
                        <DropdownMenuTrigger as-child>
                            <button
                                type="button"
                                class="flex max-w-[220px] items-center gap-2 rounded-lg px-2 py-1.5 text-left transition-colors outline-none hover:bg-sidebar-accent focus-visible:ring-2 focus-visible:ring-sidebar-primary"
                                aria-label="Open account menu"
                            >
                                <span class="flex size-9 shrink-0 items-center justify-center rounded-full bg-sidebar-accent text-sm font-semibold text-sidebar-accent-foreground">
                                    {{ user.name.slice(0, 1).toUpperCase() }}
                                </span>
                                <span class="hidden min-w-0 sm:block">
                                    <span class="block truncate text-sm font-medium">{{ user.name }}</span>
                                    <span class="block text-xs text-sidebar-foreground/75">Student</span>
                                </span>
                                <ChevronDown class="hidden size-4 text-sidebar-foreground/75 sm:block" />
                            </button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="end" class="w-64">
                            <UserMenuContent :user="user" />
                        </DropdownMenuContent>
                    </DropdownMenu>
                </div>
            </div>
        </header>

        <nav
            v-if="!focusMode"
            class="hidden border-b border-border bg-card md:block"
            aria-label="Student navigation"
        >
            <div
                class="mx-auto flex max-w-screen-2xl items-center gap-1 px-4 sm:px-6 lg:px-8"
            >
                <Link
                    href="/my-sections"
                    class="inline-flex min-h-12 items-center gap-2 border-b-2 px-3 text-sm font-medium transition-colors"
                    :class="
                        inMyClasses
                            ? 'border-primary text-foreground'
                            : 'border-transparent text-muted-foreground hover:text-foreground'
                    "
                    :aria-current="inMyClasses ? 'page' : undefined"
                >
                    <BookOpen class="size-4" />
                    My classes
                </Link>
                <Link
                    href="/my-sections/browse"
                    class="inline-flex min-h-12 items-center gap-2 border-b-2 px-3 text-sm font-medium transition-colors"
                    :class="
                        inBrowse
                            ? 'border-primary text-foreground'
                            : 'border-transparent text-muted-foreground hover:text-foreground'
                    "
                    :aria-current="inBrowse ? 'page' : undefined"
                >
                    <Compass class="size-4" />
                    Browse classes
                </Link>
            </div>
        </nav>

        <div
            v-if="!focusMode && currentClass"
            class="mx-auto w-full max-w-screen-2xl sm:px-6 sm:pt-5 lg:px-8"
        >
            <ClassHeader class="sm:rounded-t-lg" />
        </div>

        <main
            :class="
                focusMode
                    ? 'w-full'
                    : 'mx-auto w-full max-w-screen-2xl px-4 pt-5 pb-24 sm:px-6 sm:pt-7 md:pb-7 lg:px-8'
            "
        >
            <nav
                v-if="!focusMode && !currentClass && breadcrumbs.length > 1"
                class="mb-5"
                aria-label="Breadcrumb"
            >
                <ol
                    class="flex flex-wrap items-center gap-1.5 text-xs text-muted-foreground"
                >
                    <li
                        v-for="(breadcrumb, index) in breadcrumbs"
                        :key="`${breadcrumb.title}-${index}`"
                        class="inline-flex items-center gap-1.5"
                    >
                        <ChevronRight v-if="index > 0" class="size-3.5" />
                        <span
                            v-if="index === breadcrumbs.length - 1"
                            aria-current="page"
                        >
                            {{ breadcrumb.title }}
                        </span>
                        <Link
                            v-else
                            :href="breadcrumb.href"
                            class="transition-colors hover:text-foreground"
                        >
                            {{ breadcrumb.title }}
                        </Link>
                    </li>
                </ol>
            </nav>
            <div
                v-if="!focusMode && needsVerification"
                class="mb-5 flex flex-wrap items-center justify-between gap-3 rounded-lg border border-border bg-muted/50 p-3 text-sm"
                role="status"
            >
                <p>Verify your email to join classes, open them and submit work.</p>
                <Link
                    href="/email/verify"
                    class="font-medium underline underline-offset-4"
                >
                    Verify email
                </Link>
            </div>
            <slot />
        </main>

        <MobileTabBar
            v-if="!focusMode"
            :tabs="tabs"
            label="Student pages"
        />
        <Toaster />
        <ConfirmDialog />
    </div>
</template>
