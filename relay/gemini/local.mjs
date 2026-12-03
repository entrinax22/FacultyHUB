import { createServer } from 'node:http';

import handler from './netlify/functions/gemini.mjs';

const port = Number(process.env.PORT ?? 8899);

if (!process.env.RELAY_SECRET?.trim()) {
    throw new Error('Set RELAY_SECRET before starting the local relay.');
}

createServer(async (req, res) => {
    try {
        const chunks = [];

        for await (const chunk of req) {
            chunks.push(chunk);
        }

        const headers = new Headers();

        for (const [name, value] of Object.entries(req.headers)) {
            if (typeof value === 'string') {
                headers.set(name, value);
            }
        }

        const request = new Request(`http://localhost${req.url ?? '/'}`, {
            method: req.method,
            headers,
            body: chunks.length ? Buffer.concat(chunks) : undefined,
        });
        const response = await handler(request);

        res.writeHead(response.status, Object.fromEntries(response.headers));
        res.end(Buffer.from(await response.arrayBuffer()));
    } catch {
        res.writeHead(500, { 'content-type': 'application/json' });
        res.end(JSON.stringify({ error: { code: 500, message: 'Local relay error.' } }));
    }
}).listen(port, () => {
    console.log(`Local Gemini relay listening on http://localhost:${port}`);
});
