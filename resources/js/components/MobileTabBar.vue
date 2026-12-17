<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import type { Component } from 'vue';

/** Main pages within thumb reach on phones. Layouts leave room below. */
defineProps<{
    label: string;
    tabs: {
        title: string;
        href: string;
        icon: Component;
        active: boolean;
    }[];
}>();
</script>

<template>
    <nav
        :aria-label="label"
        class="fixed inset-x-0 bottom-0 z-30 flex h-16 border-t bg-card md:hidden print:hidden"
    >
        <Link
            v-for="tab in tabs"
            :key="tab.href"
            :href="tab.href"
            :aria-current="tab.active ? 'page' : undefined"
            class="flex min-w-0 flex-1 flex-col items-center justify-center gap-0.5 text-xs font-medium outline-none focus-visible:bg-muted"
            :class="tab.active ? 'text-foreground' : 'text-muted-foreground'"
        >
            <span
                class="flex h-7 w-12 items-center justify-center rounded-full"
                :class="tab.active && 'bg-accent text-accent-foreground'"
            >
                <component :is="tab.icon" class="size-5" aria-hidden="true" />
            </span>
            <span class="max-w-full truncate px-1">{{ tab.title }}</span>
        </Link>
        <slot />
    </nav>
</template>
