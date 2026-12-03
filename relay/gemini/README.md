# Gemini relay

Google refuses Gemini API requests from some server locations with HTTP 400
`FAILED_PRECONDITION`: "User location is not supported for the API use". This
relay runs as a Netlify Function in a supported region and forwards
FacultyHUB's Gemini requests to Google. The app server and database stay where
they are.

```
FacultyHUB (Render) --> relay (Netlify Function) --> Gemini API
                         requires X-Relay-Secret
```

- Only the Gemini paths FacultyHUB uses are forwarded, and only to Google.
- Requests without the shared secret are rejected and never forwarded.
- The Gemini key travels in `x-goog-api-key`; the relay never stores or logs
  it. It does not log request or response bodies.
- No dependencies. Node 22 or newer.

## Deploy to Netlify

The function runs in US East (Ohio). Netlify ends a function after 60
seconds, so the relay gives Gemini at most 55 seconds per request. Deploy with
the Netlify CLI from this folder (the dashboard's Git import is not needed):

```sh
cd relay/gemini
npx netlify-cli login
npx netlify-cli sites:create --name facultyhub-gemini-relay
npx netlify-cli deploy --prod --no-build --dir public --functions netlify/functions
```

Always pass `--dir` and `--functions`: without them the CLI can pick the
repository root and publish Laravel's `public/` folder instead of the relay.

1. Set `RELAY_SECRET` in Netlify (Project configuration > Environment
   variables), then redeploy. It must be at least 32 characters. Generate one
   locally without committing it:

   ```sh
   node -e "process.stdout.write(require('crypto').randomBytes(24).toString('hex'))"
   ```

   If the team enables Netlify team login for new projects, turn it off for
   this site (Access & security > Visitor access). The relay secret protects
   it; with team login on, Render gets a login page instead of the relay.

2. Check that the deployed site URL's `/healthz` endpoint returns `ok`.

3. In Render, set these environment variables on the FacultyHUB service and
   redeploy:

   | Variable | Value |
   |---|---|
   | `GEMINI_BASE_URL` | the Netlify site URL |
   | `GEMINI_RELAY_SECRET` | the same value as `RELAY_SECRET` |

4. In FacultyHUB, open AI Settings and run Check Status. It should report
   "API key and selected model are active."

Leave both variables empty locally: the app then calls Google directly.

## Update or rotate

- Code changes: rerun the `deploy` command above.
- New secret: update `RELAY_SECRET` in Netlify and `GEMINI_RELAY_SECRET` in
  Render, then redeploy both services.

## Test

```sh
cd relay/gemini
node --test
```

To run the function locally on port 8899 (set `RELAY_SECRET` first, at
least 32 characters), use `npm run local`.
