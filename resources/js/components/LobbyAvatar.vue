<script setup lang="ts">
import { computed } from 'vue';

const props = defineProps<{ name: string }>();

const CHARACTERS: Record<string, { color: string; top: string }> = {
    sprout: {
        color: '#4ade80',
        top: 'M32 16V6M32 9c-2-5-8-6-12-3 2 5 8 6 12 3Zm0 0c2-5 8-6 12-3-2 5-8 6-12 3Z',
    },
    bolt: { color: '#facc15', top: 'M36 2 24 14h8l-4 8 14-12h-8Z' },
    cub: {
        color: '#d97706',
        top: 'M14 24a8 8 0 1 1 10-10ZM50 24a8 8 0 1 0-10-10Z',
    },
    bot: { color: '#60a5fa', top: 'M32 16V8m0-1a3 3 0 1 0 0-.1' },
    ghost: { color: '#c4b5fd', top: 'M26 8h12' },
    owl: { color: '#fb923c', top: 'M16 24 14 7l15 10ZM48 24l2-17-15 10Z' },
    cat: { color: '#f472b6', top: 'M13 28 16 8l14 10ZM51 28 48 8 34 18Z' },
    frog: {
        color: '#2dd4bf',
        top: 'M20 20a7 7 0 1 1 8-6ZM44 20a7 7 0 1 0-8-6Z',
    },
};

const character = computed(() => CHARACTERS[props.name] ?? CHARACTERS.sprout);
</script>

<template>
    <svg viewBox="0 0 64 64" aria-hidden="true">
        <path
            :d="character.top"
            :fill="character.color"
            :stroke="character.color"
            stroke-width="3"
            stroke-linecap="round"
            stroke-linejoin="round"
        />
        <path
            d="M10 40c0-15 10-24 22-24s22 9 22 24-10 20-22 20-22-5-22-20Z"
            :fill="character.color"
        />
        <circle cx="24" cy="36" r="5" fill="#fff" />
        <circle cx="40" cy="36" r="5" fill="#fff" />
        <circle cx="25" cy="37" r="2.5" fill="#111827" />
        <circle cx="39" cy="37" r="2.5" fill="#111827" />
        <path
            d="M25 47q7 6 14 0"
            fill="none"
            stroke="#111827"
            stroke-width="2.5"
            stroke-linecap="round"
        />
    </svg>
</template>
