import axios from 'axios';
import { onBeforeUnmount, onMounted, ref } from 'vue';
import type { Ref } from 'vue';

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
 * How a page's background requests are going. 'missing' means that the server
 * no longer gives this viewer the page.
 */
export type PollStatus =
    | 'loading'
    | 'ok'
    | 'offline'
    | 'signed_out'
    | 'missing';

/** One lost request is common on a weak connection; two in a row are shown. */
const FAILURES_SHOWN = 2;

function failureStatus(error: unknown): PollStatus | null {
    const code = axios.isAxiosError(error) ? error.response?.status : undefined;

    if (code === 401 || code === 419) {
        return 'signed_out';
    }

    return code === 403 || code === 404 ? 'missing' : null;
}

/**
 * Runs a background request now and every few seconds, give or take a fifth
 * so that a class does not ask all at once. The page is never
 * reloaded, so fullscreen and typed answers are unaffected. A new request
 * waits for the previous one, so a slow server is not flooded.
 */
export function usePolling(
    task: () => Promise<void>,
    everyMs: number,
): Readonly<Ref<PollStatus>> {
    const status = ref<PollStatus>('loading');
    let failures = 0;
    let timer: ReturnType<typeof setTimeout> | undefined;
    let stopped = false;

    async function run() {
        try {
            await task();
            failures = 0;
            status.value = 'ok';
        } catch (error) {
            // A missed beat is retried on the next one.
            failures++;
            status.value =
                failureStatus(error) ??
                (failures >= FAILURES_SHOWN ? 'offline' : status.value);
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

    return status;
}
