<script setup lang="ts">
/** The soft green panel at the top of the teacher and student home pages. */
defineProps<{
    title: string;
    description: string;
    stats?: { label: string; value: number }[];
}>();
</script>

<template>
    <header class="home-banner rounded-2xl px-5 py-5 sm:px-7 sm:py-6">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <div class="min-w-0">
                <h1
                    class="text-2xl font-semibold tracking-tight break-words sm:text-3xl"
                >
                    {{ title }}
                </h1>
                <p class="mt-1 text-sm">{{ description }}</p>
            </div>
            <div v-if="$slots.default" class="flex flex-wrap gap-2">
                <slot />
            </div>
        </div>
        <dl v-if="stats?.length" class="mt-5 flex flex-wrap gap-x-8 gap-y-3">
            <div
                v-for="stat in stats"
                :key="stat.label"
                class="flex flex-row-reverse items-baseline gap-1.5"
            >
                <dt class="text-sm">{{ stat.label }}</dt>
                <dd class="text-xl font-semibold tabular-nums">
                    {{ stat.value }}
                </dd>
            </div>
        </dl>
    </header>
</template>
