# To-do queue (owner's list, 2026-12-25)

One item at a time, top to bottom. Tick when done, note the date. Details for each live in
`IMPLEMENTATION_PLAN.md`, `KNOWN_ISSUES.md` and `DECISION_LOG.md`; this file is only the order of work.

## Now

- [x] **1. Android app stuck on "Loading…"** on the owner's phone (release 1.3, Android 16). Done 2026-12-25:
  three faults (hang, missing styles, "CSRF token mismatch" at sign-in; KNOWN_ISSUES M4–M6), 1.3.1 installed on the
  phone over USB, server fix deployed. Remaining: the owner signs in once to confirm (item 2).

## Next, in order

- [ ] 2. Owner's phone test after the fix: sign in to the live shop, a sale with camera scanning, a product photo from
  the camera, a report PDF through the share sheet, sign out.
- [ ] 3. Windows connected package (`build\windows\out\AUSHVAN-1.3.0-windows-connected.zip`): unzip, run `AUSHVAN.exe`,
  reach the live shop.
- [ ] 4. Windows local package (`AUSHVAN-1.3.0-windows.zip`) on a clean PC: setup, a sale, a backup to a USB stick
  (KNOWN_ISSUES D1).
- [ ] 5. Owner decisions: D-079 (refund of a part-paid udhar bill), Q7 (negative supplier balance on "reduce balance"),
  Y2 (cancelling an expense after the day is closed).
- [ ] 6. Marathi wording review with a native speaker (P3).
- [ ] 7. Remaining wide tables on a phone (Q9).
- [ ] 8. Inno Setup installer for Windows (`winget install JRSoftware.InnoSetup`, then re-run `make-desktop.ps1`; D2).
- [ ] 9. Printer test on the shop's own printer: a bill, a label sheet, a report PDF (B4, R1).
- [ ] 10. Playwright run and performance pass (Phase 8).

## Done

(nothing yet)
