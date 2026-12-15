<script setup lang="ts">
import { computed } from 'vue';

// Plain text that keeps its line breaks and indentation, with ``` fenced
// parts shown as code. Everything is interpolated, never parsed as HTML.
const props = defineProps<{ text?: string | null }>();

const segments = computed(() =>
    (props.text ?? '')
        .replace(/\r\n?/g, '\n')
        .split(/```(?:[\w+#-]*\n)?([\s\S]*?)```/)
        .map((value, index) => ({
            code: index % 2 === 1,
            value:
                index % 2 === 1
                    ? value.replace(/\n+$/, '')
                    : value.replace(/^\n+|\n+$/g, ''),
        }))
        .filter((segment) => segment.value !== ''),
);

// Code and other multi-line text must not be centred line by line.
const multiline = computed(() =>
    segments.value.some(
        (segment) => segment.code || segment.value.includes('\n'),
    ),
);
</script>

<template>
    <span class="block min-w-0" :class="{ 'formatted-block': multiline }">
        <template v-for="(segment, index) in segments" :key="index">
            <code
                v-if="segment.code"
                class="my-1 block overflow-x-auto rounded-md border bg-muted/50 p-3 font-mono text-sm leading-relaxed font-normal whitespace-pre"
                >{{ segment.value }}</code
            >
            <span v-else class="block break-words whitespace-pre-wrap">{{
                segment.value
            }}</span>
        </template>
    </span>
</template>
