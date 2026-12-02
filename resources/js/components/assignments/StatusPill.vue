<script setup lang="ts">
import type { HTMLAttributes } from 'vue';
import type { Tone } from '@/lib/assignmentDisplay';
import { TONE_CLASSES } from '@/lib/assignmentDisplay';
import { cn } from '@/lib/utils';

withDefaults(
    defineProps<{
        tone?: Tone;
        class?: HTMLAttributes['class'];
    }>(),
    { tone: 'neutral', class: undefined },
);
</script>

<template>
    <span
        :class="
            cn(
                'inline-flex w-fit shrink-0 items-center gap-1 rounded-full border px-2 py-0.5 text-xs font-medium whitespace-nowrap [&>svg]:size-3',
                TONE_CLASSES[tone],
                $props.class,
            )
        "
    >
        <slot />
    </span>
</template>
