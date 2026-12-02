/**
 * In-browser backups of a student's unsubmitted answers.
 *
 * Kept free of Vue and app imports so the rules can be unit tested.
 *
 * - Keys are namespaced by user (`fhub-draft:{owner}:{draftKey}`); both
 *   parts are server-made, non-reversible hashes.
 * - Answers are stored by question/choice position (encrypted ids change on
 *   every page load) together with a fingerprint of the question structure.
 *   A backup made against a different structure is never restored.
 * - Freshness is judged with server timestamps only: a backup records the
 *   server draft time it was based on, so a device clock cannot make an old
 *   backup override newer answers saved on the server.
 */

export const BACKUP_PREFIX = 'fhub-draft:';
export const BACKUP_OWNER_KEY = 'fhub-draft-owner';

export type BackupPayload = Record<string, unknown>;

export type DeviceBackup = {
    version: 2;
    /** Question/choice structure fingerprint from the server. */
    structure: string;
    /** Server draft_saved_at this backup builds on (null: none known). */
    basedOn: string | null;
    payload: BackupPayload;
};

/** Minimal Storage surface (localStorage, or a test double). */
export type KeyValueStorage = {
    readonly length: number;
    key(index: number): string | null;
    getItem(key: string): string | null;
    setItem(key: string, value: string): void;
    removeItem(key: string): void;
};

export function backupKey(owner: string, draftKey: string): string {
    return `${BACKUP_PREFIX}${owner}:${draftKey}`;
}

export function makeBackup(
    structure: string,
    basedOn: string | null,
    payload: BackupPayload,
): DeviceBackup {
    return { version: 2, structure, basedOn, payload };
}

export function parseBackup(raw: string | null): DeviceBackup | null {
    if (!raw) {
        return null;
    }

    try {
        const value = JSON.parse(raw) as Partial<DeviceBackup> | null;

        if (
            !value ||
            value.version !== 2 ||
            typeof value.structure !== 'string' ||
            (value.basedOn !== null && typeof value.basedOn !== 'string') ||
            typeof value.payload !== 'object' ||
            value.payload === null
        ) {
            return null;
        }

        return value as DeviceBackup;
    } catch {
        return null;
    }
}

function serverTime(value: string | null | undefined): number | null {
    if (!value) {
        return null;
    }

    const time = Date.parse(value);

    return Number.isNaN(time) ? null : time;
}

/**
 * Whether a device backup should replace what the server sent.
 *
 * Restored only when the attempt is still open, the question structure is
 * unchanged, and the server has nothing newer than what the backup was built
 * on (no server draft at all, or the same one the backup started from).
 */
export function shouldRestoreBackup(
    backup: DeviceBackup | null,
    context: {
        structure: string;
        serverSavedAt: string | null | undefined;
        closed: boolean;
    },
): boolean {
    if (!backup || context.closed || backup.structure !== context.structure) {
        return false;
    }

    const server = serverTime(context.serverSavedAt);

    if (server === null) {
        return true;
    }

    const base = serverTime(backup.basedOn);

    return base !== null && base >= server;
}

/*
|--------------------------------------------------------------------------
| Positional answers
|--------------------------------------------------------------------------
*/

export type PositionalQuestion = {
    id: string;
    choiceBased: boolean;
    choices: { id: string }[];
};

/** Answers keyed by question id -> answers keyed by position. */
export function toPositions(
    questions: PositionalQuestion[],
    answerFor: (questionId: string) => unknown,
): Record<number, unknown> {
    const result: Record<number, unknown> = {};

    questions.forEach((question, index) => {
        const value = answerFor(question.id);

        if (value === undefined || value === null) {
            return;
        }

        result[index] = question.choiceBased
            ? (Array.isArray(value) ? value : [value])
                  .map((id) =>
                      question.choices.findIndex((choice) => choice.id === id),
                  )
                  .filter((position) => position >= 0)
            : value;
    });

    return result;
}

/** Positional answers -> answers keyed by the current question ids. */
export function fromPositions(
    questions: PositionalQuestion[],
    positions: Record<string, unknown>,
): Record<string, unknown> {
    const result: Record<string, unknown> = {};

    for (const [position, value] of Object.entries(positions)) {
        const question = questions[Number(position)];

        if (!question || value === null || value === undefined) {
            continue;
        }

        if (question.choiceBased) {
            const ids = (Array.isArray(value) ? value : [])
                .map((index) => question.choices[Number(index)]?.id)
                .filter((id): id is string => Boolean(id));

            if (ids.length > 0) {
                result[question.id] = ids;
            }
        } else {
            result[question.id] = value;
        }
    }

    return result;
}

/*
|--------------------------------------------------------------------------
| Ownership and cleanup
|--------------------------------------------------------------------------
*/

function backupKeys(storage: KeyValueStorage): string[] {
    const keys: string[] = [];

    for (let index = 0; index < storage.length; index += 1) {
        const key = storage.key(index);

        if (key?.startsWith(BACKUP_PREFIX)) {
            keys.push(key);
        }
    }

    return keys;
}

/** Remove one user's backups (logout). Other users' backups are kept. */
export function clearOwnerBackups(
    storage: KeyValueStorage,
    owner: string | null | undefined,
): void {
    if (!owner) {
        return;
    }

    for (const key of backupKeys(storage)) {
        if (key.startsWith(`${BACKUP_PREFIX}${owner}:`)) {
            storage.removeItem(key);
        }
    }

    if (storage.getItem(BACKUP_OWNER_KEY) === owner) {
        storage.removeItem(BACKUP_OWNER_KEY);
    }
}

/**
 * Called on every page with the signed-in user's owner key. When a
 * different user signs in on this browser without the previous one logging
 * out, the previous user's backups are removed so the next person cannot
 * read their answers. Backups without an owner (older format) are removed
 * too. Unrelated storage is never touched.
 */
export function syncBackupOwner(
    storage: KeyValueStorage,
    owner: string | null | undefined,
): void {
    if (!owner) {
        return;
    }

    const previous = storage.getItem(BACKUP_OWNER_KEY);

    for (const key of backupKeys(storage)) {
        const rest = key.slice(BACKUP_PREFIX.length);
        const keyOwner = rest.includes(':') ? rest.split(':')[0] : null;

        if (
            keyOwner === null ||
            (previous && previous !== owner && keyOwner === previous)
        ) {
            storage.removeItem(key);
        }
    }

    storage.setItem(BACKUP_OWNER_KEY, owner);
}
