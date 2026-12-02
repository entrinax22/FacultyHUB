import { useOnline } from '@vueuse/core';
import axios from 'axios';
import { onBeforeUnmount, ref, watch } from 'vue';
import type { Ref } from 'vue';

import type { AutosaveState } from '@/components/assessment/player/AutosaveStatus.vue';
import { makeBackup, parseBackup } from '@/lib/examBackup';
import type { DeviceBackup } from '@/lib/examBackup';

type DraftPayload = Record<string, unknown>;

/** Why the server stopped accepting drafts for this attempt. */
export type DraftClosedReason = 'expired' | 'finalized';

type Options = {
    /** Draft endpoint, e.g. /assignments/{id}/draft. */
    url: string;
    /** Server drafts are kept only for started, timed attempts. */
    serverEnabled: Ref<boolean>;
    /** Full localStorage key (user + assessment), or null for no backup. */
    storageKey: string | null;
    /** Question/choice structure fingerprint stored with the backup. */
    structureKey: string;
    /** draft_saved_at of the server draft the page was loaded with. */
    serverSavedAt: string | null;
    /** Current answers in the submit format. */
    payload: () => DraftPayload;
    /**
     * What to keep in the browser backup, if different from `payload`
     * (encrypted ids change on every page load, so the backup must not
     * depend on them).
     */
    backupPayload?: () => DraftPayload;
    /** Called when the server refuses drafts (time over, or already submitted). */
    onClosed?: (reason: DraftClosedReason, message: string | null) => void;
    debounceMs?: number;
};

const RETRY_DELAYS = [2000, 5000, 10000, 20000, 30000];

/**
 * Keeps a student's in-progress answers safe:
 *  - every change is copied to localStorage immediately (survives a tab
 *    crash or reload even when the network is down);
 *  - for timed attempts, changes are also saved to the server after a short
 *    pause, one request at a time, retried with back-off, and flushed when
 *    the tab is hidden;
 *  - before the final submission, halt() cancels pending saves and waits for
 *    the one in flight, so no autosave can reach the server after it.
 * Failures are shown, never swallowed.
 */
export function useExamDraft(options: Options) {
    const state = ref<AutosaveState>('idle');
    const savedAt = ref<Date | null>(null);
    const online = useOnline();

    /** Latest server draft time known to this page (server clock). */
    let serverSavedAt = options.serverSavedAt;

    let debounceTimer: number | undefined;
    let retryTimer: number | undefined;
    let retryAttempt = 0;
    let inFlight: Promise<boolean> | null = null;
    let dirtyWhileSaving = false;
    let stopped = false;
    let closed = false;

    function backup() {
        if (!options.storageKey) {
            return;
        }

        try {
            localStorage.setItem(
                options.storageKey,
                JSON.stringify(
                    makeBackup(
                        options.structureKey,
                        serverSavedAt,
                        (options.backupPayload ?? options.payload)(),
                    ),
                ),
            );
        } catch {
            // Storage full or disabled: the server copy still applies.
        }
    }

    function readBackup(): DeviceBackup | null {
        if (!options.storageKey) {
            return null;
        }

        try {
            return parseBackup(localStorage.getItem(options.storageKey));
        } catch {
            return null;
        }
    }

    function clearBackup() {
        if (options.storageKey) {
            try {
                localStorage.removeItem(options.storageKey);
            } catch {
                // ignore
            }
        }
    }

    function clearTimers() {
        window.clearTimeout(debounceTimer);
        window.clearTimeout(retryTimer);
        debounceTimer = undefined;
        retryTimer = undefined;
    }

    function scheduleRetry() {
        if (stopped) {
            return;
        }

        const delay =
            RETRY_DELAYS[Math.min(retryAttempt, RETRY_DELAYS.length - 1)];
        retryAttempt += 1;
        window.clearTimeout(retryTimer);
        retryTimer = window.setTimeout(() => void save(), delay);
    }

    async function send(): Promise<boolean> {
        dirtyWhileSaving = false;
        state.value = 'saving';

        try {
            const response = await axios.post(options.url, options.payload(), {
                headers: { Accept: 'application/json' },
                timeout: 15000,
            });

            retryAttempt = 0;

            const serverTime: string | null =
                response.data?.data?.draft_saved_at ?? null;

            if (serverTime) {
                serverSavedAt = serverTime;
                // The backup now builds on this server draft.
                backup();
            }

            savedAt.value = serverTime ? new Date(serverTime) : new Date();
            state.value = dirtyWhileSaving ? 'pending' : 'saved';

            return true;
        } catch (error) {
            if (axios.isAxiosError(error) && error.response?.status === 409) {
                stopped = true;
                closed = true;
                clearTimers();
                state.value = 'error';

                const data = error.response.data;

                options.onClosed?.(
                    data?.data?.finalized ? 'finalized' : 'expired',
                    typeof data?.message === 'string' ? data.message : null,
                );

                return false;
            }

            state.value = 'error';

            // 422: the server rejected this payload; retrying the same data
            // will not help, but the next change will be tried again.
            if (
                !(axios.isAxiosError(error) && error.response?.status === 422)
            ) {
                scheduleRetry();
            }

            return false;
        }
    }

    /** Save now. Resolves true when the server has the latest answers. */
    async function save(): Promise<boolean> {
        if (stopped || !options.serverEnabled.value) {
            return false;
        }

        window.clearTimeout(debounceTimer);

        if (inFlight) {
            dirtyWhileSaving = true;
            await inFlight;

            if (stopped) {
                return false;
            }
        }

        inFlight = send();

        try {
            const ok = await inFlight;

            if (ok && dirtyWhileSaving && !stopped) {
                return save();
            }

            return ok;
        } finally {
            inFlight = null;
        }
    }

    /** Record that answers changed. */
    function touch() {
        if (closed) {
            return;
        }

        backup();

        if (stopped || !options.serverEnabled.value) {
            return;
        }

        if (inFlight) {
            dirtyWhileSaving = true;
        }

        state.value = state.value === 'error' ? 'error' : 'pending';
        window.clearTimeout(debounceTimer);
        debounceTimer = window.setTimeout(
            () => void save(),
            options.debounceMs ?? 1500,
        );
    }

    /**
     * Before the final submission: cancel pending and retrying saves and
     * wait for the request already in flight, so no draft can arrive after
     * the submission. The server also refuses drafts once an attempt is
     * submitted (other tabs, delayed requests).
     */
    async function halt(): Promise<void> {
        stopped = true;
        clearTimers();

        if (inFlight) {
            await inFlight.catch(() => false);
        }
    }

    /** The final submission failed and the attempt is still open: continue. */
    function resume() {
        if (closed) {
            return;
        }

        stopped = false;

        if (state.value === 'pending' || state.value === 'error') {
            touch();
        }
    }

    /** Stop autosaving (after a successful final submission). */
    function finish() {
        stopped = true;
        closed = true;
        clearTimers();
        clearBackup();
    }

    function onHidden() {
        if (
            document.visibilityState === 'hidden' &&
            (state.value === 'pending' || state.value === 'error')
        ) {
            void save();
        }
    }

    watch(online, (isOnline) => {
        if (
            isOnline &&
            (state.value === 'pending' || state.value === 'error')
        ) {
            retryAttempt = 0;
            void save();
        }
    });

    document.addEventListener('visibilitychange', onHidden);

    onBeforeUnmount(() => {
        clearTimers();
        document.removeEventListener('visibilitychange', onHidden);
    });

    return {
        state,
        savedAt,
        online,
        touch,
        save,
        halt,
        resume,
        finish,
        readBackup,
        clearBackup,
    };
}
