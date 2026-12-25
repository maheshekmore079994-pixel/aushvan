# CLAUDE.md — AUSHVAN (Medical & General Store Management Software)

Permanent instructions for every Claude Code session in this repository.

Product name **AUSHVAN**, by TriMora Technologies (parent: TriMora Group); tagline "Every Store. Better Managed."
(decision D-049). The name and tagline are never translated. Internal names still say RMGSMS (folder, `rmgsms.*`
storage keys); do not rename those.

## What this project is

A billing, stock and udhar (credit) system for one small rural shop in Maharashtra, India, that is both a
medical store and a kirana/general store. Operators have limited computer experience. The product must be
simple, fast, colourful, dependable and cheap to run. It is **not** an ERP and **not** a demo CRUD app.

## Start of every session

1. Read this file.
2. Read `docs/IMPLEMENTATION_PLAN.md` (current phase, next task) and `docs/KNOWN_ISSUES.md`.
3. Read the documents relevant to the task (see the map below) **before** changing code.
4. If the code already exists for the area, read it before proposing changes. Do not rewrite working modules.

## Three roles every session (owner instruction, D-043)

Besides developing, run an independent **reviewer** (read-only code review of what changed and of anything
touching money, stock, permissions or exports) and a **tester** (writes tests that try to break the backend, in
its own test file) as background agents. Fix every confirmed finding and give it a test before reporting.

## End of every session

1. Update `docs/IMPLEMENTATION_PLAN.md`: tick what is done, note what is pending or blocked, and write the
   single next actionable task under "Next task".
2. Record any new architectural or business decision in `docs/DECISION_LOG.md` (with the reason).
3. Add newly found limitations to `docs/KNOWN_ISSUES.md`.
4. If a requirement, workflow, table or architectural choice changed, update the matching document in the
   same session. Documentation and code must not drift apart.

## Documentation map (source of truth)

| Document | Read it when |
|---|---|
| `docs/PROJECT_VISION.md` | Deciding whether something belongs in the product |
| `docs/PRODUCT_REQUIREMENTS.md` | Building or changing any feature |
| `docs/BUSINESS_WORKFLOWS.md` | Touching sales, purchases, returns, credit, day closing |
| `docs/MEDICAL_DOMAIN_GUIDE.md` | Anything involving medicines, batches, schedules, prescriptions |
| `docs/GENERAL_STORE_GUIDE.md` | Units, loose sale, kirana products |
| `docs/DATABASE_DESIGN.md` | Any migration or model change |
| `docs/TECHNICAL_ARCHITECTURE.md` | Structure, libraries, API conventions, money/quantity handling |
| `docs/UI_UX_GUIDELINES.md` | Any screen or component |
| `docs/OFFLINE_WINDOWS_STRATEGY.md` | Deployment, offline, desktop packaging, sync |
| `docs/HOSTING_CPANEL.md` | Putting the application on a cPanel / shared-hosting account |
| `docs/DEPLOYMENT.md` | Installing or updating any shape (own server, cPanel, Windows PC, Android); go-live checklist |
| `docs/OPERATOR_GUIDE.md` | What the counter staff are told; keep it true when a workflow changes |
| `docs/SECURITY_AND_BACKUP.md` | Auth, permissions, uploads, backups |
| `docs/IMPLEMENTATION_PLAN.md` | Every session |
| `docs/DECISION_LOG.md` | Before changing an earlier decision |
| `docs/KNOWN_ISSUES.md` | Every session |

## Non-negotiable rules

### Process
- Never silently change an approved business rule or architectural decision. Propose it, get the owner's
  agreement, then log it in `DECISION_LOG.md`.
- Work phase by phase as laid out in `IMPLEMENTATION_PLAN.md`. Do not start a later phase's major module early.
- If a requirement is unclear, investigate, write the assumption down (in the relevant doc), then implement.
  Ask the owner only when the answer materially changes business behaviour or architecture.
