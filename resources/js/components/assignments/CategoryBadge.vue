<script setup lang="ts">
import { CATEGORY_DOT, categoryLabel } from '@/lib/assignmentDisplay';

defineProps<{
    category: string | null | undefined;
}>();
</script>

<template>
    <span
        class="inline-flex w-fit shrink-0 items-center gap-1.5 rounded-full border border-border px-2 py-0.5 text-xs font-medium whitespace-nowrap text-foreground"
    >
        <span
            class="size-1.5 rounded-full"
            :class="CATEGORY_DOT[category ?? ''] ?? 'bg-muted-foreground/60'"
            aria-hidden="true"
        />
        {{ categoryLabel(category) }}
    </span>
</template>
