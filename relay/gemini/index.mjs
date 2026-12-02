import { createRelay } from './server.mjs';

const port = Number(process.env.PORT ?? 8080);

// Trimmed: secrets stored from a shell often carry a trailing newline/BOM.
createRelay({ secret: process.env.RELAY_SECRET?.trim() }).listen(port, () => {
    console.log(`Gemini relay listening on ${port}`);
});
