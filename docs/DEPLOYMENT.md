# Installation and deployment

The same code runs in four shapes. Pick one per shop; the data never moves between shapes by itself (KNOWN_ISSUES H4).

| Shape | When | Guide |
|---|---|---|
| **A. Own Linux server (live)** | Several shops or phones must reach the shop from anywhere; https | This page, "Shape A" |
| **B. cPanel shared hosting** | A hosting account without a terminal | `HOSTING_CPANEL.md` |
| **C. Windows PC in the shop (local build)** | No internet dependence; one PC, phones on the same Wi-Fi only in connected mode | `HOW_TO_RUN.md` §8, `OFFLINE_WINDOWS_STRATEGY.md` |
| **D. Android app** | Billing from a phone against shape A or B | `mobile/`, `OFFLINE_WINDOWS_STRATEGY.md` (mobile row) |

Development machine setup: `HOW_TO_RUN.md` §4. Checks before any release: `HOW_TO_RUN.md` §5 (all four must pass,
plus the MariaDB run).

## Shape A — own Linux server (what runs at https://aushvan.trimoragroup.com)

Built from the **trimora-infra** repository (`github.com/maheshekmore079994-pixel/trimora-infra`): bash scripts and
config templates that turn one Ubuntu 24.04 VM into a host for several Laravel apps. `apps/aushvan.conf` there points
at this repository. Cost rule: ₹0 — no paid managed services.

Steps (details and the exact commands live in the infra repo's README):

1. **Server:** Ubuntu 24.04, nginx, PHP 8.4-FPM with `pdo_mysql pdo_sqlite mbstring intl bcmath gd zip fileinfo sodium`,
   MySQL 8 / MariaDB 10.6+, Node 20+ only for the build, certbot or Cloudflare for https.
2. **Database:** one database and one user **with rights on that database only** (no `SUPER`, no `FILE`); put the
   credentials in `.env` on the server, never in the repository.
3. **Deploy** (the infra `deploy` script does this): `git pull`, `composer install --no-dev --optimize-autoloader`,
   `npm ci && npm run build`, `php artisan migrate --force`, `php artisan optimize` (config, routes, views cached).
4. **`.env` on the server:** `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://…`, `SESSION_SECURE_COOKIE=true`,
   `SANCTUM_STATEFUL_DOMAINS` = the site's host (never bare `localhost`, the Android app's origin, D-085); mail off unless configured; `BACKUP_LOCAL_DIR` to a folder outside
   the web root. Behind Cloudflare or another reverse proxy set `TRUSTED_PROXIES` (the proxy's addresses, or `*`
   when nginx is the only thing in front) so that sign-in rate limits and the audit log see the visitor's address, not
   the proxy's; without it every visitor shares one limit. `APP_TIMEZONE`: the live server was set up with
   `Asia/Kolkata` (stored timestamps are in shop time there) and must keep it; a new installation leaves it unset (UTC).
   Business dates come from `SHOP_TIMEZONE` either way.
5. **Cron:** `* * * * * php /path/to/artisan schedule:run` — nightly verified backup at 21:30, expiry classification,
   cleanup. Hosting without a terminal also runs `php artisan app:ready` from cron (see `HOSTING_CPANEL.md`).
6. **Uploads and backups** live under `storage/app/private` and the backup folder; both are outside the web root and
   both go into every backup archive. Copy the backup folder off the server regularly (Settings → Backup can download).
7. **Updating:** run the deploy script again. Migrations are additive; `app:ready` tells the screens to reload.
   Restore: Settings → Backup → Restore (owner) or `php artisan backup:restore <file>`.
8. **After deploy, check:** `/api/v1/app/status` answers; sign in; one test bill on the demo shop or a cancelled test
   bill on the real one; Settings → Backup shows "Verified" after **Back up now**.

**The live server as it is (2026-12-25).** AUSHVAN was installed by hand at `/var/www/aushvan` (owner `ubuntu`, group
`www-data`), not under the infra script's `/var/www/apps`, so an update is the same steps run there by `ubuntu`:
`git pull --ff-only`, `composer install --no-dev --optimize-autoloader`, `npm ci && npm run build`, `php artisan down`,
`migrate --force`, `optimize:clear` + `config:cache` + `route:cache` + `view:cache`, `php artisan up`,
`sudo systemctl reload php8.4-fpm`. The scheduler runs as `www-data` from `/etc/cron.d/trimora-aushvan` (log
`/var/log/aushvan-schedule.log`); `storage/app/backups` and `storage/logs` are group `www-data`, setgid, so the
nightly backup and **Back up now** write to the same folder. `APP_TIMEZONE=Asia/Kolkata` there (see step 4). DNS points
straight at the server (no Cloudflare), so `TRUSTED_PROXIES` stays empty.

