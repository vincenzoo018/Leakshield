# TrackNgo

TrackNGo Mati — document management and monitoring system for the Office of the Mayor of Mati.

## Requirements

| Tool | Version |
|---|---|
| PHP | **8.4 or newer** (the locked Laravel 13 / Symfony 8.1 packages need PHP 8.4.1+) |
| Composer | 2.x |
| Node.js | 22.x |
| Database | MySQL (local development) — SQLite works too |

> If `composer install` says *"Your lock file does not contain a compatible set of packages"* and lists
> `requires php >=8.4.1`, your PHP is too old. Upgrade PHP (in Laragon: *Menu → PHP → Version*) — do not run
> `composer update` to work around it, that changes the package versions for everyone.

## First-time setup (after cloning)

```bash
composer install
cp .env.example .env          # then set DB_CONNECTION / DB_DATABASE etc. and the TURNSTILE_* keys (see below)
php artisan key:generate
php artisan migrate --seed
npm install
npm run build                 # or `npm run dev` while working on the frontend
```

## After pulling new changes

```bash
composer install              # installs exactly what composer.lock says
npm install
php artisan migrate           # applies any new migrations
npm run build
```

## Overdue notices (ARTA monitor, CART)

The CART module checks every active document against its ARTA processing period. Nothing is ever approved
automatically: when a document passes its deadline it stays with the person holding it, who gets an overdue notice
by SMS and email (1st Notice, 2nd Notice, Final Notice, each sent once), and CART is alerted. Run the scheduler so
it runs every five minutes:

```bash
php artisan schedule:work     # development
# production: a cron entry for `php artisan schedule:run` every minute
```

Without the scheduler it still runs (at most once a minute) whenever CART pages are open. Settings are in
`config/arta.php`; set `ARTA_COUNT_WORKING_DAYS=true` in `.env` to count Monday–Friday only.

## Email notifications

Important events are emailed: completed / released / ready-for-release / extended documents, overdue notices (the
person holding the document; the applicant once at the Final Notice) and documents returned for correction. The
Receiving Clerk must record every applicant's email address and a real mobile number. Every email is logged in
**Admin → Email Dashboard**, where failed ones can be retried after the address is corrected.

1. In your local `.env` (never in `.env.example` or Git) set the Gmail account and a Google **App Password**
   (Google Account → Security → 2-Step Verification → App passwords; never the normal password):
   ```
   MAIL_MAILER=smtp
   MAIL_SCHEME=smtp
   MAIL_HOST=smtp.gmail.com
   MAIL_PORT=587
   MAIL_USERNAME=your-account@gmail.com
   MAIL_PASSWORD=your-16-letter-app-password
   MAIL_FROM_ADDRESS="your-account@gmail.com"
   MAIL_FROM_NAME="TrackNGo Mati"
   TRACKNGO_EMAIL_ENABLED=true
   TRACKNGO_EMAIL_BLOCKED_DOMAINS=mati.com   # demo accounts' placeholder domain: never emailed
   ```
2. `php artisan migrate`, then `php artisan config:clear`.
3. Check the setup: `php artisan email:test you@gmail.com` (at most 5 per day).
4. Emails are sent by the queue. `php artisan schedule:work` (or the production cron) runs the queue every minute;
   `composer dev` / `php artisan queue:work` can run as well.

Limits are in `.env`: `TRACKNGO_EMAIL_MAX_PER_DAY` (default 50; extra emails wait, they are not dropped),
`TRACKNGO_EMAIL_MAX_PER_RECIPIENT_PER_DAY` and `TRACKNGO_EMAIL_MAX_ATTEMPTS`. "Sent" means the mail server accepted
the message; a bounce can still arrive in the sending mailbox later. Set `TRACKING_URL` so links in emails open on
phones (e.g. `http://192.168.1.5:8000`).

## Login captcha (Cloudflare Turnstile)

The login and forgot-password forms carry a Cloudflare Turnstile check, confirmed on the server before the password
is looked at. It **fails closed**: without keys, or when Cloudflare cannot be reached, nobody can log in.

1. In the Cloudflare dashboard (Turnstile → the widget → Hostname Management) list every address people open
   TrackNGo on: `localhost` for local testing and the live domain before deploying. Turnstile does not run on an IP
   address such as `192.168.1.5` (the widget shows "Unable to connect to website", error 110200), so a LAN
   deployment needs a domain name. With `APP_ENV=local`, pages opened on `http://127.0.0.1:8000` (what
   `php artisan serve` prints) move to `http://localhost:8000` by themselves.
