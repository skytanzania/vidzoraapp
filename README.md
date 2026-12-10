# VIDZORA AI STUDIO

AI video app for Google Play: **text → video** and **photo → video**, 12 languages, credits, PRO subscription, rewarded ads, and a mobile-money top-up website.
By SKY TANZANIA TECHNOLOGY.

```
vidzora/
├── backend/api.php        ← upload to your server (API, web pages, top-up)
├── backend/admin.php      ← upload next to api.php (full admin panel)
├── backend/vidzora_database.sql ← import in phpMyAdmin
├── app/                   ← Flutter app (Android)
│   ├── lib/               ← all app code
│   ├── setup_android.sh   ← run once to generate the Android project
│   └── assets/            ← app icon
└── store-assets/          ← Play Store icon (512) + feature graphic (1024×500)
```

## How it works

1. The user writes a prompt (any language) or picks a photo, chooses an AI model, style, format and length.
2. The app calls `api.php?action=generate`. The server takes the credits, optionally translates the prompt to English, and sends the job to **fal.ai** (Kling, Wan, MiniMax…).
3. fal.ai calls the server back when the video is ready (webhook). The app also polls, so it works even if the webhook is blocked.
4. If generation fails or times out (40 min), the credits are **refunded automatically**.
5. The user plays, saves to gallery, shares, reports or deletes the video.

Languages: English, Kiswahili, Français, Español, Português, العربية (right-to-left), हिन्दी, 中文, Русский, Deutsch, Bahasa Indonesia, Türkçe. Add more in `app/lib/l10n.dart`.

---

## 1. Server (cPanel or your Contabo server)

Needs PHP 8.1+ with `pdo_mysql`, `curl`, `gd`, `openssl`, and HTTPS.

