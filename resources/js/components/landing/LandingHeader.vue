<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { BarChart2, ChevronDown, LogOut, Menu, User, X } from 'lucide-vue-next';
import { onBeforeUnmount, onMounted, ref } from 'vue';
import BrandLogo from '@/components/BrandLogo.vue';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { login, register } from '@/routes';
import type { User as AuthUser } from '@/types';

const props = defineProps<{
    user: AuthUser | null;
    canRegister: boolean;
    dashboardUrl: string;
    dashboardLabel: string;
}>();

const emit = defineEmits<{
    logout: [];
}>();

const links = [
    { href: '#features', label: 'Features' },
    { href: '#how-to-start', label: 'How to start' },
];

const open = ref(false);
const compact = ref(false);

function onScroll() {
    compact.value = window.scrollY > 48;
}

function onKeydown(event: KeyboardEvent) {
    if (event.key === 'Escape') {
        open.value = false;
    }
}

onMounted(() => {
    onScroll();
    window.addEventListener('scroll', onScroll, { passive: true });
    window.addEventListener('keydown', onKeydown);
});

onBeforeUnmount(() => {
    window.removeEventListener('scroll', onScroll);
    window.removeEventListener('keydown', onKeydown);
});
</script>

<template>
    <header
        class="pointer-events-none fixed inset-x-0 top-3 z-50 flex justify-center px-3 sm:top-4"
    >
        <div class="island pointer-events-auto w-full" :data-compact="compact">
            <div class="flex h-14 items-center gap-2 pr-2 pl-4">
                <Link
                    href="/"
                    aria-label="FacultyHUB home"
                    class="island-button h-9 w-32 shrink-0 rounded-full outline-none"
                >
                    <BrandLogo
                        variant="dark"
                        class-name="h-full w-full [&_img]:object-left"
                    />
                </Link>

                <nav
                    aria-label="Page sections"
                    class="mx-auto hidden items-center gap-1 md:flex"
                >
                    <a
                        v-for="link in links"
                        :key="link.href"
                        :href="link.href"
                        class="island-link"
                        >{{ link.label }}</a
                    >
                </nav>

                <div class="ml-auto flex items-center gap-1 md:ml-0">
                    <template v-if="props.user">
                        <Link
                            :href="props.dashboardUrl"
                            class="island-link hidden sm:inline-flex"
                            >{{ props.dashboardLabel }}</Link
                        >
                        <DropdownMenu>
                            <DropdownMenuTrigger as-child>
                                <button
                                    type="button"
                                    class="island-link gap-2 px-1.5!"
                                    aria-label="Open account menu"
                                >
                                    <span
                                        class="brand-gradient flex size-8 items-center justify-center rounded-full"
                                    >
                                        <User class="brand-cta-text size-4" />
                                    </span>
                                    <ChevronDown class="size-4" />
                                </button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="end" class="w-60">
                                <div class="px-3 py-2.5">
                                    <p class="truncate text-sm font-semibold">
                                        {{ props.user.name }}
                                    </p>
                                    <p
                                        class="truncate text-xs text-muted-foreground"
                                    >
                                        {{ props.user.email }}
                                    </p>
                                    <span
                                        class="mt-2 inline-flex rounded-full bg-secondary px-2 py-0.5 text-xs font-medium text-secondary-foreground capitalize"
                                        >{{ props.user.role }}</span
                                    >
                                </div>
                                <DropdownMenuSeparator />
                                <DropdownMenuItem as-child>
                                    <Link
                                        :href="props.dashboardUrl"
                                        class="flex cursor-pointer items-center gap-2"
                                    >
                                        <BarChart2 class="size-4" />
                                        {{ props.dashboardLabel }}
                                    </Link>
                                </DropdownMenuItem>
                                <DropdownMenuSeparator />
                                <DropdownMenuItem
                                    class="cursor-pointer text-destructive focus:text-destructive"
                                    @click="emit('logout')"
                                >
                                    <LogOut class="size-4" /> Log out
                                </DropdownMenuItem>
                            </DropdownMenuContent>
                        </DropdownMenu>
                    </template>
                    <template v-else>
                        <Link :href="login()" class="island-link">Log in</Link>
                        <Link
                            v-if="props.canRegister"
                            :href="register()"
                            class="island-button hidden min-h-10 items-center rounded-full bg-[#e8f5bd] px-4 text-sm font-semibold text-[#15281c] outline-none hover:bg-white sm:inline-flex"
                            >Student sign-up</Link
                        >
                    </template>

                    <button
                        type="button"
                        class="island-button flex size-10 items-center justify-center rounded-full bg-white/10 outline-none hover:bg-white/20 md:hidden"
                        :aria-expanded="open"
                        aria-controls="island-menu"
                        :aria-label="open ? 'Close menu' : 'Open menu'"
                        @click="open = !open"
                    >
                        <X v-if="open" class="size-5" />
                        <Menu v-else class="size-5" />
                    </button>
                </div>
            </div>

            <!-- Phones: the island grows downward to show its links -->
            <div
                id="island-menu"
                class="island-panel md:hidden"
                :data-open="open"
            >
                <nav aria-label="Menu" class="min-h-0 overflow-hidden">
                    <div class="grid gap-1 px-2 pt-1 pb-3">
                        <a
                            v-for="link in links"
                            :key="link.href"
                            :href="link.href"
                            class="island-link min-h-12!"
                            @click="open = false"
                            >{{ link.label }}</a
                        >
                        <Link
                            v-if="props.user"
                            :href="props.dashboardUrl"
                            class="island-link min-h-12!"
                            >{{ props.dashboardLabel }}</Link
                        >
                        <Link
                            v-else-if="props.canRegister"
                            :href="register()"
                            class="island-button mt-1 flex min-h-12 items-center justify-center rounded-full bg-[#e8f5bd] px-4 font-semibold text-[#15281c] outline-none"
                            >Student sign-up</Link
                        >
                    </div>
                </nav>
            </div>
        </div>
    </header>
</template>
