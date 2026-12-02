<script setup lang="ts">
import { computed } from 'vue';

/**
 * Grid of question numbers showing which are answered and which is open.
 * When skipping is restricted, only questions already reached can be
 * opened again.
 */
const props = defineProps<{
    answered: boolean[];
    current: number;
    /** Highest question index the student may open. */
    reachable?: number;
}>();

const emit = defineEmits<{
    go: [index: number];
}>();

const answeredCount = computed(() => props.answered.filter(Boolean).length);
const progress = computed(() =>
    props.answered.length
        ? Math.round((answeredCount.value / props.answered.length) * 100)
        : 0,
);

function canOpen(index: number) {
    return props.reachable === undefined || index <= props.reachable;
}
</script>

<template>
    <nav aria-label="Questions" class="space-y-3">
        <div class="space-y-1.5">
            <p class="flex justify-between text-sm">
                <span>Answered</span>
                <span class="font-medium tabular-nums"
                    >{{ answeredCount }} of {{ props.answered.length }}</span
                >
            </p>
            <div
                class="h-1.5 overflow-hidden rounded-full bg-muted"
                role="progressbar"
                :aria-valuenow="answeredCount"
                aria-valuemin="0"
                :aria-valuemax="props.answered.length"
                :aria-valuetext="`${answeredCount} of ${props.answered.length} questions answered`"
            >
                <div
                    class="h-full rounded-full bg-primary transition-[width] duration-300 motion-reduce:transition-none"
                    :style="{ width: `${progress}%` }"
                />
            </div>
        </div>

        <ol
            class="grid grid-cols-[repeat(auto-fill,minmax(2.5rem,1fr))] gap-1.5"
        >
            <li v-for="(isAnswered, index) in props.answered" :key="index">
                <button
                    type="button"
                    class="flex h-10 w-full items-center justify-center rounded-md border text-sm tabular-nums transition-colors focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none disabled:cursor-not-allowed disabled:opacity-40"
                    :class="[
                        index === props.current
                            ? 'border-primary ring-1 ring-primary'
                            : '',
                        isAnswered
                            ? 'border-primary/40 bg-primary/10 font-semibold text-foreground'
                            : 'border-dashed text-muted-foreground hover:bg-muted',
                    ]"
                    :disabled="!canOpen(index)"
                    :aria-current="index === props.current ? 'step' : undefined"
                    :aria-label="`Question ${index + 1}, ${isAnswered ? 'answered' : 'not answered'}`"
                    @click="emit('go', index)"
                >
                    {{ index + 1 }}
                </button>
            </li>
        </ol>

        <p class="flex gap-4 text-xs text-muted-foreground">
            <span class="flex items-center gap-1.5">
                <span
                    class="size-3 rounded-sm border border-primary/40 bg-primary/10"
                    aria-hidden="true"
                />
                Answered
            </span>
            <span class="flex items-center gap-1.5">
                <span
                    class="size-3 rounded-sm border border-dashed"
                    aria-hidden="true"
                />
                Not answered
            </span>
        </p>
    </nav>
</template>
