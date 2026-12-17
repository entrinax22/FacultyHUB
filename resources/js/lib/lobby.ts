import { onBeforeUnmount, onMounted } from 'vue';

export type LobbySnapshot = {
    number: number;
    state: 'waiting' | 'running' | 'ended';
    duration_minutes: number;
    started_at: string | null;
    ends_at: string | null;
    server_now: string;
};

/** What only the teacher sees. */
export type LobbyDetails = LobbySnapshot & {
    code: string;
    capacity: number;
    violation_limit: number | null;
    violation_action: 'warn' | 'lock' | 'submit';
};

export const LOBBY_STATE: Record<LobbySnapshot['state'], string> = {
    waiting: 'Waiting',
    running: 'Running',
    ended: 'Ended',
};

export function lobbyTime(value: string | null): string | null {
    return value
        ? new Date(value).toLocaleString([], {
              month: 'short',
              day: 'numeric',
              hour: 'numeric',
              minute: '2-digit',
          })
        : null;
}

/**
 * Runs a background request now and every few seconds, give or take a fifth
 * so that a class does not ask all at once. The page is never
 * reloaded, so fullscreen and typed answers are unaffected. A new request
 * waits for the previous one, so a slow server is not flooded.
 */
export function usePolling(task: () => Promise<void>, everyMs: number): void {
    let timer: ReturnType<typeof setTimeout> | undefined;
    let stopped = false;

    async function run() {
        try {
            await task();
        } catch {
            // A missed beat is retried on the next one.
        }

        if (!stopped) {
            timer = setTimeout(run, everyMs * (0.8 + Math.random() * 0.4));
        }
    }

    onMounted(run);
    onBeforeUnmount(() => {
        stopped = true;
        clearTimeout(timer);
    });
}
