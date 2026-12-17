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

import BrandLogo from '@/components/BrandLogo.vue';
import ClassHeader from '@/components/ClassHeader.vue';
import ConfirmDialog from '@/components/ConfirmDialog.vue';
import FloatingBar from '@/components/FloatingBar.vue';
import FloatingBarNav from '@/components/FloatingBarNav.vue';
import MobileTabBar from '@/components/MobileTabBar.vue';
import NotificationBell from '@/components/NotificationBell.vue';
import { Avatar, AvatarFallback } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Toaster } from '@/components/ui/sonner';
import UserMenuContent from '@/components/UserMenuContent.vue';
import { useCurrentClass } from '@/composables/useCurrentClass';
import { focusMode } from '@/composables/useFocusMode';
import { getInitials } from '@/composables/useInitials';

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
        <FloatingBar v-if="!focusMode" class="sticky top-0 pt-3 sm:top-0 sm:pt-4">
            <Link
                href="/my-sections"
                class="h-9 w-32 shrink-0 rounded-full outline-none focus-visible:ring-[3px] focus-visible:ring-ring"
                aria-label="FacultyHUB student portal, my classes"
            >
                <BrandLogo
                    variant="dark"
                    class-name="h-full w-full [&_img]:object-left"
                />
            </Link>

            <FloatingBarNav
                label="Student navigation"
                :items="tabs.slice(0, 2)"
            />

            <div class="flex shrink-0 items-center gap-1 justify-self-end">
                <NotificationBell
                    endpoint="/student/notifications"
                    variant="student"
                />

                <DropdownMenu>
                    <DropdownMenuTrigger as-child>
                        <Button
                            variant="ghost"
                            size="lg"
                            class="rounded-full px-1.5!"
                            aria-label="Open account menu"
                        >
                            <Avatar>
                                <AvatarFallback
                                    class="bg-primary text-xs font-semibold text-primary-foreground"
                                >
                                    {{ getInitials(user.name) }}
                                </AvatarFallback>
                            </Avatar>
                            <span
                                class="hidden max-w-32 truncate lg:block"
                                >{{ user.name }}</span
                            >
                            <ChevronDown aria-hidden="true" />
                        </Button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end" class="w-64">
                        <UserMenuContent :user="user" />
                    </DropdownMenuContent>
                </DropdownMenu>
            </div>
        </FloatingBar>

        <div
            v-if="!focusMode && currentClass"
            class="mx-auto mt-3 w-full max-w-screen-2xl sm:mt-0 sm:px-6 sm:pt-5 lg:px-8"
        >
            <ClassHeader class="sm:rounded-t-lg" />
        </div>

        <main
            :class="
                focusMode
                    ? 'w-full'
                    : 'mx-auto w-full max-w-screen-2xl px-4 pt-5 pb-28 sm:px-6 sm:pt-7 md:pb-7 lg:px-8'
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
            floating
        />
        <Toaster />
        <ConfirmDialog />
    </div>
</template>
