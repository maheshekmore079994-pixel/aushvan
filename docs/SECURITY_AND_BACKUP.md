# Security, Backup and Recovery

Status: **accepted 2026-11-11** (owner said to continue; no changes requested). Implemented mainly in Phases 1 and 8.

## Authentication and sessions

- Username + password; passwords hashed with Laravel's default (bcrypt/argon2). Minimum length 8.
- Sanctum cookie sessions (HttpOnly, SameSite=Lax, Secure on HTTPS). No tokens in browser storage.
- Native clients (the Android app) use Sanctum **bearer tokens** instead (D-069): `POST /api/v1/auth/token`
  applies the same lock-out and audit as the browser login and returns a token per device; `auth/logout` with
  that token revokes it; a switched-off user loses token access at once. Tokens are kept only by the app, over HTTPS.
  The session is issued to the application's own hosts and to any origin in the private address ranges
  (192.168.x.x, 10.x.x.x, 172.16–31.x.x), so a phone on the shop network needs no setting when the PC's
  address changes (D-058); any other origin is refused at sign-in (`not_shop_network`).
- CSRF protection on all state-changing requests.
- Login rate limiting (per username + IP); temporary lockout after repeated failures.
- Optional 4–6 digit PIN (hashed) used only to *authorise an action* at the counter (pharmacist
  verification, discount override) while another user is logged in. A PIN is not a login.
- Idle timeout configurable (default long for the counter PC, short for remote logins). Owner can end other sessions.
- First-run setup creates the Owner account; there is no default password.

## Authorisation

- Roles and permissions stored as data (`spatie/laravel-permission`), checked in policies / middleware on
  the backend for every endpoint. Frontend hiding is cosmetic only.
- Sensitive permissions: cancel bill, restock returned medicine, stock adjustment, price override,
  discount above limit, ledger reversal, view cost/profit, view prescriptions, manage users, backup/restore,
  reopen day, change GST/licence settings.
- Each permission has a feature test proving a user without it receives 403.

## Input and data safety

- Every request validated by a Form Request class. Eloquent / query builder bindings only — no string-built SQL.
- Output escaped by React by default; no `dangerouslySetInnerHTML` with user data.
- HTTPS required for the hosted deployment; HSTS and standard security headers set.
- Rate limiting on the API in general and tighter on login and export endpoints.
- Mass-assignment protection: explicit `$fillable`, never `$request->all()` into models.

## File uploads

- Allowed: JPEG, PNG, WebP, PDF. Type checked by content, not just extension. Size limit (default 5 MB).
- Stored on a private disk outside the web root with random names; served only through an authorised
  controller. Images re-encoded on upload. No executable types, ever.
- **As built (2026-12-09, D-078):** `app/Domain/Uploads/FileStore.php` (content-sniffed type, GD re-encode to JPEG,
  1280 px / 240 px thumbnail, PDF kept as is), `AttachmentController` (upload and remove need the owner's own
  permission: product manage, `purchases.manage`, `sales.create`). Files are served through a **signed link**
  valid 24 hours (`files.show`, Laravel `signed` middleware) so an `<img>` tag works in the browser and inside the
  Android app; the link is re-made on every page load and cannot be guessed. GIF is accepted and re-encoded; WebP too.

## Audit trail

`audit_logs` records who, when, what and why for: login/logout/failed login, bill cancellation, returns,
price and discount overrides, stock adjustments and write-offs, ledger reversals, product price changes,
user/role changes, settings changes (GST mode, licences, schedules, tax rates), day reopen, backup, restore,
data export, prescription record views. Visible to the Owner under Settings → Audit history. Append-only.

## Personal and prescription data

- Collect the minimum: a walk-in sale needs no personal data; a customer record needs only a name.
- Mobile numbers and addresses are used for billing and udhar only; no marketing messages by default.
- Prescription and patient details are captured only where the drug schedule's configuration requires
  them, are visible only to roles with the permission, and their viewing is audited. They are excluded
  from general exports.
- Customer data can be exported or anonymised on request; transaction records that the law requires the
  shop to keep (bills, drug registers) are retained with the legal minimum of identifying detail.
- Backups are encrypted when they leave the PC/server.
- Legal position (researched 11 Nov 2026): the Digital Personal Data Protection Act 2023 and Rules (notified
  Nov 2025) phase in, with the main duties — notice, consent, security safeguards, breach notification,
  access/correction/erasure — expected from about May 2027; no small-business exemption has been notified
  (secondary sources). The design above is intended to be ready for that. **CONFIRM** exact dates and
  duties with a lawyer before relying on this.

## Backup

**Status 2026-11-26:** built as described in D-059 — `app/Domain/Backup/` (archive, verifier, restorer, folder), `app/Actions/MakeBackup.php`,
Settings → Backup, home-screen reminder and automatic daily copy, `backup:run` / `backup:restore` commands. Not yet
built, marked *(planned)* below: restore screen, encryption, off-site upload, weekly/monthly retention tiers.

### What is backed up
The whole database plus the uploads folder (prescription photos, invoice scans, product images) and a small
manifest (app version, schema version, row counts of key tables, checksums).

### How
| Deployment | Mechanism | Where it goes |
|---|---|---|
| Hosted (MySQL) | PHP-based dump through the application (works on shared hosting where `mysqldump` may be unavailable); `mysqldump` used when present | Server private storage + **download to the shop PC**; optional copy to the owner's cloud drive later |
| Windows local (SQLite) | Consistent snapshot of the database file (`VACUUM INTO`) + uploads, zipped | `%LOCALAPPDATA%\AUSHVAN\backups` (last 7) **and** the backup folder (USB stick / second disk) set in Settings → Backup; encrypted off-site upload *(planned)* |