1. Create a MySQL database and user in cPanel, then in phpMyAdmin **Import** `backend/vidzora_database.sql` (all 13 tables + starting models, products and settings). Optional: `api.php` also creates them itself on first run.
2. Create the subdomain `vidzoraai.salesmaster.co.tz` (with SSL — AutoSSL / Let's Encrypt in cPanel) and upload `backend/api.php` into its folder.
3. Edit the **CONFIG** block at the top of `api.php`:

| Setting | What to put |
|---|---|
| `BASE_URL` | `https://vidzoraai.salesmaster.co.tz` (no trailing slash) |
| `DB_*` | your database name, user and password |
| `FAL_KEY` | fal.ai → Dashboard → Keys (add billing credit on fal.ai first) |
| `WEBHOOK_SECRET`, `ACCOUNT_SALT` | two long random strings (never change `ACCOUNT_SALT` later) |
| `ADMIN_PASSWORD` | setup key used once to create the first admin.php owner account |
| `GOOGLE_SA_FILE` | path to the Play service-account JSON, **outside** public_html |
| `OPENROUTER_KEY` | optional — turns on "Enhance with AI" and auto-translation of non-English prompts |
| `SONICPESA_*` | optional — mobile money on the top-up website |

4. Open `https://YOUR-DOMAIN/api.php?action=config` once. The tables are created automatically.
5. Upload `backend/admin.php` into the same folder, open `https://YOUR-DOMAIN/admin.php` and create the **owner** account. The setup key is `ADMIN_PASSWORD` from api.php (only needed this once).
6. Cron job in cPanel (every 5 minutes) — finishes stuck jobs and pending mobile money orders:
   ```
   */5 * * * * curl -s "https://YOUR-DOMAIN/api.php?action=cron&k=YOUR_WEBHOOK_SECRET" >/dev/null
   ```

### Admin panel (`admin.php`)
Staff accounts with roles — **owner** (everything), **admin** (everything except staff), **support** (users, videos, reports), **finance** (users, credits, payments, ledger). Every action is written to the Activity log.

- **Dashboard** — users, active today, PRO, videos, success rate, credits spent/held, Play sales, mobile money (TZS), ads, open reports, 14-day chart, setup warnings
- **Users** — search (email, name, ID, device, IP), filters, CSV export; per user: add/remove credits with a note, set PRO until a date, edit profile, set password, ban/unban, log out all devices, delete account, full video/credit/payment history
- **Videos** — filter by status/model/user, search prompts, play the video, check with the engine, stop + refund, refund, hide, delete, CSV
- **Reports** — watch the reported video, hide it, hide + ban the creator, or close
- **AI Models** — add/edit/duplicate/switch on-off/delete, with a live preview of the request sent to fal.ai and price per length
- **Products** — Play credit packs, PRO subscription, TZS web packs
- **Payments** — Google Play orders, subscriptions, mobile money (re-check with SonicPesa, mark paid by hand), rewarded ads, CSV
- **Credits ledger** — every credit movement, 30-day totals, give credits to a list of emails or to all users
- **Settings** — sign-up credits, ads, limits, blocked words, minimum app version, maintenance message
- **System** — health checks, URLs to configure, storage, maintenance tools (check stuck videos, clear rate limits, delete unused photos, delete old failed videos, reset Google token)

**AI models are managed from the admin panel**, not in the app. When fal.ai releases a new model you add it with no app update:
- `endpoint` = the id on the model's fal.ai API page (e.g. `fal-ai/kling-video/v2.5-turbo/pro/text-to-video`)
- `input template` = JSON with placeholders `{prompt} {negative} {image_url} {duration} {duration_int} {aspect}`. Field names come from the model's "Input schema" on fal.ai.
- `credits/sec` sets the price.

Seeded models (input fields checked against fal.ai's API pages):

| Model | Mode | Lengths | Default price | Notes |
|---|---|---|---|---|
| Kling 2.5 Turbo | Text → Video | 5, 10 s | 10 credits/s | 16:9, 9:16, 1:1 |
| Wan 2.6 | Text → Video | 5, 10, 15 s | 12 credits/s | 720p, 5 formats |
| MiniMax H3 Max Turbo | Text → Video | — | — | **inactive** — check its schema on fal.ai, then activate |
| Kling 2.5 Turbo | Photo → Video | 5, 10 s | 10 credits/s | |
| Kling 3.0 Pro + Audio | Photo → Video | 5, 10, 15 s | 20 credits/s | PRO only, with sound |

### Set your prices so you never lose money
Look up each model's price on fal.ai (Pricing / the model page). Then:

`credits_per_sec ≥ (fal cost per second in USD) ÷ (your USD revenue per credit)`

Example: if you sell 550 credits for $4.99, Google keeps 15% → you get ≈ $4.24 → **$0.0077 per credit**. A model costing $0.07/s on fal needs at least 0.07 ÷ 0.0077 ≈ **9 credits/s**; 10–12 leaves margin. Do the same check for sign-up bonus credits and ad rewards (Settings), since those are free to the user but cost you real fal money.

---

## 2. fal.ai
1. Sign up at fal.ai, add credit, create an API key → `FAL_KEY`.
2. Nothing else: webhooks go to `api.php?action=fal_webhook` automatically.

## 3. Google Play Console
1. Create the app with package name **`tz.co.skytanzania.vidzora`** (or change it in `app/lib/config.dart`, `api.php` `PLAY_PACKAGE`, and `setup_android.sh --org`).
2. **Monetize → Products → In-app products** (consumable) — create, with the same IDs as in the admin panel:
   `vidzora_credits_100`, `vidzora_credits_550`, `vidzora_credits_1200`, `vidzora_credits_3000`
3. **Subscriptions** — create `vidzora_pro_monthly` with a monthly base plan.
4. **Service account** (so the server can check purchases):
   Google Cloud Console → create a service account → create a JSON key → upload the JSON to your server outside public_html → set `GOOGLE_SA_FILE`.
   Enable **Google Play Android Developer API** in that Cloud project.
   Play Console → **Users and permissions** → invite the service-account email → give "View financial data" and "Manage orders and subscriptions".
5. **License testing**: add your Gmail under Settings → License testing so you can buy without being charged.
6. Billing only works on an app installed from Play (internal testing track is enough).

## 4. AdMob (rewarded ads)
1. Create the app in AdMob → copy the **App ID** → replace the test ID in `app/android/app/src/main/AndroidManifest.xml`.
2. Create a **Rewarded** ad unit → put its ID in admin → Settings → "AdMob rewarded ad unit ID". Until then Google's test unit is used.
3. In the ad unit settings turn on **Server-side verification** with callback URL:
   `https://YOUR-DOMAIN/api.php/admob-ssv`
   Credits are only given by the server after Google calls this URL, so fake rewards are impossible.

## 5. Build the app
Install Flutter 3.38 or newer and Android Studio. Then:

```bash
cd app
# 1. set apiBase in lib/config.dart to https://YOUR-DOMAIN/api.php
bash setup_android.sh            # generates android files, icons, runs tests
flutter run                      # try on your phone
```

Release signing (once):
```bash
keytool -genkey -v -keystore ~/vidzora-upload.jks -keyalg RSA -keysize 2048 -validity 10000 -alias upload
```
Create `app/android/key.properties` (keep it secret, never commit it):
```
storePassword=YOUR_PASSWORD
keyPassword=YOUR_PASSWORD
keyAlias=upload
storeFile=/home/YOU/vidzora-upload.jks
```
Build and upload `build/app/outputs/bundle/release/app-release.aab`:
```bash
flutter build appbundle --release
```
For every update, raise `version:` in `pubspec.yaml` **and** `appVersion` in `lib/config.dart`. To force old versions to update, set "Minimum app version" in admin → Settings.

## Automatic APK + AAB builds (GitHub Actions)
Every push to `main` builds the app in the cloud (`.github/workflows/build-android.yml`):
1. **Actions** tab → "Build Android (APK + AAB)" shows progress (about 10 minutes).
2. When it finishes, download the files from **Releases** (`build-N`): the `.apk` to install on a phone, the `.aab` for Google Play.
3. Each build gets a higher version code automatically, so Play accepts every new upload.
4. **Signing:** add 4 repository secrets (Settings → Secrets and variables → Actions): `KEYSTORE_BASE64`, `KEYSTORE_PASSWORD`, `KEY_ALIAS`, `KEY_PASSWORD`. Without them the build uses a debug key: the APK installs for testing, but Google Play rejects that AAB.
5. To rebuild without code changes: Actions → the workflow → **Run workflow**.

## 6. Google Play policies — already handled, fill the forms the same way
- **AI-generated content policy**: blocked-word filter + fal safety checker on every request; **Report** button on every video; Reports page in admin (review them); "AI-generated" label on the player.
- **Account deletion**: in the app (Profile → Delete account) and on the web: `https://YOUR-DOMAIN/api.php?page=delete-account` — paste this URL in Play Console → Data safety.
- **Privacy policy URL**: `https://YOUR-DOMAIN/api.php?page=privacy`
- **Payments policy**: digital credits in the app are sold **only** through Google Play Billing. The mobile money page (`?page=topup`) is a separate website. **Do not link to it, mention it or show its prices anywhere inside the app or the store listing** — that breaks Play's payments policy and can get the app removed. Share it on WhatsApp, your website, social media.
- **Data safety form**: collects email, name, photos (user uploads), app interactions, purchase history, device IDs (ads/fraud); data is encrypted in transit; users can request deletion.
- **Content rating**: answer that users can generate content with AI and that there is in-app reporting. Target audience: 18+ (or 13+) — not children.
- **Ads**: declare "Contains ads". The app asks for GDPR consent automatically (UMP) in the EEA/UK.

## 7. Mobile money top-up website (Tanzania)
`https://YOUR-DOMAIN/api.php?page=topup` — Swahili/English. Users log in with their app email and password, pick a package (TZS prices set in admin → Products, kind `web`), enter their phone, confirm with PIN; credits appear in the app instantly. Uses SonicPesa (`/api/v1/payment/create_order`, `/order_status`), every payment is re-checked with SonicPesa before credits are added. SonicPesa webhook URL: `https://YOUR-DOMAIN/api.php?action=mm_webhook`.

## API reference (app ↔ server)
All calls: `POST api.php?action=NAME`, JSON body, header `Authorization: Bearer TOKEN`.

| Action | Body | Returns |
|---|---|---|
| `config` | — | models, products, styles, ad settings, URLs |
| `register` / `login` | email, password, (name, lang, device_id) | token, user |
| `forgot_password` / `reset_password` | email / email, code, password | — / token, user |
| `me`, `update_profile`, `change_password`, `logout`, `delete_account` | | |
| `upload_image` | multipart `image` | file |
| `enhance_prompt` | prompt | prompt |
| `generate` | model, prompt, negative, style, aspect, duration, image | job, credits |
| `job` / `jobs` / `delete_job` / `report` | id / before / id / id, reason | |
| `ledger` | — | credit history |
| `play_verify` | product_id, purchase_token | result, user |

## Tested
The backend was run against MariaDB with a mock fal.ai server: sign-up bonus, login, text→video and photo→video jobs to completion, failed job with automatic refund, blocked prompt, PRO-only model, not-enough-credits, pagination, report, delete, account deletion, AdMob signature check (valid, duplicate, forged), admin panel and all web pages.
The Flutter app could not be compiled in my environment (no Flutter SDK there); `setup_android.sh` runs `flutter analyze` and the translation test on your machine — send me any error it prints.
