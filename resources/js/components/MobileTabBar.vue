<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed, useSlots } from 'vue';
import type { Component } from 'vue';
import { cn } from '@/lib/utils';

/** Main pages within thumb reach on phones. Layouts leave room below. */
const props = defineProps<{
    label: string;
    tabs: {
        title: string;
        href: string;
        icon: Component;
        active: boolean;
    }[];
    /** Lifts the bar off the screen edge, in the floating bar's colours. */
    floating?: boolean;
}>();

const slots = useSlots();
const activeIndex = computed(() => props.tabs.findIndex((tab) => tab.active));
/** Every tab, and the slot's button, takes an equal share of the width. */
const tabWidth = computed(
    () => `${100 / (props.tabs.length + (slots.default ? 1 : 0))}%`,
);
</script>

<template>
    <nav
        :aria-label="label"
        :class="
            cn(
                'tab-bar fixed z-30 flex h-16 md:hidden print:hidden',
                floating
                    ? 'island inset-x-3 bottom-[max(0.75rem,env(safe-area-inset-bottom))] mx-auto max-w-md'
                    : 'inset-x-0 bottom-0 border-t bg-card',
            )
        "
    >
        <!-- Slides under the open tab. Laid out like a tab, so it lines up. -->
        <span
            v-if="activeIndex >= 0"
            class="pointer-events-none absolute inset-y-0 left-0 flex flex-col items-center justify-center gap-0.5 transition-transform duration-300 ease-settle"
            :style="{
                width: tabWidth,
                transform: `translateX(${activeIndex * 100}%)`,
            }"
            aria-hidden="true"
        >
            <span
                v-if="floating"
                class="absolute inset-1.5 rounded-full bg-primary/20"
            />
            <template v-else>
                <span class="h-7 w-12 rounded-full bg-accent" />
                <span class="h-4" />
            </template>
        </span>
        <Link
            v-for="tab in tabs"
            :key="tab.href"
            :href="tab.href"
            :aria-current="tab.active ? 'page' : undefined"
            class="relative flex min-w-0 flex-1 flex-col items-center justify-center gap-0.5 rounded-[inherit] text-xs font-medium transition-colors duration-300 outline-none focus-visible:bg-muted"
            :class="
                !tab.active
                    ? 'text-muted-foreground'
                    : floating
                      ? 'text-primary'
                      : 'text-foreground'
            "
        >
            <span
                class="flex h-7 w-12 items-center justify-center rounded-full transition-colors duration-200"
                :class="tab.active && !floating && 'text-accent-foreground'"
            >
                <component
                    :is="tab.icon"
                    class="size-5 transition-[scale] duration-300 ease-settle"
                    :class="tab.active && floating && 'scale-115'"
                    aria-hidden="true"
                />
            </span>
            <span class="max-w-full truncate px-1">{{ tab.title }}</span>
        </Link>
        <slot />
    </nav>
</template>
