import { isAllowed, secretMatches } from '../../server.mjs';

const GOOGLE_ORIGIN = 'https://generativelanguage.googleapis.com';
const MAX_BODY_BYTES = 10 * 1024 * 1024;
// Netlify stops synchronous functions at 60 seconds; leave room to answer.
const UPSTREAM_TIMEOUT_MS = 55_000;
const MIN_SECRET_LENGTH = 32;

function jsonResponse(status, message) {
    return new Response(JSON.stringify({ error: { code: status, message } }), {
        status,
        headers: { 'content-type': 'application/json' },
    });
}

function relayPath(request) {
    const { pathname } = new URL(request.url);
    const functionPrefix = '/.netlify/functions/gemini';

    return pathname.startsWith(functionPrefix)
        ? pathname.slice(functionPrefix.length) || '/'
        : pathname;
}

export default async function handler(request) {
    const path = relayPath(request);

    if (request.method === 'GET' && path === '/healthz') {
        return new Response('ok', { status: 200 });
    }

    const secret = process.env.RELAY_SECRET?.trim();

    if (!secret || secret.length < MIN_SECRET_LENGTH) {
        return jsonResponse(500, 'The relay is not configured.');
    }

    if (!secretMatches(request.headers.get('x-relay-secret'), secret)) {
        return jsonResponse(401, 'Missing or invalid relay secret.');
    }

    if (!isAllowed(request.method, path)) {
        return jsonResponse(404, 'This path is not relayed.');
    }

    let body;

    if (request.method === 'POST') {
        body = await request.arrayBuffer();

        if (body.byteLength > MAX_BODY_BYTES) {
            return jsonResponse(413, 'Request body is too large.');
        }
    }

    const headers = new Headers();

    for (const name of ['x-goog-api-key', 'content-type']) {
        const value = request.headers.get(name);

        if (value) {
            headers.set(name, value);
        }
    }

    try {
        const upstream = process.env.GEMINI_UPSTREAM?.replace(/\/$/, '') || GOOGLE_ORIGIN;
        const url = new URL(request.url);
        const response = await fetch(`${upstream}${path}${url.search}`, {
            method: request.method,
            headers,
            body,
            signal: AbortSignal.timeout(UPSTREAM_TIMEOUT_MS),
        });

        return new Response(await response.arrayBuffer(), {
            status: response.status,
            headers: {
                'content-type': response.headers.get('content-type') || 'application/json',
            },
        });
    } catch {
        return jsonResponse(502, 'The relay could not reach Gemini.');
    }
}

export const config = {
    path: ['/healthz', '/v1beta/*'],
};

