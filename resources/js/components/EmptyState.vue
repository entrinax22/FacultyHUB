<script setup lang="ts">
import type { Component, HTMLAttributes } from 'vue';
import { cn } from '@/lib/utils';

withDefaults(
    defineProps<{
        title: string;
        description?: string;
        icon?: Component;
        /** Borderless and tighter, for use inside tables, cards or panels. */
        inset?: boolean;
        class?: HTMLAttributes['class'];
    }>(),
    {
        description: undefined,
        icon: undefined,
        inset: false,
        class: undefined,
    },
);
</script>

<template>
    <div
        :class="
            cn(
                'flex flex-col items-center justify-center text-center',
                inset
                    ? 'px-4 py-10'
                    : 'min-h-48 rounded-xl border border-dashed border-border bg-card/40 px-6 py-10',
                $props.class,
            )
        "
    >
        <div
            v-if="icon"
            class="mb-3 flex size-12 items-center justify-center rounded-full bg-accent text-accent-foreground"
            aria-hidden="true"
        >
            <component :is="icon" class="size-5" />
        </div>

        <p class="text-sm font-medium text-foreground">{{ title }}</p>

        <p
            v-if="description"
            class="mt-1 max-w-sm text-sm leading-6 text-muted-foreground"
        >
            {{ description }}
        </p>

        <div
            v-if="$slots.default"
            class="mt-4 flex flex-wrap justify-center gap-2"
        >
            <slot />
        </div>
    </div>
</template>
