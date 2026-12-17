<script setup lang="ts">
import { computed } from 'vue';

const LABELS: Record<string, string> = {
    perfect: '🏆 Perfect score',
    fastest: '⚡ Fastest finish',
    clean: '🛡️ Clean exam',
};

/** A list on one assessment, or how many times each was earned. */
const props = defineProps<{ badges: string[] | Record<string, number> }>();

const entries = computed<[string, number][]>(() =>
    Array.isArray(props.badges)
        ? props.badges.map((badge) => [badge, 1])
        : Object.entries(props.badges),
);
</script>

<template>
    <span v-if="entries.length" class="flex flex-wrap gap-1">
        <span
            v-for="[badge, count] in entries"
            :key="badge"
            class="rounded-full border bg-muted/50 px-2 py-0.5 text-xs whitespace-nowrap"
        >
            {{ LABELS[badge] ?? badge }}{{ count > 1 ? ` ×${count}` : '' }}
        </span>
    </span>
</template>