- **Manual:** Settings → Backup → "Back up now"; the last 7 local copies can be downloaded from the same screen.
- **Automatic (local install):** when a backup folder is set and no verified copy reached it in the last 20 hours, the home screen of a user with `backup.manage` takes one and says where it went. **Scheduled (hosted):** `backup:run --if-due` daily at 21:30 through cron. Offered at Day Closing *(planned with day closing)*.
- **Retention:** last 7 local copies (`BACKUP_KEEP_LOCAL`); nothing is ever deleted from the backup folder. Weekly/monthly tiers *(planned)*.
- **Reminder:** the home screen warns users with `backup.manage` when the last verified backup is older than 48 hours (`BACKUP_DUE_AFTER_HOURS`).
- **Permission:** every backup route needs `backup.manage` (Owner by default). Every attempt, success or failure, is a `backups` row and an audit entry; folder changes, downloads and restores are audited too.

### Verification — a backup is not "successful" until
1. the file exists, is non-empty, and its checksum is recorded;
2. the archive opens and contains the manifest and database dump;
3. the database copy has the checksum recorded in the manifest, opens (SQLite: `integrity_check`; MySQL dump: header
   and statement structure) and the row counts of the 11 key tables match the manifest. The copy in the backup folder
   is verified separately from the local one.

Only then is the backup marked **Verified** and reported as successful. Any failure is shown in red with the reason.

### Restore
- Built: `php artisan backup:restore <file>` (asks for confirmation; `--force` skips it). It verifies the archive, refuses one from another application version (`backup_schema_differs`) or database kind, takes a safety backup of the current data (`before_restore`), then replaces every table except `migrations` and `backups` inside one transaction and recounts the key tables against the manifest. HOW_TO_RUN §10 has the steps, including the desktop build.
- Restore replaces everything; it is never a merge. This is stated on the Backup screen.
- *(planned)* Settings → Backup → Restore (Owner only, password re-entry, typed confirmation); migrating a backup from an older version forward.

## Recovery guide in simple language (to be finalised and rehearsed in Phase 8)

**If the computer breaks or is stolen**
1. Do not panic — your data is in the backup.
2. Get any Windows computer. Install the application (hosted version: just open the web address and log in — nothing was lost).
3. Local version: open the app, choose "Restore from backup", pick the newest backup file from the USB stick or download it from the off-site storage.
4. Wait for the green "Restore complete" message. Check that yesterday's last bill number is there.
5. Enter again, from the paper bill copies, any sales made after that backup.

**If the power goes off while billing** — switch on, open New Sale. The bill you were making is still on
the screen. If it says "already saved as bill no. …", it was saved; just reprint.

**If the internet stops (hosted version)** — the bill on screen is kept. Write urgent sales in the paper
bill book and enter them when the connection returns.

**Every evening** — close the day and press "Back up". Keep the USB stick somewhere other than the shop once a week.

## Checks before go-live (Phase 8)

Permission tests for every endpoint · dependency vulnerability audit (`composer audit`, `npm audit`) ·
upload abuse tests · session/CSRF tests · backup → restore → integrity round trip on both MySQL and SQLite ·
debug mode off, error pages without stack traces · least-privilege database user.

### Security review of 2026-12-09 (developer; the owner's sign-off is still needed)

| Check | Result |
|---|---|
| Permission on every endpoint | `tests/Feature/RouteSecurityTest.php`: every API route except five public ones (`app/status`, `setup`, `auth/login`, `auth/token`, signed `files/{id}`) requires `auth:sanctum` + `active`; every data-changing route either carries a `can:` middleware or is on the test's explained list (FormRequest / controller checks). 118 "forbidden" assertions across the feature tests exercise the roles. The test fails when a new route is added without a permission. |
| Dependency audit | `composer audit`: 17 advisories (Laravel 13.42, Symfony routing / http-kernel / mailer) fixed by updating to Laravel 13.46 and the patched Symfony components — clean. `npm audit`: `ws` fixed by `npm audit fix`; `tar` inside the dev-only `@capacitor/cli` overridden to 8.x in `package.json` — clean. Repeat both before every release. |
| Upload abuse | `tests/Feature/AttachmentsTest.php`: executable refused, PDF refused where a picture is required, 6 MB refused, wrong kind refused, other shop's owner → 404, wrong role → 403; images re-encoded by GD; files outside the web root; served only through a signed, expiring link (wrong signature → 403). |
| Session / CSRF | `AuthTest` / `ApiTokenAuthTest`: cookie sign-in only from a stateful origin (`not_shop_network` otherwise), secure cookie in production, bearer tokens for the Android app with the same lock-out rules; the API client sends the `Origin` header and Sanctum's CSRF cookie. |
| Backup round trip | `BackupTest` / `BackupRobustnessTest` / `RestoreScreenTest`: archive → verify → restore → recount on SQLite in every run and on MariaDB in the MariaDB run (HOW_TO_RUN §5). |
| Debug off, no stack traces | Production `.env` sets `APP_DEBUG=false` (DEPLOYMENT.md shape A step 4; checked on the live server 2026-12-06). API errors are JSON with a `code`; a signed-out visitor to a non-API address is sent to the sign-in screen. **To re-check after every deploy:** open a wrong address and a wrong API address once. |
| Least-privilege database user | The live server's user was created by the trimora-infra `deploy` script for the one database. **To confirm by reading the grants on the server** (`SHOW GRANTS`); not verifiable from this repository. |
| Left open | Timing difference between an unknown username and a wrong password (KNOWN_ISSUES V3; login is throttled). Backup archives unencrypted (D8). A file link stays valid 24 hours after the viewer's role is withdrawn (acceptable: it needs the exact link). |
