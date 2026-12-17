<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';

/** Counts down to a lobby's end every second, between the page's checks. */
const props = defineProps<{ endsAt: string; serverNow: string }>();

const now = ref(Date.now());
/**
 * Server clock minus this computer's clock. A slow reply only makes it look
 * smaller, so the largest one is the closest and the time never jumps back.
 */
const offset = ref(-Infinity);
let timer: ReturnType<typeof setInterval> | undefined;

watch(
    () => props.serverNow,
    (value) => {
        offset.value = Math.max(
            offset.value,
            new Date(value).getTime() - Date.now(),
        );
    },
    { immediate: true },
);

onMounted(() => {
    timer = setInterval(() => (now.value = Date.now()), 1000);
});
onBeforeUnmount(() => clearInterval(timer));

const seconds = computed(() =>
    Math.max(
        0,
        Math.ceil(
            (new Date(props.endsAt).getTime() - now.value - offset.value) /
                1000,
        ),
    ),
);

const text = computed(() => {
    const two = (value: number) => String(value).padStart(2, '0');
    const hours = Math.floor(seconds.value / 3600);
    const minutes = Math.floor(seconds.value / 60) % 60;

    return `${hours ? `${hours}:${two(minutes)}` : minutes}:${two(seconds.value % 60)}`;
});
</script>

<template>
    <span
        role="timer"
        aria-label="Time left"
        class="whitespace-nowrap tabular-nums"
        :class="
            seconds < 60
                ? 'text-red-600 dark:text-red-400'
                : seconds < 300
                  ? 'text-amber-700 dark:text-amber-300'
                  : ''
        "
        >{{ text }}</span
    >
</template>
