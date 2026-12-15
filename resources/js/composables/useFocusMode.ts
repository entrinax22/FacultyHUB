import { onBeforeUnmount, ref, watchEffect } from 'vue';
import type { Ref } from 'vue';

/** While true, the layout hides its header and navigation. */
export const focusMode = ref(false);

export function useFocusMode(active: Ref<boolean>): void {
    // The server renderer shares this module between requests and never
    // unmounts, so a flag set there would stick for everyone.
    if (typeof window === 'undefined') {
        return;
    }

    watchEffect(() => (focusMode.value = active.value));
    onBeforeUnmount(() => (focusMode.value = false));
}
