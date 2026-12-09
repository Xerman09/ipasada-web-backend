# Security review (Phase 18)

Date: 2026-12-01. It covers the portal (`routes/web.php`), the API (`routes/api.php`) and the
settings that ship with them. It was done by reading the code, and it is not a penetration test.
Before launch, have someone outside the team try to break a staging copy.

## Fixed in this phase

| Finding | Risk | What changed |
| --- | --- | --- |
| App sign-in tokens never expired (`sanctum.expiration` was null). A token copied from a lost phone worked forever. | Medium | Tokens now last 90 days (`SANCTUM_EXPIRATION`, in minutes). After that the app asks the person to sign in again. Expired tokens are deleted nightly (`sanctum:prune-expired`). Tested in `SecurityHardeningTest`. |
| Grey hint text in the portal and the passenger app was below the 4.5:1 contrast minimum. | Low (accessibility) | Darkened to `slate-500`. |

## Checked and fine

- **Access control.**
  - TODA presidents are hard-scoped. `EnsureTodaScope` rejects any record from another TODA, and
    driver records are checked through the driver's TODA membership in each controller.
  - Staff roles limit admin pages (`StaffAccess`, tested per role).
  - A passenger only sees their own bookings, lost items and notifications. A driver only sees
    their own trips, wallet and lost items.
- **Money.**
  - Payment webhooks are checked with HMAC-SHA256 and `hash_equals`.
  - A webhook sent twice credits once: the row is locked and its status checked.
  - Large adjustments and fare changes need a second admin.
- **Sign-in.**
  - App and portal logins allow 5 tries per phone and IP, then pause for 5 minutes.
  - Text codes have their own limits, per phone and per IP.
  - Password sign-in on a new phone needs a texted code.
  - Portal sign-in always needs a texted code.
- **Input and output.**
  - Every request is validated.
  - The few unescaped Blade outputs (`{!! !!}`) print HTML built on the server from escaped
    values: fraud evidence, rating stars and QR codes.
  - The raw SQL fragments are fixed strings, and values are always bound.
  - Ad links must be https with no link shorteners.
- **Files.**
  - Uploads are checked for type and size.
  - Driver papers and IDs are stored in the private vault, and admins download them through a
    check.
  - Ad images are public on purpose.
- **Web settings.**
  - Every response sends no-framing, no-sniffing and referrer headers.
  - Production adds HSTS and HTTPS-only links.
  - `/health/ping` reveals nothing beyond up or down.
- **Privacy.** See Phase 9:
  - retention cleanup,
  - erasure,
  - advertiser reports that hold totals only,
  - locations sent for ads rounded to about 100 m.

## Still to do (recommendations)

1. ~~Content Security Policy for the portal.~~ Done (2026-12-02): fonts and icons are bundled,
   and `SecurityHeaders` sends a `'self'` policy (`CSP_MODE`). Tightened (2026-12-09, Phase 31.6):
   the portal runs Alpine's CSP build, so the policy has no `'unsafe-eval'`, and inline
   `onclick`/`onchange` attributes became `data-confirm`, `data-print` and `data-autosubmit`
   (`script-src-attr 'none'`). `npm run check:alpine` checks every view expression in CI.
2. ~~Per-account login limit.~~ Done: at most 30 wrong passwords per phone number a day, from
   any IP (`PasswordAttemptLimit`). App sign-in with a texted code still works.
3. ~~Passengers cannot cancel a booking that is still looking for a driver.~~ Done: a free
   `POST /passenger/bookings/{id}/cancel`, and a Cancel button in the app (tested in
   `PassengerCancelTest`).
4. **Outside test.** Ask someone outside the team to try to break a staging copy before launch,
   especially TODA scoping, staff roles and the payment webhooks. The brief, rules and the
   accounts to make are in `docs/OUTSIDE_SECURITY_TEST.md` (Phase 31.8). Not run yet: it needs
   the staging server and a tester.
5. ~~**Off-server backups and secrets**~~ (from Phase 11), done in Phase 31:
   - ~~keep backups on another machine or S3~~: `BACKUP_COPY_DISK`, and the weekly restore check
     reads the copy (31.5);
   - ~~keep `.env` readable only by the web user~~: preflight fails otherwise (31.2);
   - rotate the Semaphore, FCM and webhook secrets if they ever leak. Staging has its own, so a
     staging leak does not touch production (31.2).

## Outside test findings

Filled in after the outside test (`docs/OUTSIDE_SECURITY_TEST.md`). One row per finding.

| # | Found | Area | What | Severity | Fixed in | Test |
|---|---|---|---|---|---|---|
| | | | Not run yet | | | |

## Load and end-to-end tests

- **End to end through the API:** `tests/Feature/MainJourneyTest.php` runs the main flow with
  every request the apps make: sign up, book, driver accepts, PIN pickup, SOS, drop-off,
  complete, rate.
- **Load:** `loadtest/peak-hour.js` is a k6 script for a staging copy. It ramps to 150
  passengers booking at once, and its pass marks are 95% of requests under 800 ms with under 1%
  errors. Make test passengers on staging with `php artisan itrike:loadtest:tokens 200`, which
  refuses to run in production, and remove them with `itrike:loadtest:cleanup`. Steps and
  results: `loadtest/README.md`. It has not been run with k6 yet (31.4 fixed the script).
- **On real phones:** taps and screens in the two apps (for example with Maestro on an Android
  emulator) are not automated yet. They need an emulator or a test phone set up first.
