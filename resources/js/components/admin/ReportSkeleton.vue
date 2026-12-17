<script setup lang="ts">
import { Card } from '@/components/ui/card';
import { Skeleton } from '@/components/ui/skeleton';

/** Grey shapes for a page of number cards above charts. */
defineProps<{
    /** Read out by screen readers. */
    label: string;
    metrics: number;
    charts: number;
}>();
</script>

<template>
    <div
        role="status"
        aria-live="polite"
        aria-busy="true"
        class="animate-appear space-y-5"
    >
        <span class="sr-only">{{ label }}</span>
        <div
            aria-hidden="true"
            class="grid grid-cols-2 gap-3 sm:grid-cols-3"
            :class="
                metrics > 5
                    ? 'lg:grid-cols-4 xl:grid-cols-7'
                    : 'lg:grid-cols-5'
            "
        >
            <Card
                v-for="index in metrics"
                :key="index"
                class="min-w-0 gap-0 p-3 sm:p-4"
            >
                <Skeleton class="mb-3 h-4 w-2/3" />
                <Skeleton class="mb-2 h-8 w-1/3" />
                <Skeleton class="h-3 w-full" />
            </Card>
        </div>
        <div aria-hidden="true" class="grid gap-4 lg:grid-cols-2">
            <Card v-for="index in charts" :key="index" class="gap-0 p-4">
                <Skeleton class="mb-4 h-5 w-1/2" />
                <Skeleton class="h-56 w-full" />
            </Card>
        </div>
    </div>
</template>