- A feature is **done** only when: UI exists, backend exists, migrations are correct, validation exists,
  backend permission checks exist, business logic works, errors are handled, tests pass, docs are updated.
  Never report an untested feature as complete.
- No dummy buttons, no non-functional screens, no features added to look bigger.

### Stack boundaries
- Backend: PHP + Laravel (modular monolith), REST API. Frontend: React + TypeScript + Vite + Tailwind,
  compiled and served by Laravel. Node.js is a **build tool only** — no Node server, no Next.js, no
  microservices, no paid APIs by default.
- Database: MySQL in production **and in development** (D-067, `.env.example`); every migration and query must
  also run on SQLite (tests in memory, the Windows desktop build).
  Follow the portability rules in `TECHNICAL_ARCHITECTURE.md`.
- Do not install Laravel Boost or other scaffolding that rewrites this file. (The Laravel skeleton ships its
  own `CLAUDE.md`/`AGENTS.md`; they were removed on purpose.)

### Money, quantity, stock
- Money amounts are **integer paise**. Stock quantities are **integers in the product's base unit**.
  Per-unit rates are decimals handled only through the Money/Rate helpers — never PHP floats, never summed in SQL.
- Every stock change is a row in `inventory_movements` with a source. Stock is never edited directly.
- Every financial or stock operation runs inside one database transaction.
- Finalised documents (sales, purchases, payments, ledger entries) are never edited or deleted. Corrections
  are made with cancellation, return, reversal or adjustment entries that reference the original.
- Sales store the actual prices, tax rates, batch and cost at the time of sale. Profit uses actual cost and
  actual selling price, never MRP.
- No negative stock unless the store setting explicitly allows it.
- Tax rates, drug schedules, alert periods and invoice formats are **data/configuration**, never hardcoded.

### Medicines
- Medicines are batch-tracked with expiry. Expired stock can never be sold; the backend enforces this.
- The software never substitutes a medicine, never recommends treatment, never makes a medical decision.
  "Same composition" lists are informational and only for pharmacist-verified compositions.
- Restricted-schedule sales must capture the records the schedule's configuration requires.
- Anything that needs confirmation from the Drug Inspector / FDA / a CA is marked as such in the docs — do
  not present it as settled law.

### Security
- Authorisation is enforced on the backend (policies/permissions) for every action. Hiding a button is not security.
- All input is validated server-side. Uploads are type- and size-checked and stored outside the web root.
- A backup is "successful" only after the produced file has been verified.

### UI
- The POS screen is the most important screen. An ordinary sale must complete on one screen.
- Compact and modern (owner decision D-038): 14 px text and 38 px controls on a PC, larger on phones; few fields,
  plain words (Sell, Purchase, Stock, Udhar, Day Closing). The sale screen keeps a large search box and Pay button.
- All user-facing text goes through the translation layer (English, Marathi, Hindi). No hardcoded strings.
- Barcode scanning is always optional; manual search must be equally practical.

### Honesty about capabilities
- Do not claim offline support, GST filing/e-invoice compliance, or regulatory compliance that has not
  actually been implemented and tested.

## Commands

Run from the project root.

