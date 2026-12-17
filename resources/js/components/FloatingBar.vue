<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue';
import type { HTMLAttributes } from 'vue';
import { cn } from '@/lib/utils';

/**
 * The floating bar at the top of the landing and student pages. It draws in
 * once the page scrolls. The caller decides whether it is fixed or sticky.
 */
const props = defineProps<{ class?: HTMLAttributes['class'] }>();

const compact = ref(false);

function onScroll() {
    compact.value = window.scrollY > 48;
}

onMounted(() => {
    onScroll();
    window.addEventListener('scroll', onScroll, { passive: true });
});

onBeforeUnmount(() => window.removeEventListener('scroll', onScroll));
</script>

<template>
    <header
        :class="
            cn(
                'pointer-events-none top-3 z-40 flex justify-center px-3 sm:top-4 print:hidden',
                props.class,
            )
        "
    >
        <div class="island pointer-events-auto w-full" :data-compact="compact">
            <!-- Equal side columns keep the links in the exact middle. -->
            <div
                class="grid h-14 grid-cols-[1fr_auto] items-center gap-3 pr-2 pl-4 md:h-16 md:grid-cols-[1fr_auto_1fr] md:px-4"
            >
                <slot />
            </div>
            <slot name="below" />
        </div>
    </header>
</template>
