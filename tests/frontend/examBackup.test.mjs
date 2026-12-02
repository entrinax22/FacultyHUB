import assert from 'node:assert/strict';
import test from 'node:test';

import {
    BACKUP_OWNER_KEY,
    backupKey,
    clearOwnerBackups,
    fromPositions,
    makeBackup,
    parseBackup,
    shouldRestoreBackup,
    syncBackupOwner,
    toPositions,
} from '../../resources/js/lib/examBackup.ts';

function memoryStorage(entries = {}) {
    const data = new Map(Object.entries(entries));

    return {
        get length() {
            return data.size;
        },
        key: (index) => [...data.keys()][index] ?? null,
        getItem: (key) => (data.has(key) ? data.get(key) : null),
        setItem: (key, value) => data.set(key, String(value)),
        removeItem: (key) => data.delete(key),
        keys: () => [...data.keys()].sort(),
    };
}

const open = { structure: 'S1', serverSavedAt: null, closed: false };

test('restores a backup only for the same question structure', () => {
    const backup = makeBackup('S1', null, { positions: { 0: [1] } });

    assert.equal(shouldRestoreBackup(backup, open), true);
    assert.equal(
        shouldRestoreBackup(backup, { ...open, structure: 'S2' }),
        false,
    );
});

test('never restores into a closed attempt or without a backup', () => {
    const backup = makeBackup('S1', null, {});

    assert.equal(shouldRestoreBackup(backup, { ...open, closed: true }), false);
    assert.equal(shouldRestoreBackup(null, open), false);
});

test('uses server timestamps only: newer server answers win over an older backup', () => {
    const server = '2026-12-02T10:05:00+00:00';

    // Backup built on an older server draft: another tab/device saved since.
    const stale = makeBackup('S1', '2026-12-02T10:00:00+00:00', {});
    // Backup built on the current server draft (plus local changes).
    const current = makeBackup('S1', server, {});
    // Backup that never saw a server draft, while the server has one.
    const unbased = makeBackup('S1', null, {});

    assert.equal(
        shouldRestoreBackup(stale, { ...open, serverSavedAt: server }),
        false,
    );
    assert.equal(
        shouldRestoreBackup(current, { ...open, serverSavedAt: server }),
        true,
    );
    assert.equal(
        shouldRestoreBackup(unbased, { ...open, serverSavedAt: server }),
        false,
    );
});

test('rejects malformed and old-format backups', () => {
    assert.equal(parseBackup('not json'), null);
    assert.equal(
        parseBackup(JSON.stringify({ savedAt: 1, payload: {} })),
        null,
    );
    assert.equal(parseBackup(null), null);

    const valid = makeBackup('S1', null, { content: 'x' });
    assert.deepEqual(parseBackup(JSON.stringify(valid)), valid);
});

test('maps answers through positions and back to the current ids', () => {
    const before = [
        {
            id: 'q-a',
            choiceBased: true,
            choices: [{ id: 'c-1' }, { id: 'c-2' }],
        },
        { id: 'q-b', choiceBased: false, choices: [] },
    ];
    const answers = { 'q-a': ['c-2'], 'q-b': ['red', 'blue'] };

    const positions = toPositions(before, (id) => answers[id]);
    assert.deepEqual(positions, { 0: [1], 1: ['red', 'blue'] });

    // Same structure, new encrypted ids on reload.
    const after = [
        {
            id: 'q-a2',
            choiceBased: true,
            choices: [{ id: 'c-1b' }, { id: 'c-2b' }],
        },
        { id: 'q-b2', choiceBased: false, choices: [] },
    ];
    assert.deepEqual(
        fromPositions(after, JSON.parse(JSON.stringify(positions))),
        {
            'q-a2': ['c-2b'],
            'q-b2': ['red', 'blue'],
        },
    );
});

test('drops choice positions that no longer exist instead of guessing', () => {
    const questions = [
        { id: 'q', choiceBased: true, choices: [{ id: 'c-1' }] },
    ];

    assert.deepEqual(fromPositions(questions, { 0: [3] }), {});
    assert.deepEqual(fromPositions(questions, { 5: [0] }), {});
});

test('logout removes only the signed-out user backups', () => {
    const storage = memoryStorage({
        [backupKey('alice', 'd1')]: '{}',
        [backupKey('alice', 'd2')]: '{}',
        [backupKey('bob', 'd1')]: '{}',
        [BACKUP_OWNER_KEY]: 'alice',
        theme: 'dark',
    });

    clearOwnerBackups(storage, 'alice');

    assert.deepEqual(storage.keys(), [backupKey('bob', 'd1'), 'theme']);
});

test('a different user signing in removes the previous user backups only', () => {
    const storage = memoryStorage({
        [backupKey('alice', 'd1')]: '{}',
        [backupKey('carol', 'd1')]: '{}',
        'fhub-draft:legacyformatkey': '{}',
        [BACKUP_OWNER_KEY]: 'alice',
        theme: 'dark',
    });

    syncBackupOwner(storage, 'bob');

    assert.deepEqual(storage.keys(), [
        BACKUP_OWNER_KEY,
        backupKey('carol', 'd1'),
        'theme',
    ]);
    assert.equal(storage.getItem(BACKUP_OWNER_KEY), 'bob');
});

test('the same user reloading keeps their backups', () => {
    const storage = memoryStorage({
        [backupKey('bob', 'd1')]: '{}',
        [BACKUP_OWNER_KEY]: 'bob',
    });

    syncBackupOwner(storage, 'bob');
    syncBackupOwner(storage, null);

    assert.equal(storage.getItem(backupKey('bob', 'd1')), '{}');
});
