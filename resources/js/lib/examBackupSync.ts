import { router } from '@inertiajs/vue3';

import { clearOwnerBackups, syncBackupOwner } from '@/lib/examBackup';

function ownerFrom(props: Record<string, unknown> | undefined): string | null {
    return (
        (props?.auth as { backup_owner?: string | null } | undefined)
            ?.backup_owner ?? null
    );
}

/**
 * Keeps in-browser assessment backups tied to the signed-in user: on every
 * page (including the first), a different user's leftover backups are
 * removed (see syncBackupOwner).
 */
export function initializeExamBackupSync(): void {
    router.on('navigate', (event) => {
        try {
            syncBackupOwner(localStorage, ownerFrom(event.detail.page.props));
        } catch {
            // Storage unavailable: nothing is kept, nothing to clean.
        }
    });
}

/**
 * On logout: remove only the signed-out user's assessment backups, and the
 * unsaved assignment-form copies kept in this tab (see assignments/Form).
 */
export function clearBackupsForLogout(
    props: Record<string, unknown> | undefined,
): void {
    try {
        clearOwnerBackups(localStorage, ownerFrom(props));

        for (let index = sessionStorage.length - 1; index >= 0; index -= 1) {
            const key = sessionStorage.key(index);

            if (key?.startsWith('fhub-assignment-form:')) {
                sessionStorage.removeItem(key);
            }
        }
    } catch {
        // ignore
    }
}