2. In your local `.env` (never in `.env.example` or Git):
   ```
   TURNSTILE_ENABLED=true
   TURNSTILE_SITE_KEY=your-site-key
   TURNSTILE_SECRET_KEY=your-secret-key
   ```
   For a quick local setup without the real keys, Cloudflare's test keys always pass: site
   `1x00000000000000000000AA`, secret `1x0000000000000000000000000000000AA`. They are refused when
   `APP_ENV=production`.
3. `php artisan config:clear`. The server must reach `https://challenges.cloudflare.com` (and so must the
   browsers); failures are written to `storage/logs/laravel.log`.

## LeakShield: Data Leak Prevention Monitor

LeakShield is the **LeakShield DLP** tab. It scans administrator-approved folders for sensitive personal data with
**Microsoft Presidio** (Analyzer + Anonymizer, spaCy NER, custom recognizers for TIN, SSS, PhilHealth, Pag-IBIG, PhilSys,
student IDs and PH mobile numbers, Luhn-checked card numbers and secrets). It masks every finding before anything is
stored, raises Low / Medium / High alerts when a file matches a data protection policy, and keeps a metadata-only audit
log: file name, path, SHA-256, rule, count and time. It only reads files; it never moves, changes or deletes them.

| Role | Account (demo) | In LeakShield |
|---|---|---|
| Administrator | `admin@mati.com` | Approved folders and file types, alert recipients, settings, audit log (one sidebar entry, sections as tabs) |
| Data Protection Officer | `dpo@mati.com` | Detection rules and policy thresholds (define + approve), resolve alerts, audit log, compliance reports |
| Security Analyst | `analyst@mati.com` | Run scans, investigate alerts (Valid / False positive), scan history, masked reports |

All demo passwords are `password123`. The DPO and the Security Analyst work only in LeakShield and never receive documents.
Permissions are in `config/leakshield.php` and are checked on every request.

**Setup** (Python 3.10–3.12):

```bash
python -m venv leakshield/.venv
leakshield/.venv/Scripts/python -m pip install -r leakshield/requirements.txt    # macOS/Linux: leakshield/.venv/bin/python
leakshield/.venv/Scripts/python -m spacy download en_core_web_sm
php artisan migrate                                  # LeakShield tables, roles, detection rules, default policies
php artisan db:seed --class=LeakShieldSeeder         # DPO / analyst accounts, 4 demo folders, alert recipients
php artisan leakshield:samples                       # synthetic (Faker) test files in storage/app/leakshield/approved
php artisan leakshield:health                        # checks Python, Presidio and the spaCy model
```

Then sign in as the analyst and press **Run scan** (or `php artisan leakshield:scan`). Folders with an hourly / daily /
weekly schedule are scanned by the scheduler (`php artisan schedule:work`). Scan only synthetic test data, never real
personal records. Folders can be approved only inside `LEAKSHIELD_ALLOWED_ROOTS` (default `storage/app/leakshield`).
Alert emails go through TrackNGo's email queue (they need `TRACKNGO_EMAIL_ENABLED=true`). Engine tests:
`cd leakshield && .venv/Scripts/python -m pytest`.

LeakShield keeps its metadata (scans, masked findings, alerts, rules, audit log) in TrackNGo's own MySQL database, in the
`leakshield_*` tables; view them with HeidiSQL or phpMyAdmin. `php artisan leakshield:database` shows the row counts.
Backups (Settings → Back up now, and daily at 1:00 AM) are JSON copies of those tables in
`storage/app/leakshield/backups`; masked weekly reports are saved in `storage/app/leakshield/reports`. Optional: set
`LEAKSHIELD_DB_CONNECTION=leakshield` (and enable `pdo_sqlite`) to keep them in a separate SQLite file instead.

## Tests and CI

```bash
php artisan test
```

GitHub Actions (`.github/workflows/tests.yml`) installs the app, runs the migrations, builds the frontend and runs
the test suite — those must pass. ESLint, Prettier, TypeScript, Pint and PHPStan also run but are **advisory**
(shown in the log, not failing the build) because the codebase predates them; remove `continue-on-error` from a
step once that check passes.
