import assert from 'node:assert/strict';
import test from 'node:test';

import handler from './netlify/functions/gemini.mjs';

const SECRET = 'test-relay-secret-0123456789abcdef';

test('forwards an allowed request and strips relay-only headers', async () => {
    const originalFetch = globalThis.fetch;
    const seen = [];
    process.env.RELAY_SECRET = SECRET;
    process.env.GEMINI_UPSTREAM = 'https://example.test';
    globalThis.fetch = async (url, options) => {
        seen.push({ url, options });

        return new Response(JSON.stringify({ ok: true }), {
            status: 200,
            headers: { 'content-type': 'application/json' },
        });
    };

    try {
        const response = await handler(new Request(
            'https://relay.test/v1beta/models/gemini-test:generateContent?x=1',
            {
                method: 'POST',
                headers: {
                    'x-relay-secret': SECRET,
                    'x-goog-api-key': 'gemini-key',
                    'content-type': 'application/json',
                    cookie: 'must-not-forward',
                },
                body: '{"contents":[]}',
            },
        ));

        assert.equal(response.status, 200);
        assert.deepEqual(await response.json(), { ok: true });
        assert.equal(seen[0].url, 'https://example.test/v1beta/models/gemini-test:generateContent?x=1');
        assert.equal(seen[0].options.headers.get('x-goog-api-key'), 'gemini-key');
        assert.equal(seen[0].options.headers.get('x-relay-secret'), null);
        assert.equal(seen[0].options.headers.get('cookie'), null);
    } finally {
        globalThis.fetch = originalFetch;
        delete process.env.GEMINI_UPSTREAM;
        delete process.env.RELAY_SECRET;
    }
});

test('rejects missing secrets and disallowed paths', async () => {
    process.env.RELAY_SECRET = SECRET;

    try {
        assert.equal(
            (await handler(new Request('https://relay.test/v1beta/files', {
                method: 'POST',
                headers: { 'x-relay-secret': SECRET },
            }))).status,
            404,
        );
        assert.equal(
            (await handler(new Request('https://relay.test/v1beta/models/gemini-test'))).status,
            401,
        );
    } finally {
        delete process.env.RELAY_SECRET;
    }
});

test('refuses to relay when the secret is missing or too short', async () => {
    process.env.RELAY_SECRET = 'short';

    try {
        const response = await handler(new Request('https://relay.test/v1beta/models/gemini-test', {
            headers: { 'x-relay-secret': 'short' },
        }));

        assert.equal(response.status, 500);
    } finally {
        delete process.env.RELAY_SECRET;
    }
});
