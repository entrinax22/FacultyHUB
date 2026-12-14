import { onBeforeUnmount, onMounted } from 'vue';

export type LobbySnapshot = {
    state: 'waiting' | 'running' | 'ended';
    duration_minutes: number;
    started_at: string | null;
    ends_at: string | null;
    makeup: boolean;
    server_now: string;
};

/**
 * Runs a background request now and every few seconds. The page is never
 * reloaded, so fullscreen and typed answers are unaffected. A new request
 * waits for the previous one, so a slow server is not flooded.
 */
export function usePolling(task: () => Promise<void>, everyMs = 4000): void {
    let timer: ReturnType<typeof setTimeout> | undefined;
    let stopped = false;

    async function run() {
        try {
            await task();
        } catch {
            // A missed beat is retried on the next one.
        }

        if (!stopped) {
            timer = setTimeout(run, everyMs);
        }
    }

    onMounted(run);
    onBeforeUnmount(() => {
        stopped = true;
        clearTimeout(timer);
    });
}
