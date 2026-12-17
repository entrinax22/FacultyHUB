<script setup lang="ts">
import { Skeleton } from '@/components/ui/skeleton';

/** Grey shapes where the content will be. Fast loads never show them. */
withDefaults(
    defineProps<{
        /** Read out by screen readers. */
        label: string;
        /** Table-like rows, or a grid of class cards. */
        variant?: 'rows' | 'cards';
    }>(),
    { variant: 'rows' },
);
</script>

<template>
    <div
        role="status"
        class="w-full animate-appear [animation-delay:150ms]"
    >
        <span class="sr-only">{{ label }}</span>
        <div
            v-if="variant === 'cards'"
            class="grid gap-3 sm:gap-4 md:grid-cols-2 xl:grid-cols-3"
        >
            <div
                v-for="card in 3"
                :key="card"
                class="overflow-hidden rounded-xl border bg-card"
            >
                <Skeleton class="h-28 rounded-none" />
                <div class="space-y-3 p-4">
                    <Skeleton class="h-4 w-2/3" />
                    <Skeleton class="h-4 w-1/2" />
                </div>
            </div>
        </div>
        <div v-else class="divide-y rounded-xl border bg-card">
            <div
                v-for="row in 6"
                :key="row"
                class="flex items-center gap-4 px-4 py-3.5"
            >
                <Skeleton class="h-4 w-1/3" />
                <Skeleton class="h-4 flex-1" />
                <Skeleton class="h-4 w-12" />
            </div>
        </div>
    </div>
</template>