## Shape B — cPanel

Everything is in `HOSTING_CPANEL.md`: the zip from `build/hosting/make-hosting.ps1`, a subdomain with AutoSSL, one
database, one cron line that runs `app:ready` and `schedule:run`. Backups download from Settings → Backup.

## Shape C — Windows PC

`build/windows/make-desktop.ps1` makes the package (`HOW_TO_RUN.md` §8): a zip and, with Inno Setup on the build
PC, a per-user installer `AUSHVAN-Setup-<version>.exe` (D-087). On the shop PC: run the Setup.exe (Start-menu and
desktop shortcut, uninstaller; no administrator) or unzip and run `AUSHVAN.exe`. Data in `%LOCALAPPDATA%\AUSHVAN\data`
(never touched by install, update or uninstall), backups to a USB stick from Settings → Backup (automatic once a day
when the stick is in). Connected mode (D-068) points the same launcher at a shape A/B server instead:
`make-desktop.ps1 -ServerUrl https://aushvan.trimoragroup.com` writes `server.txt` and names the outputs
`AUSHVAN-<version>-windows-connected.zip` / `AUSHVAN-Setup-<version>-connected.exe`; the connected installer run over a
local install switches that PC to the live shop, and the local installer run over a connected one switches it back
(the local data folder is untouched either way). The script builds the screens in the repository (`npm run build`)
and copies only `public/build` into the package; the bundled PHP runs with OPcache (about 0.1 s per request).
Built 2026-12-25: 1.3.2 zips and installers in `build/windows/out` (not committed; copies in `F:\Mahesh\releases`).
The installer was proven on the build PC (first run, update over itself, upgrade of a 26 Nov database); the owner's
double-click on the shop PC is the remaining step (KNOWN_ISSUES D1); the program is unsigned (D6).

## Shape D — Android

`npm run mobile:apk:release` builds the signed release APK against the server compiled in by `AUSHVAN_SERVER`
(`vite.mobile.config.ts`); `npm run mobile:apk` makes a debug build for a quick test (signed with the same release key when the keystore is present, so it installs over the release build and prints the app console to `adb logcat`). Output:
`mobile/android/app/build/outputs/apk/release/app-release.apk`. Needs JDK 21, `ANDROID_HOME=F:\Android\Sdk` and
`mobile/android/keystore.properties` (not committed) pointing at the release keystore; the keystore and its password
live outside the repository on the build PC (`F:\Mahesh\aushvan-release.jks`, `F:\Mahesh\aushvan-keystore.txt`,
D-084). **Keep both safe**: an app signed with another key cannot update the installed one. A phone that still has the
debug-signed test APK (versionCode 3 or earlier) must uninstall it once before installing the release APK. Raise
`versionCode` in `mobile/android/app/build.gradle` on every build the owner installs. The launcher icon and splash
are the app's own icon (`public/icon.svg`), rendered into `mobile/android/app/src/main/res`. Current build: 1.3.2 /
versionCode 6 (`F:\Mahesh\releases\AUSHVAN-1.3.2-android.apk`). Printing from the app uses Android's print dialog
(the app's own `PrinterPlugin`, D-086): any printer service installed on the phone, or "Save as PDF". File exports
reach the share sheet with the server's file name only when the server exposes `Content-Disposition`
(`config/cors.php`, cached by `config:cache` on the server).

## Go-live checklist (any shape)

- [ ] All four checks green (`HOW_TO_RUN.md` §5) and the MariaDB run for shapes A/B
- [ ] `APP_DEBUG=false`; the error page shows no stack trace (open a wrong address once)
- [ ] `composer audit` and `npm audit` clean (2026-12-09: clean except the dev-only `tar` inside `@capacitor/cli`, overridden to 8.x)
- [ ] Database user limited to the one database
- [ ] One verified backup taken and **restored once** on a test copy
- [ ] Shop details, GST mode, licence numbers and bill footer filled on Settings → Shop
- [ ] Owner password changed from the setup one; one user per person, roles checked
- [ ] Printer test: a bill, a label sheet and a report PDF on the shop's own printer (still pending, KNOWN_ISSUES B4, R1)
- [ ] The operator guide (`OPERATOR_GUIDE.md`) read with the staff
