/**
 * Gemini relay for FacultyHUB.
 *
 * Google refuses Gemini API requests from some server locations ("User
 * location is not supported"). This relay runs in a supported region (e.g.
 * a Netlify Function in US East) and forwards only Gemini requests to Google.
 *
 * - Requests must carry X-Relay-Secret (compared in constant time).
 * - Only the Gemini paths FacultyHUB uses are forwarded, only to Google.
 * - The Gemini API key passes through in x-goog-api-key and is never stored
 *   or logged; neither are request or response bodies.
 */
import { createHash, timingSafeEqual } from 'node:crypto';
import { createServer } from 'node:http';

const GOOGLE_ORIGIN = 'https://generativelanguage.googleapis.com';
const MAX_BODY_BYTES = 10 * 1024 * 1024;
const UPSTREAM_TIMEOUT_MS = 120_000;
const MIN_SECRET_LENGTH = 32;

// GET  /v1beta/models/{model}                  (status check)
// POST /v1beta/models/{model}:generateContent  (grading, drafts, plagiarism)
// POST /v1beta/interactions                    (playground)
const ROUTES = [
    { method: 'GET', pattern: /^\/v1beta\/models\/[A-Za-z0-9._-]+$/ },
    {
        method: 'POST',
        pattern: /^\/v1beta\/models\/[A-Za-z0-9._-]+:generateContent$/,
    },
    { method: 'POST', pattern: /^\/v1beta\/interactions$/ },
];

export function isAllowed(method, path) {
    return ROUTES.some(
        (route) => route.method === method && route.pattern.test(path),
    );
}

export function secretMatches(given, expected) {
    if (typeof given !== 'string' || given === '') {
        return false;
    }

    // Hash both so the comparison is constant-time whatever their lengths.
    const digest = (value) => createHash('sha256').update(value).digest();

    return timingSafeEqual(digest(given), digest(expected));
}

function send(res, status, message) {
    res.writeHead(status, { 'content-type': 'application/json' });
    res.end(JSON.stringify({ error: { code: status, message } }));
}

async function readBody(req) {
    const chunks = [];
    let size = 0;

    for await (const chunk of req) {
        size += chunk.length;

        if (size > MAX_BODY_BYTES) {
            throw Object.assign(new Error('too large'), { status: 413 });
        }

        chunks.push(chunk);
    }

    return Buffer.concat(chunks);
}

export function createRelay({ secret, upstream = GOOGLE_ORIGIN, log = console.log }) {
    if (typeof secret !== 'string' || secret.length < MIN_SECRET_LENGTH) {
        throw new Error(
            `RELAY_SECRET must be at least ${MIN_SECRET_LENGTH} characters.`,
        );
    }

    return createServer(async (req, res) => {
        const started = Date.now();
        const { pathname, search } = new URL(req.url ?? '/', 'http://relay');
        const done = (status) =>
            log(`${req.method} ${pathname} ${status} ${Date.now() - started}ms`);

        if (req.method === 'GET' && pathname === '/healthz') {
            res.writeHead(200, { 'content-type': 'text/plain' });
            res.end('ok');

            return;
        }

        if (!secretMatches(req.headers['x-relay-secret'], secret)) {
            send(res, 401, 'Missing or invalid relay secret.');
            done(401);

            return;
        }

        if (!isAllowed(req.method, pathname)) {
            send(res, 404, 'This path is not relayed.');
            done(404);

            return;
        }

        try {
            const body = req.method === 'POST' ? await readBody(req) : undefined;
            const headers = {};

            for (const name of ['x-goog-api-key', 'content-type']) {
                if (req.headers[name]) {
                    headers[name] = req.headers[name];
                }
            }

            const response = await fetch(`${upstream}${pathname}${search}`, {
                method: req.method,
                headers,
                body,
                signal: AbortSignal.timeout(UPSTREAM_TIMEOUT_MS),
            });

            res.writeHead(response.status, {
                'content-type':
                    response.headers.get('content-type') ?? 'application/json',
            });
            res.end(Buffer.from(await response.arrayBuffer()));
            done(response.status);
        } catch (error) {
            const status = error?.status === 413 ? 413 : 502;

            send(
                res,
                status,
                status === 413
                    ? 'Request body is too large.'
                    : 'The relay could not reach Gemini.',
            );
            done(status);
        }
    });
}
