import { ref, watch } from 'vue';
import type { Ref } from 'vue';

type ChartEntrance = {
    animation: false | { duration: number };
    transitions?: { resize: { animation: { duration: number } } };
};

/**
 * Options for a page's charts: they draw themselves the first time only, not
 * again after every filter. Chart.js draws on a canvas, so the reduced-motion
 * rule in app.css cannot reach it.
 */
export function useChartEntrance(loading: Ref<boolean>) {
    const reduced =
        typeof window !== 'undefined' &&
        window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    const animation = { duration: 600 };
    const entrance = ref<ChartEntrance>(
        reduced
            ? { animation: false }
            : {
                  animation,
                  // The browser reports a first "resize" of a fraction of a
                  // pixel, which would otherwise jump to the finished chart.
                  transitions: { resize: { animation } },
              },
    );
    let drawn = false;

    watch(loading, (now) => {
        if (!now) {
            drawn = true;
        } else if (drawn) {
            entrance.value = { animation: false };
        }
    });

    return entrance;
}
