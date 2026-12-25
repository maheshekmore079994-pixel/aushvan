# To-do queue (owner's list, 2026-12-25)

One item at a time, top to bottom. Tick when done, note the date. Details for each live in
`IMPLEMENTATION_PLAN.md`, `KNOWN_ISSUES.md` and `DECISION_LOG.md`; this file is only the order of work.

## Now

- [ ] **2. Phone test of the app** (owner signed in 2026-12-25; the header sat under the status bar). The tester then
  drove every screen over USB and fixed what it found (KNOWN_ISSUES M7–M12, M16; Android 1.3.2 / versionCode 6 built and
  installed; server on 89360c2 since the evening, export names checked from the phone). Left for the owner on 1.3.2:
  complete one sale with a real barcode scanned by the camera, print a bill
  from the phone (Android print dialog, "Save as PDF" or the shop printer), sign out and sign in again.

## Next, in order

- [ ] 3. Owner: run `F:\Mahesh\releases\AUSHVAN-Setup-1.3.2-connected.exe` on the shop PC ("More info → Run anyway"), it
  installs for the current user and opens the live shop; the tester proved it on the build PC on 2026-12-25 (D12 fixed).
- [ ] 4. Owner: `AUSHVAN-Setup-1.3.2.exe` (local mode, no internet) on a spare PC: setup, a sale, a backup to a USB stick
  (KNOWN_ISSUES D1; the same steps passed on the build PC on 2026-12-25).
- [ ] 5. Owner decisions: D-079 (refund of a part-paid udhar bill), Q7 (negative supplier balance on "reduce balance"),
  Y2 (cancelling an expense after the day is closed).
- [ ] 6. Marathi wording review with a native speaker (P3).
- [ ] 7. Remaining wide tables on a phone (Q9, M15: stock by batch, stock history, users).
- [ ] 8. Inno Setup installer for Windows (`winget install JRSoftware.InnoSetup`, then re-run `make-desktop.ps1`; D2).
- [ ] 9. Printer test on the shop's own printer: a bill, a label sheet, a report PDF (B4, R1) — from the PC and from the
  phone's print dialog.
- [ ] 10. Playwright run and performance pass (Phase 8).
- [ ] 11. Small things seen on the phone, not blocking: the "Similar products" hint is loose for short names (M14); a shop
  set up from inside the app has to sign in once afterwards (M17).

## Done

- [x] **1. Android app stuck on "Loading…"** on the owner's phone (release 1.3, Android 16). Done 2026-12-25:
  three faults (hang, missing styles, "CSRF token mismatch" at sign-in; KNOWN_ISSUES M4–M6), 1.3.1 installed on the
  phone over USB, server fix deployed; the owner signed in.
- [x] **2a. Phone walk-through by the tester** (2026-12-25, 1.3.2): status bar and gesture bar insets, Pay strip, keyboard
  behaviour, Print inside the app, export file names, product-list toolbar, unit words — all fixed with tests; every
  screen opened and photographed on the owner's phone.
