# Gemini relay

Google refuses Gemini API requests from some server locations with HTTP 400
`FAILED_PRECONDITION`: "User location is not supported for the API use". The
production server (Render, Singapore) is one of them. This relay runs on
Cloud Run in a supported US region and forwards FacultyHUB's Gemini requests
to Google. The app server and database stay where they are.

```
FacultyHUB (Render) ──► relay (Cloud Run, us-central1) ──► Gemini API
                         requires X-Relay-Secret
```

- Only the Gemini paths FacultyHUB uses are forwarded, and only to Google.
- Requests without the shared secret are rejected and never forwarded.
- The Gemini key travels in `x-goog-api-key`; the relay never stores or logs
  it. It doesn't log request or response bodies either.
- No dependencies. Node 22 or newer.

## Deploy (once)

Prerequisites: a Google Cloud project with billing enabled (the Cloud Run
free tier covers this relay's traffic), and the
[Google Cloud CLI](https://cloud.google.com/sdk/docs/install) signed in with
`gcloud auth login`.

1. Select the project and enable the services:

   ```sh
   gcloud config set project YOUR_PROJECT_ID
   gcloud services enable run.googleapis.com cloudbuild.googleapis.com artifactregistry.googleapis.com secretmanager.googleapis.com
   ```

2. Create the relay secret in Secret Manager. Generate a random 48-character
   value (Node's cryptographic generator), store it, then delete the file:

   Run this from your home folder (`cd ~`), not inside the repository, so the
   file can never be committed:

   ```sh
   node -e "process.stdout.write(require('crypto').randomBytes(24).toString('hex'))" > relay-secret.txt
   gcloud secrets create gemini-relay-secret --data-file=relay-secret.txt
   ```

   Open `relay-secret.txt`, copy the value for step 5, then delete the file.

   Then let Cloud Run's runtime service account read it (replace
   PROJECT_NUMBER, shown by `gcloud projects describe YOUR_PROJECT_ID`):

   ```sh
   gcloud secrets add-iam-policy-binding gemini-relay-secret --member="serviceAccount:PROJECT_NUMBER-compute@developer.gserviceaccount.com" --role="roles/secretmanager.secretAccessor"
   ```

3. Deploy, running this from the repository root:

   ```sh
   gcloud run deploy facultyhub-gemini-relay --source relay/gemini --region us-central1 --allow-unauthenticated --set-secrets RELAY_SECRET=gemini-relay-secret:latest --memory 256Mi --max-instances 2 --timeout 150
   ```

   `--allow-unauthenticated` is required because the app authenticates with
   the relay secret, not with Google credentials. Note the service URL that
   the command prints, e.g. `https://facultyhub-gemini-relay-xxxx.us-central1.run.app`.

4. Check it is up: opening `SERVICE_URL/healthz` should show `ok`.

5. In Render, set these environment variables on the FacultyHUB service and
   redeploy:

   | Variable | Value |
   |---|---|
   | `GEMINI_BASE_URL` | the service URL from step 3 |
   | `GEMINI_RELAY_SECRET` | the secret from step 2 |

6. In FacultyHUB, open AI Settings and run Check Status. It should report
   "API key and selected model are active."

Leave both variables empty locally: the app then calls Google directly.

## Update or rotate

- Code changes: rerun the step 3 command.
- New secret: `gcloud secrets versions add gemini-relay-secret --data-file=-`,
  redeploy (step 3), then update `GEMINI_RELAY_SECRET` in Render.

## Test

```sh
cd relay/gemini
node --test
```
