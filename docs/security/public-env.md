# Public environment names of the frontend

Purpose: every `NEXT_PUBLIC_*` name the three apps may use, and why its value may be public. Next.js writes the value of such a name into the JavaScript a browser downloads, so none of them can hold a secret.

`scripts/security/scan-secrets.sh bundle` reads the first column of this table. It fails when the client output of a build or a tracked source of `frontend/` uses a name without a row here. A new name therefore needs a row with a reason, in the PR that adds it. Names without the prefix (`API_URL`, `CSP_*`) stay on the server and do not belong here.

| Name | Used by | What it holds | Why it is public |
|---|---|---|---|
| `NEXT_PUBLIC_API_URL` | app, landing, `arm` template | Base address of the API, with `/api/v1` | The API is a public host; access to it is decided by the bearer token, not by its address. The Mini App also accepts call links of this host |
| `NEXT_PUBLIC_APP_ENV` | app, landing, `arm` template | `local`, `ci`, `staging` or `production` | Names the environment only. It switches the gallery, the stub scenarios and indexing at build time, and tags analytics events |
| `NEXT_PUBLIC_APP_URL` | landing template (no code reads it yet) | Address of the Mini App | A public address |
| `NEXT_PUBLIC_BUILD_VERSION` | app | Version of the build, at most 40 characters | Sent with error reports; the build's file names identify it as well |
| `NEXT_PUBLIC_CDN_URL` | app, landing, `arm` template | Address of the public media host | The browser loads the photos from it |
| `NEXT_PUBLIC_LLM_VENDOR` | landing | Name of the text model's provider | The privacy page states it to the reader |
| `NEXT_PUBLIC_POSTHOG_HOST` | app, landing | Address PostHog events go to | The browser sends the events there, and the CSP lists it |
| `NEXT_PUBLIC_POSTHOG_KEY` | app, landing | PostHog **project** key (`phc_…`) | It can only write events and is public by design. The personal key (`phx_…`, `POSTHOG_PERSONAL_API_KEY`) reads data and stays in the backend |
| `NEXT_PUBLIC_SITE_URL` | app, landing | Origin of the landing | A public address, used for canonical, owners' and privacy links |
| `NEXT_PUBLIC_SUPPORT_USERNAME` | landing | Telegram username of the support account | Shown as a contact |
| `NEXT_PUBLIC_TELEGRAM_BOT_USERNAME` | app, landing | Username of the bot | Part of every `t.me` link. The bot's **token** is another value, `TELEGRAM_BOT_TOKEN`, and stays in the backend |
| `NEXT_PUBLIC_TRANSCRIPTION_VENDOR` | landing | Name of the speech-to-text provider | The privacy page states it to the reader |

"Template" means the app's `.env.example` has the name and its code does not read it.
