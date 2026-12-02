import { usePage } from '@inertiajs/vue3';
import type { ComputedRef } from 'vue';
import { computed, ref, watch } from 'vue';
import { useCurrentUrl } from '@/composables/useCurrentUrl';
import type { Auth, Workspace } from '@/types';

/*
 * Last workspace the user worked in. Settings pages belong to neither
 * workspace, so they keep showing the one the user came from instead of
 * always falling back to "teaching". Client-only, so SSR stays deterministic.
 */
const lastWorkspace = ref<Workspace | null>(null);

function workspaceForPath(path: string): Workspace | null {
    if (path.startsWith('/admin')) {
        return 'administration';
    }

    if (path.startsWith('/settings')) {
        return null;
    }

    return 'teaching';
}

export function useWorkspace(): { workspace: ComputedRef<Workspace> } {
    const page = usePage();
    const { currentUrl } = useCurrentUrl();

    const workspace = computed<Workspace>(() => {
        const fromPath = workspaceForPath(currentUrl.value);

        if (fromPath) {
            return fromPath;
        }

        if (lastWorkspace.value) {
            return lastWorkspace.value;
        }

        return (page.props.auth as Auth).role === 'admin'
            ? 'administration'
            : 'teaching';
    });

    if (typeof window !== 'undefined') {
        watch(
            () => workspaceForPath(currentUrl.value),
            (fromPath) => {
                if (fromPath) {
                    lastWorkspace.value = fromPath;
                }
            },
            { immediate: true },
        );
    }

    return { workspace };
}
