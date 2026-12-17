import { onBeforeUnmount, onMounted, ref } from 'vue';

/** The id of the section now in the middle of the screen, or null. */
export function useActiveSection(ids: string[]) {
    const active = ref<string | null>(null);
    let observer: IntersectionObserver | null = null;

    onMounted(() => {
        if (typeof IntersectionObserver === 'undefined') {
            return;
        }

        observer = new IntersectionObserver(
            (entries) => {
                for (const entry of entries) {
                    if (entry.isIntersecting) {
                        active.value = entry.target.id;
                    } else if (active.value === entry.target.id) {
                        active.value = null;
                    }
                }
            },
            { rootMargin: '-45% 0px -55% 0px' },
        );

        for (const id of ids) {
            const section = document.getElementById(id);

            if (section) {
                observer.observe(section);
            }
        }
    });

    onBeforeUnmount(() => observer?.disconnect());

    return active;
}