| Task | Command |
|---|---|
| First install | `composer install` · `npm install` · copy `.env.example` to `.env` · create the MySQL database named there · `php artisan key:generate` · `php artisan migrate` |
| Run locally | `npm run build` then `php artisan serve` → http://localhost:8000 (first visit shows shop setup) |
| Frontend with live reload | `npm run dev` in a second terminal alongside `php artisan serve` |
| Backend tests | `php artisan test` (SQLite in memory) |
| Frontend tests | `npm test` |
| Type check | `npm run typecheck` |
| PHP code style | `vendor/bin/pint` |
| Load the demo shop | `php artisan migrate:fresh` then `php artisan db:seed --class=DemoDataSeeder` (logins `owner` / `pharmacist` / `manager` / `cashier`, password `demo-pass-123`) |
| Reset local database | `php artisan migrate:fresh` (destroys local data — never on a real shop database) |
| Android APK | `npm run mobile:apk:release` (signed with the release key named in `mobile/android/keystore.properties`, never committed; `npm run mobile:apk` for a debug build; JDK 21, `ANDROID_HOME=F:\Android\Sdk`; the PC is short of memory: run `npx vitest run --maxWorkers=1` when `npm test` aborts) |
| Windows package | `powershell -ExecutionPolicy Bypass -File build\windows\make-desktop.ps1 -Version 1.3.2` (local: bundled PHP + SQLite) and the same with `-ServerUrl https://aushvan.trimoragroup.com` (connected). Each writes a zip and, with Inno Setup 6 installed (`winget install JRSoftware.InnoSetup`), `AUSHVAN-Setup-<version>[-connected].exe` into `build/windows/out` (never committed). Test an install with `AUSHVAN-Setup-1.3.2.exe /VERYSILENT`; the launcher it starts from the developer tool is suspended until `NtResumeProcess`. |

All four checks (backend tests, frontend tests, type check, pint) must pass before a task is called done.

## Code map

