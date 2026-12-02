import assert from 'node:assert/strict';
import { createServer } from 'node:http';
import test from 'node:test';

import { createRelay, isAllowed, secretMatches } from './server.mjs';

const SECRET = 'test-relay-secret-0123456789abcdef';

function listen(server) {
    return new Promise((resolve) => {
        server.listen(0, '127.0.0.1', () =>
            resolve(`http://127.0.0.1:${server.address().port}`),
        );
    });
}

async function withRelay(run) {
    const seen = [];
    const google = createServer((req, res) => {
        let body = '';
        req.on('data', (chunk) => (body += chunk));
        req.on('end', () => {
            seen.push({ method: req.method, url: req.url, headers: req.headers, body });
            res.writeHead(200, { 'content-type': 'application/json' });
            res.end(JSON.stringify({ ok: true }));
        });
    });
    const logs = [];
    const relay = createRelay({
        secret: SECRET,
        upstream: await listen(google),
        log: (line) => logs.push(line),
    });
    const base = await listen(relay);

    try {
        await run({ base, seen, logs });
    } finally {
        relay.close();
        google.close();
    }
}

test('refuses to start without a strong secret', () => {
    assert.throws(() => createRelay({ secret: undefined }));
    assert.throws(() => createRelay({ secret: 'short' }));
});

test('allows only the Gemini paths FacultyHUB uses', () => {
    assert.equal(isAllowed('GET', '/v1beta/models/gemini-3.1-flash-lite'), true);
    assert.equal(
        isAllowed('POST', '/v1beta/models/gemini-3.1-flash-lite:generateContent'),
        true,
    );
    assert.equal(isAllowed('POST', '/v1beta/interactions'), true);

    assert.equal(isAllowed('GET', '/v1beta/models'), false);
    assert.equal(isAllowed('DELETE', '/v1beta/models/x'), false);
    assert.equal(isAllowed('POST', '/v1beta/models/x:streamGenerateContent'), false);
    assert.equal(isAllowed('POST', '/v1beta/files'), false);
    assert.equal(isAllowed('GET', '/v1beta/models/../../etc'), false);
});

test('compares secrets exactly', () => {
    assert.equal(secretMatches(SECRET, SECRET), true);
    assert.equal(secretMatches(`${SECRET}x`, SECRET), false);
    assert.equal(secretMatches('', SECRET), false);
    assert.equal(secretMatches(undefined, SECRET), false);
});

test('rejects requests without the secret and never forwards them', async () => {
    await withRelay(async ({ base, seen }) => {
        const response = await fetch(`${base}/v1beta/models/gemini-3.1-flash-lite`, {
            headers: { 'x-goog-api-key': 'k' },
        });

        assert.equal(response.status, 401);
        assert.equal(seen.length, 0);
    });
});

test('rejects paths that are not relayed', async () => {
    await withRelay(async ({ base, seen }) => {
        const response = await fetch(`${base}/v1beta/files`, {
            method: 'POST',
            headers: { 'x-relay-secret': SECRET },
        });

        assert.equal(response.status, 404);
        assert.equal(seen.length, 0);
    });
});

test('forwards the request with only the key and content type', async () => {
    await withRelay(async ({ base, seen, logs }) => {
        const response = await fetch(
            `${base}/v1beta/models/gemini-3.1-flash-lite:generateContent`,
            {
                method: 'POST',
                headers: {
                    'x-relay-secret': SECRET,
                    'x-goog-api-key': 'user-gemini-key',
                    'content-type': 'application/json',
                    cookie: 'session=abc',
                },
                body: JSON.stringify({ contents: [] }),
            },
        );

        assert.equal(response.status, 200);
        assert.deepEqual(await response.json(), { ok: true });
        assert.equal(seen.length, 1);
        assert.equal(seen[0].url, '/v1beta/models/gemini-3.1-flash-lite:generateContent');
        assert.equal(seen[0].headers['x-goog-api-key'], 'user-gemini-key');
        assert.equal(seen[0].headers['x-relay-secret'], undefined);
        assert.equal(seen[0].headers.cookie, undefined);
        assert.equal(seen[0].body, '{"contents":[]}');

        // Logs carry no key, secret or body.
        const logged = logs.join('\n');
        assert.ok(!logged.includes('user-gemini-key'));
        assert.ok(!logged.includes(SECRET));
        assert.ok(!logged.includes('contents'));
    });
});

test('answers the health check without the secret', async () => {
    await withRelay(async ({ base }) => {
        const response = await fetch(`${base}/healthz`);

        assert.equal(response.status, 200);
    });
});