- `app/Domain/Shared/` — Money, TaxCalculator, FinancialYear, NumberSequencer, Audit. Use these; do not re-implement.
- `app/Domain/Shared/Rate.php` (paise per base unit) and `ShopClock.php` (today in shop time).
- `app/Domain/Inventory/StockLedger.php` — the only code that may change stock. Never write `qty_sellable` / `qty_unsellable` any other way.
- `app/Domain/Sales/SalePricer.php` — prices a cart (batches, tax, round-off). Used by both the preview and `CompleteSale`; never duplicate its maths in the frontend.
- `app/Domain/Sales/ReturnPricer.php` — prices a return from the bill's own line amounts (never today's prices); `ReturnSale` and `CancelSale` in `app/Actions/` own the transactions. Sales, bill lines, returns and return lines refuse updates at the model level.
- `app/Domain/Parties/CustomerLedger.php` — the only code that may change a customer's `balance_paise`; `SupplierLedger.php` likewise for a supplier (credit = the shop owes more).
- `app/Domain/Cash/DayBook.php` — the cash drawer's arithmetic; every payment carries `cash_session_id` (stamped by `Payment::creating`, adopted on open/reopen). `OpenDay`, `CloseDay`, `ReopenDay`, `MoveCash`, `RecordExpense`, `CancelExpense` in `app/Actions/`.
- `app/Domain/Purchases/PurchasePricer.php — prices supplier-invoice lines (free quantity shares the cost, GST into cost for non-regular shops); `ConfirmPurchase`, `PaySupplier`, `CancelPurchase`, `ReturnToSupplier` in `app/Actions/` own the transactions. Drafts are edited through `PurchaseController`; confirmed purchases and debit notes refuse updates at the model level.
- `app/Domain/Backup/` — BackupArchive (zip: database copy/dump + uploads + manifest), BackupVerifier (a backup is "verified" only after re-reading it), BackupRestorer, BackupFolder (USB folder, due/auto status); `app/Actions/MakeBackup.php` owns one attempt; commands `backup:run`, `backup:restore`. `LocalDir::resolve()` makes a relative `BACKUP_LOCAL_DIR` resolve from the application folder.
- `app/Domain/Uploads/FileStore.php` — the only code that writes uploads (product photo, invoice scan, prescription photo): content-sniffed type, GD re-encode to JPEG + thumbnail, private `local` disk; `AttachmentController` serves them through signed links (`files.show`). Frontend: `components/Attachments.tsx`.
- `app/Console/Commands/AppReady.php` — `php artisan app:ready`: key, pending migrations, caches; silent when nothing is pending. Hosting without a terminal runs it every minute from cron before `schedule:run` (`docs/HOSTING_CPANEL.md`).
- `app/Domain/Reports/` — ReportRunner (every report as one table; add a report here and in `features/reports/api.ts`), ReportExporter (CSV / Excel / PDF), ReportLabels (export words from the locale JSON files), DashboardData.
- `app/Domain/Catalog/` — ProductQuery (stock subqueries that run on MySQL and SQLite), ProductPresenter, Barcode.
- `app/Exceptions/BusinessRuleException.php` — throw for a rule refusal; answered as HTTP 409 with a `code` the screens translate under `errors.<code>`.
- `app/Actions/` — one class per business operation, each owning its transaction (SetUpShop, SaveProduct, AddOpeningStock, AdjustStock, CompleteSale, ReceiveCustomerPayment).
- `app/Http/Controllers/Api/V1/`, `app/Http/Requests/`, `app/Http/Middleware/` (`idempotent`, `active`, `SecurityHeaders` on every answer, `TrustConfiguredProxies` reading `TRUSTED_PROXIES`).
- `app/Enums/Permission.php` — every permission name; `RoleName.php` — default role permissions.
- `resources/js/` — `app.tsx` (routes), `features/<module>/`, `components/ui.tsx`, `lib/` (api, money, i18n, screen), `locales/{en,mr,hi}.json`.
- `resources/js/components/Mascot.tsx` — Ashu, the mascot (D-066: original SVG, no third-party art) (moods: hello, happy, empty, sad). `Spinner` in `ui.tsx` draws skeletons (`shape`), `EmptyState` shows the mascot. Motion classes live in `app.css`.
- `resources/js/components/CameraScanner.tsx` (`ScanButton`, `CameraScanner`) and `lib/barcodeReader.ts` — camera barcode reading. Put `ScanButton` beside a box a scanner would type into; return a `ScanResult` from `onCode` to keep scanning, nothing to close after one code.
- `resources/js/components/DownloadLink.tsx` — every link to a file the server produces (exports, templates, backups). A plain `<a href>` works in the browser but carries no bearer token inside the Android app; `DownloadLink` fetches with the token there and opens the share sheet.
- `mobile/` — Android app (D-070): `mobile/web` Vite entry, `vite.mobile.config.ts` (compiles the live server's https
  address in, `AUSHVAN_SERVER`), `capacitor.config.ts`, generated project `mobile/android`. `resources/js/lib/nativeAuth.ts`
  switches the API client to bearer tokens (`POST auth/token`, D-069) inside the app; the browser build is unchanged.
  `npm run mobile:apk:release` → `mobile/android/app/build/outputs/apk/release/app-release.apk` (signed; needs JDK 21, `ANDROID_HOME` and the uncommitted `mobile/android/keystore.properties`); `mobile/gradle.mjs` runs the Gradle wrapper from any shell.
- `build/windows/` — Windows desktop package: `make-desktop.ps1` (assembles PHP with OPcache + app + launcher; zip and Inno installer, D-087), `launcher/Launcher.cs` (compile with the C# compiler in `C:\Windows\Microsoft.NET\Framework64\v4.0.30319`), `aushvan.iss`.
- `resources/js/features/dashboard/charts.tsx` — the only charts; follow the chart rules in `UI_UX_GUIDELINES.md`.
- `resources/css/app.css` — colour tokens. Use token classes (`bg-primary`, `text-ink-soft`, `border-line`), never raw Tailwind colours such as `bg-blue-600` or `slate-*`.
- Sidebar entries live in `resources/js/layout/AppLayout.tsx`; add an entry only when its screen works.
- Tests: `tests/Unit`, `tests/Feature`, and `*.test.ts(x)` beside frontend code. `Tests\TestCase::userWithRole()` creates a user with a role.

## Conventions learned so far

- `Model::shouldBeStrict()` is on outside production: after `Model::create()` call `->refresh()` before reading columns you did not set.
- Every new translation key goes into `en.json`, `mr.json` and `hi.json`; tests fail if they differ or a placeholder is lost.
- Roles are data: validate role names against the `roles` table, not the `RoleName` enum (custom roles exist). Only an owner may change roles.
- A new permission needs a label under `roles.permission.<name with _ for .>` in all three languages; a new report needs `reports.name`, `reports.about` and `reports.col` entries. Tests check both.
- Shell heredocs and inline `node -e` break on quotes and backslashes (PHP namespaces were mangled twice). Write a script file with the editor tool, then run it. Prefix Git Bash commands that pass URL paths with `MSYS_NO_PATHCONV=1`.
- Screenshots of the running app: `node <scratchpad>/shots.mjs` drives headless Chrome (see KNOWN_ISSUES P2). Look at the screen after changing layout.
  Headless Chrome must get an **absolute** `--user-data-dir` (a relative one makes it start without listening on the debugging port, "browser did not start").
- A report column the user may not see must be absent from the rows too (`ReportRunner::run` strips them); never hide data only in the headings or only on the screen.
- Counting failed attempts (PIN, login) must happen outside the database transaction that fails, or the count is rolled back with it (the cache is in the database).
- After signing out set the "nobody signed in" state before clearing cached data; clearing first detaches the screen.
- A dialog that must survive another dialog opening in front of it uses `Modal keepMounted`; unmounting it loses what was typed (the Pay dialog lost its amounts this way).
- Number boxes keep the typed text in their own state (`QtyBox`); `Number(x) || 1` in an `onChange` makes the box impossible to empty.
- After a request with no answer, never let the operator change the form and resend under the same request key: freeze it, or treat a mismatching answer as a warning.
- Search results that Enter acts on must be ranked for the operator (name match first, in stock first), not alphabetically.
- Unit words: `unit(code, count)` gives "strip" for 1 and "strips" otherwise; use `unit(code, 1)` after "per" or "/".
- A fixed bar that exists only on small screens is rendered through `useIsNarrow(1023)`, not hidden with CSS, so tests and screen readers do not meet the same button twice.
- Run the backend suite on MariaDB too (`DB_CONNECTION=mysql DB_PORT=3307 DB_DATABASE=rmgsms_test DB_USERNAME=root php artisan test`; WAMP's server on this PC). Its default engine is MyISAM — the connection forces InnoDB. MySQL does not reset ids between tests, and returns unordered rows in another order than SQLite: never assert on ids or on unsorted lists.
- Phones open the shop PC over plain http, which has no "secure context" APIs: never use `crypto.randomUUID`, `navigator.clipboard` or the live camera without a fallback; test on http://192.168.0.108:8000, not only localhost.
- Public API calls (`/app/status`, `/setup`, `/auth/login`, `/auth/token`) pass `auth: false` so the Android app never waits for the phone's secure storage before its first screen; a native plugin call (keystore, device info) always gets a timeout (`withTimeout` in `nativeAuth.ts`). The first phone test hung on "Loading…" because of this.
- Never return or resolve a promise with a Capacitor plugin object (`return SecureStoragePlugin` from an async function): the plugin is a proxy that answers every property, including `then`, so the promise calls a native `then()` and never settles — no timeout can save it. Box it (`{ plugin }`) or destructure the method. Test mocks of plugins must be such proxies too (`capacitorPlugin()` in `nativeStartup.test.tsx`); plain-object mocks hid the 1.3 "Loading…" hang.
- Testing the app on the owner's phone: USB debugging on, `F:\Android\Sdk\platform-tools\adb.exe`; `npm run mobile:apk` (debug) is signed with the release key when `keystore.properties` exists, so it installs over the release build with `adb install -r`, prints the app's console to `adb logcat` (`Capacitor/Console`), and `adb exec-out screencap -p` shows the screen. The release build prints no console.
- Windowed programs started from the developer tool (the Windows launcher) are suspended by the tool's sandbox: resume them with `NtResumeProcess` to test, or have the owner double-click them. Never commit `build/windows/dist`, `stage` or `out`.
- Anything that adds to the bill from a stream of events (camera frames) needs a per-code memory, two readings running, and a "still open" check after every await; one remembered "last code" let two barcodes in view add the same item repeatedly.
- Query-string numbers arrive as strings: cast them before date or arithmetic use (a crash found by testing with demo data).
- Create and change files with the editor tools, not shell heredocs or inline scripts (quotes broke several), and never pipe long JSON through `cut`; use `head -c`.
- `products.test.tsx` fails if a text key used on a screen has no English text; the key-parity test fails if Marathi is missing one.
- The shared `Modal` reports only a user-requested close (Esc or the X). Do not wire the native dialog `close` event to state.
- In backend tests one user object is reused across requests: after changing the shop, call `$user->unsetRelation('store')`.
- ULIDs use Crockford base32 (no I, L, O, U); the server rejects anything else.
- Tests that run `VACUUM INTO` or `ATTACH` (backups) must use `DatabaseMigrations`, not `RefreshDatabase`: SQLite refuses both inside the transaction RefreshDatabase wraps each test in.
- Two files made in the same second must not share a name (backups overwrote each other in tests): add a numbered tail.
- API requests from tests need the `Origin` header (set in `Tests\TestCase`) so the session-cookie login applies.
  Any private-range origin (192.168.*, 10.*, 172.16–31.*) is stateful by configuration (D-058); a non-stateful
  origin is refused at login with `not_shop_network`, never with a session error.
- Run `npm test` from PowerShell (or with the drive letter in upper case). From Git Bash's `/f/...` cwd Vitest
  loads two copies of itself ("failed to find the current suite") and every file fails before running.
- Do not run the frontend and backend suites at the same time: the frontend tests time out under the PHP load.
- After a reboot the WAMP MariaDB service may be stopped and cannot be started without admin rights; run
  `F:\wamp64\bin\mariadb\mariadb10.10.2\bin\mysqld.exe --defaults-file=...\my.ini --console` as a background
  process instead.
- Inside the Android app the page runs edge to edge: anything fixed or sticky at a screen edge wears `pt-safe`, `pb-safe`,
  `above-bottom-bar` or `pb-bar` (`app.css`), dialogs `max-h-safe`. A finished animation must not keep a `transform`
  (`animation-fill-mode: backwards`, never `both`/`forwards`): a transformed ancestor pins every fixed child to the page.
  Nothing may be wider than the phone: Android's WebView lays the page out at the content width and the bottom bar
  leaves the screen (the layout's main column has `overflow-x-clip`; toolbars wrap). `nativeStartup.test.tsx` checks these.
- On a phone the keyboard never opens by itself: `SearchBox` autofocuses only on wide screens; a raw search input uses
  `autoFocus={!narrow}`; the sale screen refocuses its box after an item only on a PC.
- Print buttons call `printPage()` (`lib/print.ts`), never `window.print()`: the app's WebView ignores the latter, and
  the app's own `PrinterPlugin` opens Android's print dialog (`print.test.ts` refuses a stray `window.print(`).
- Measuring the app's page on the phone: `adb forward tcp:9333 localabstract:webview_devtools_remote_<pid>` (pid from
  `adb shell pidof com.trimora.aushvan`, debug build) and a 20-line Node script that sends `Runtime.evaluate` over the
  WebSocket from `http://127.0.0.1:9333/json` — `getBoundingClientRect`, `env()` probes and `elementFromPoint` found in
  minutes what screenshots only hinted at (a fixed strip pinned to an animated ancestor; a 532 px toolbar on a 360 px
  phone). The port forward dies with the app process; re-forward after a reinstall.
- A debug build prints every plugin result to logcat, including the saved sign-in token: debug builds never leave the
  build PC; the owner's phone gets the release APK.

## Environment notes

- Development machine: Windows 10, PowerShell. PHP 8.4, Composer 2, Node 26, git are installed.
  MariaDB 10.10 runs as the WAMP service `wampmariadb64` on port 3307 (root, no password); test database `rmgsms_test`.
