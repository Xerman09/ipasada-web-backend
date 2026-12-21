# Changelog — itrike-backend

Every change to the iPasada backend is logged here, newest first. Add the entry in the same
commit as the change; `git log -- CHANGELOG.md` finds the commit for any entry.

## 2026-12-21

- **A switch for the passenger game (Phase 47).** GAME_ENABLED in Configuration shows or hides Pasada Dash in
  the passenger app. It starts off. The game gives no points or prizes, so nothing else changes here.

- **Decided: Pitaka money left in a deleted account is lost.** The app already warns a second time with the
  amount. Only the guide changed.

- **Shorter status on the payout pages.** A payout the driver still has to confirm now says "Waiting for the
  driver", so it no longer breaks over two lines.

- **The Pitaka guide is up to date.** `docs/PITAKA.md` now says what the driver is told to collect, and what
  happens to money left when an account is deleted.

- **Drivers now see when a fare is already paid in the app.** The trip card and the drop-off answer
  used to give the full fare to collect even after a passenger paid by GCash or Maya, so a passenger
  could pay twice. Both now say what is already paid (GCash, Maya or Pitaka) and how much cash is left
  to collect, also before the drop-off, so it is right without signal.

- **Drivers are paid their online fares in cash every week (Phase 45.8).** Every Monday a list shows
  what each driver is owed for last week's Pitaka, GCash and Maya fares, less unpaid commission. An
  admin approves it and sends each TODA its cash; the president marks each driver paid; the driver
  confirms or says it never came. The wallet goes down once, unclaimed cash moves to the next week,
  and a driver with an open fraud flag waits for review. Off until `DRIVER_PAYOUT_ENABLED` is 1.

- **A Pitaka page in the portal, a freeze button and a daily check (Phase 45.9, 45.10).** Money →
  Pitaka shows the total iPasada holds for passengers, each balance and its history. Admins can
  correct a balance or freeze a Pitaka, always with a reason. Every morning each balance is checked
  against its own history, and lost top-ups or unusual use become fraud flags. A passenger who
  deletes their account is told how much Pitaka they will lose and has to agree first.

- **Admins can add to or take from a passenger's Pitaka (Phase 45.9, part 1).** Through the same
  adjustments flow as drivers: a reason is required, large amounts need a second admin, the
  passenger is notified, and a Pitaka can never go below zero. The portal page comes next.

- **Fare refunds can go straight to Pitaka (Phase 45.6).** On a ride's page, a refund now goes to the
  passenger's Pitaka at once, and the passenger is told. A fare paid with Pitaka always goes back
  there. For GCash or Maya fares, the admin can still send it back to the original account if the
  passenger prefers. Large refunds still need a second admin, and each is added once.

- **Rides can be paid with Pitaka (Phase 45.5 and 45.7).** The fare is set aside when the ride is
  booked. It is given back if the passenger cancels, no driver is found, or the passenger doesn't
  show. It is taken at drop-off, and the driver's app is told there is nothing to collect. The driver
  gets the fare in their wallet when the trip is completed, the same way as GCash and Maya fares.
  - Without enough in Pitaka the booking is refused before any driver is asked, so the passenger can
    top up or pick another way to pay.
  - Pabili stays cash, because the driver pays the store first.
  - Passengers can make Pitaka their usual way to pay.
  - The old "wallet credit" option, which was accepted but never charged, is gone.

- **Passengers can top up Pitaka by GCash or Maya (Phase 45.4).** They pick ₱50, ₱100, ₱200 or ₱500
  and pay on the GCash or Maya page. The money is added once, only after the payment is confirmed.
  The app must show that Pitaka money can't be cashed out before every top-up, or the server refuses.
  - A Pitaka holds at most ₱10,000, and a passenger can top up at most ₱5,000 a day. Both can be
    changed in Configuration.
  - A payment GCash or Maya already took is never refused. If it goes over the limit, it is added
    and a fraud flag is raised for an admin.
  - Top-up has its own switch, `PITAKA_TOPUP_ENABLED`, which stays off until a lawyer confirms
    no BSP license is needed.

- **Pitaka, the passenger wallet, has its records (Phase 45.2).** Each passenger gets a wallet kept
  apart from the driver wallet. Every peso in or out is written once and never changed. The database
  itself refuses a balance below ₱0. A ride's fare can be set aside, then taken at drop-off or given
  back, and each happens only once. Off until `PITAKA_ENABLED` is turned on. The rules (no cash-out,
  ever) are in `docs/PITAKA.md`.

- **Phones are now told about rides while the app is closed.** The server sent some notifications,
  but not the ones that matter most. Drivers now get ride offers, and passengers joining their trip.
  Passengers hear that a driver accepted, arrived or finished, or that none was found.
  - An offer that has run out or was answered is never sent late.
  - Signing out, or signing in to another account on the same phone, stops the old account's
    notifications there. Phones that removed the app are dropped from the list.
  - A passenger's SOS is still never sent to the driver, on purpose.
  - It needs a Firebase key on the server: see "Push notifications" in `docs/DEPLOY.md`. The preflight
    check now fails in production if the key file is missing or unreadable.

- **The new badge form no longer breaks when you change who can earn it.** On Badges, switching
  between passengers and drivers should reset the goal and the reward, but the browser refused to run
  it and the old choices stayed. It resets them now.

- **Seasonal looks for the apps (Phase 44).** A new page, System → Seasonal looks, sets each season's
  dates, towns, colors and greeting, with a preview and an off switch. Eight seasons are ready, from
  New Year to Christmas, and a town fiesta can be added for its own town. When two overlap, the fiesta
  shows first, then the shorter season. Colors that are hard to read are refused. The apps ask
  `GET /app/season` and get the next 90 days, so a season starts and ends on time even without signal.
  Holy Week moves each year: its dates are set for 2027 and the page says when new ones are needed.
  `SEASONS_ENABLED` in Configuration turns them all off.

- **The Bonuses screen now counts wallet credit from badges.** A driver's badge reward showed in
  Earnings but not in "Bonuses this week" or the Earned list. It is now in all three.

- **Badges for passengers and drivers, some with a reward (Phase 42).** Passengers earn badges for
  rides, weeks in a row, errands and invited friends; drivers for passengers dropped off, errands,
  ratings and a clean record. Eleven badges are ready to use. Rewards are points or a voucher for
  passengers and wallet credit for drivers, and each is paid only once.
  - **Off until an admin turns it on** (`ACHIEVEMENTS_ENABLED` in Configuration). Check the list and
    the amounts on the new **Badges** page (under Money) first. There, admins can add a badge, change
    a goal or reward, limit it to one town, switch it off, and see who earned it and what it cost.
  - Earlier rides count, but a badge already reached before launch day (or before it was added or
    its goal changed) comes without the reward, so launch day does not trigger a large payout.
  - Driver rewards count toward the monthly bonus budget, and show as bonuses in Earnings. When the
    budget is used up, the badge is given and the reward is paid the next month.
  - Walk-ins do not count for passengers, and only 2 rides a day with the same passenger count for
    drivers. A driver's badges are never checked during a trip.
  - New: `GET /me/achievements`, `POST /me/achievements/seen`, and a daily check at 9 AM. The deploy
    adds the starting badges and never overwrites what an admin changed.

- **A failed deploy now shows as failed.** The deploy kept going after an error, so it could show
  green on GitHub while the live site stayed on the old code. It now stops at the first error,
  checks that the server really has the new commit before touching the database, and keeps the old
  styles and scripts in place if the code can't be updated.

- **The automatic tests on GitHub can run again.** They stopped during setup because the example
  settings turn on live updates without keys, so no test ever ran there. The test setup now has
  made-up keys, and the code check no longer fails over a false alarm that only shows on Windows.
  A type check in the sign-in token code was also tidied up; sign-in works as before.

- **Driver sign-up no longer reveals whether a license is registered or blacklisted (completes
  security fix VULN-007).** The license was checked before the texted code, so anyone could look up
  license numbers without a real code. The code is now checked first. A driver whose license is
  refused needs a new code to try again, because the first one has been used.

- **Sign-in code limits now hold when many requests arrive at once (security fix VULN-032).** Each
  code allows 5 guesses and each number 3 texts per hour, but requests sent at the same moment
  were all let through before being counted: in a test, 12 out of 12. An attacker could have used
  that to guess codes faster or run up the SMS bill. Each request is now counted first, so exactly
  5 guesses and 3 texts get through.
- **Sign-in codes also work without Redis as the cache store.** Codes stay in Redis when
  `CACHE_STORE=redis`, as in production; with any other store they are kept in the app's cache.

- **The one-time code tests now use Redis, as the live app does.** `OtpServiceTest` ran with the
  in-memory test cache, so it depended on where the code was stored and could fail even though
  sign-in codes worked. It now always checks the Redis setup that production uses. Only the test
  changed.

- **Updated `laravel/pint` from 1.30.4 to 1.30.7 (security fix VULN-030).** Pint is the code
  formatter developers run; it isn't used by the live app. The old version could be tricked into
  writing a file outside the project. Its formatting results on our code are the same. The other
  half of VULN-030, `predis/predis`, was updated earlier.

- **Updated `league/commonmark` from 2.10.8 to 2.10.15 (security fix VULN-029).** This is the
  library Laravel uses to turn Markdown into HTML. The old version could be made to hang by
  specially written Markdown. iPasada doesn't turn anyone's text into Markdown, so nothing was
  exposed. The app behaves the same.

- **Updated `symfony/error-handler` from 7.4.22 to 7.4.27 (security fix VULN-028).** This clears
  CVE-2026-149630, where a specially worded error message could make the app write the whole
  exception to the log many times over. Our check found production wasn't exposed because debug
  mode is off there. It's a patch release, so error pages and logging work the same.

## 2026-12-20

- **Updated `symfony/routing` from 7.4.24 to 7.4.27 (security fix VULN-027).** This clears three
  published advisories about localized routes, routes made only of optional parts, and
  RedirectController. iPasada uses none of those, so nothing was exposed. It's a patch release,
  so routes work the same.

- **Updated `symfony/psr-http-message-bridge` from 7.4.24 to 7.4.27 (security fix VULN-026).**
  This clears two published advisories, one of them rated critical, in its UriSigner and HttpCache
  handling. iPasada doesn't use PSR-7 requests or Symfony's UriSigner (Laravel signs its own
  links), so nothing was exposed. It's a patch release, so the app behaves the same.

- **Updated `symfony/http-kernel` from 7.4.25 to 7.4.27 (security fix VULN-025).** This clears six
  published advisories, mostly in Symfony's HttpCache and ESI features. iPasada doesn't use those
  features, so nothing was exposed, but the old version kept showing up in `composer audit`.
  It's a patch release, so nothing about how the app behaves changes.

## 2026-12-19

- **The public uptime check no longer says which service is down (security fix VULN-024).**
  `/health/ping` used to tell anyone whether the database, Redis, the scheduler, the queue
  workers and Reverb were up, which tells an attacker what is weak at that moment. Now it answers
  only `{"ok": true}` (200) or `{"ok": false}` (503). To see the breakdown, set a long random
  `HEALTH_TOKEN` in `.env` and have the uptime monitor send it in an `X-Health-Token` header.
  With no token set, nobody gets it. The admin **System health** page still shows everything.

- **The book-by-text webhook only takes its secret in a header now (security fix VULN-022).**
  `POST /api/v1/sms/inbound` used to also accept the secret as `?secret=` in the URL. URLs get
  written to web server, proxy and provider logs, so anyone who could read those logs could send
  fake texts. Now only the `X-Webhook-Secret` header counts, and a request with the secret only in
  the URL or the body is refused (403). When the SMS provider is set up, give it the header, not a
  URL with the secret in it. If a secret was ever used in a URL, change `SMS_INBOUND_SECRET`.

- **Redis client updated: predis/predis 3.8.0 → 3.8.2 (security fix).** Closes advisory
  PKSA-2579-w4mt-p2q2, where a crafted RESP3 set reply could tie up the CPU. The app talks the
  older RESP2 protocol, so it was likely not reachable, but the fixed version removes the risk.
  Redis ping, keys, sets, pipelines and the cache all checked against the live server.

- **The AI document check can no longer be talked into a low rating by text hidden in a forged paper (security fix VULN-020).** The AI now has to list any text in a paper that tries to instruct it. Such a paper is always rated High risk, and the admin page shows a red warning quoting that text. The overall rating is now worked out on our side and is never lower than the worst single paper, so a persuaded model can't show "Low risk" next to a High paper. What the applicant typed in the form is now sent to the AI as fenced-off data it is told never to follow. The check still only advises; an admin still approves or rejects every application.
- **Updated the request library `symfony/http-foundation` from 7.4.25 to 7.4.27 (security fix VULN-019).** This fixes 8 advisories. The two that matter here: a crafted upload could make the app treat a file already on the server (such as `.env`) as an uploaded document, which the driver onboarding, TODA application and KYC uploads would then save; and a forwarded-IP header split across several lines could let a client choose the IP address the app sees for rate limits and fraud checks. The rest cover signed URLs, HTTP caching, sessions and a PostgreSQL session store. Only this one package changed; nothing in the app's code changed.
- **Updated the HTTP client `guzzlehttp/guzzle` from 7.17.0 to 7.19.1, plus its helper `guzzlehttp/psr7` from 2.13.6 to 2.13.8 (security fix VULN-018).** On a long-running PHP server (Octane, RoadRunner, Swoole), the old version could take a `Proxy:` header sent by a visitor and route the app's outgoing requests through that address. It also misread some response headers and could leak proxy credentials. We run PHP-FPM today, so the main bug wasn't reachable, but the fix keeps it safe if that changes. No app code changed.
- **Updated the email sender `symfony/mailer` from 7.4.24 to 7.4.27 (security fix VULN-017).**
  In the old version, bare line breaks in a message could make the SMTP connection treat
  part of the content as mail-server commands, and S/MIME-encrypted mail could reveal its
  BCC recipients. Production sends through SMTP, so this applies there. Only this one
  package changed; nothing in the app's code changed.

- **Updated the email library `symfony/mime` from 7.4.24 to 7.4.27 (security fix VULN-016).**
  The old version could be slowed down or run out of memory by odd email headers (long runs
  of spaces, invalid UTF-8, crafted display names), could send to the wrong domain for some
  unusual addresses, and its DKIM signing left part of the message unsigned. Only this one
  package changed; nothing in the app's code changed.

- **API sign-in tokens are now tied to the account's role, and staff tokens last 12 hours
  (security fix VULN-015).** Before, every token, an admin's included, lasted 90 days and
  could do anything the account could do, even after the account's role changed. Now each
  token records the role it was issued for (`role:DRIVER`, `role:ADMIN`, ...) and stops
  working if the role changes. Admin and TODA tokens end after 12 hours
  (`SANCTUM_STAFF_EXPIRATION`, in minutes). Drivers and passengers keep the 90-day sign-in,
  and their existing tokens keep working; staff signed in through the API must sign in again.
  The web portal's sessions are not affected.

- **The live-update socket server (Reverb) now only accepts our own sites, and rate limits each
  connection (security fix VULN-014).** Before, any website could open a socket to it, and
  one connection could send messages without limit. Now only pages from the host of
  `APP_URL` and from `REVERB_HOST` are accepted (the mobile apps send the socket host as
  their Origin), unless `REVERB_ALLOWED_ORIGINS` lists other hosts; a bare `*` is ignored in
  production. Each connection may send 60 messages a minute
  (`REVERB_APP_RATE_LIMITING_ENABLED`, now on by default). Restart Reverb to apply.

- **GCash / Maya payment webhooks can no longer be replayed (security fix VULN-013).** Each
  callback must now carry an `X-Timestamp` header (Unix seconds), and `X-Signature` must be
  the HMAC-SHA256 of `"<timestamp>.<raw body>"`. Callbacks more than 5 minutes old or ahead
  are refused, and the exact same signed callback is only acted on once. Before, a captured
  callback stayed valid forever. This matches the PayMongo webhook. Whatever sends these
  callbacks (the gateway adapter) must sign the new way.

- **Laravel updated from 12.74.0 to 12.77.0 (security fix VULN-012).** This clears the
  framework's 9 published advisories, among them an open-redirect bypass in
  `enforceSameOrigin()`, URL and HTML injection through a proxy's `X-Forwarded-Prefix`, and
  slow or bypassable `distinct` validation. None of these features is used by the app today,
  so the risk was low, but the patch keeps it that way. Only `laravel/framework` changed in
  `composer.lock`. Run `composer install` after pulling.

- **The `TRUSTED_PROXIES` setting now works, and can no longer be set to trust everyone
  (security fix VULN-011).** It was read in `bootstrap/app.php` before `.env` is loaded, so a
  value in `.env` was silently ignored: behind Cloudflare or a load balancer every visitor
  would look like the same IP, and per-IP limits (texted codes, sign-in, trip links) would
  block everyone together. It is now read from config on every request
  (`app/Http/Middleware/TrustProxies.php`), so it also survives `config:cache`. You can write
  `cloudflare` for Cloudflare's ranges. `*` is refused in production, because anyone reaching
  the server directly could then fake their IP and dodge the limits. Only the client IP,
  HTTPS and port are taken from a proxy, never `X-Forwarded-Host` or `-Prefix`. Leave it
  empty with the standard nginx setup. Tests: `TrustedProxiesTest`.

- **Shared trip links now stop working after the ride (security fix VULN-010).** A
  `/track/...` link (sent when a passenger shares a trip, on auto-share and in SOS texts)
  used to show the pickup and drop-off addresses forever, to anyone who had it, with no limit
  on how fast links could be tried. Now the page and its status feed answer "This trip has
  ended" (410) 30 minutes after a booking is completed, cancelled or marked no-show, so
  followers still see that the ride arrived, but the addresses don't stay readable. Both
  routes are also limited to 60 requests a minute per network (the page polls every 10
  seconds). New tests in `PublicTrackingTest`.

- **The fraud scan now flags many sign-ups from one network (security fix VULN-008, partial).**
  The "2 accounts per phone" limit trusts a phone ID that the app reports, and a script can send
  a new one with every sign-up. The scan now also groups new accounts by the IP address saved
  with their sign-up consent, which the app cannot choose: 5 or more in 7 days raise a
  "Many sign-ups from one network" flag that lists the accounts and how many phone IDs they
  used. It is a flag, not a block, because mobile networks and a TODA office's Wi-Fi share one
  address. A real device check (Play Integrity / App Attest) still needs a Google Cloud and Apple
  setup and is not done yet. Migration adds the `SIGNUP_BURST` flag type.
- **Sign-up no longer reveals whether a number has an account until the code checks out
  (security fix VULN-007).** Anyone could send any phone number to the sign-up endpoints with a
  made-up code and learn from the "already has an iTrike account" answer whether that person
  uses iTrike. The code is now checked first, so only whoever holds the phone sees that answer;
  everyone else gets the usual "wrong code" message. New test in `AuthTest`.
- **TODA cash-ins now have 24-hour limits and a rate limit (security fix VULN-006).** A TODA
  President could credit any member's wallet ₱5,000 at a time, as often as they liked, so a
  misused or stolen president account could create unlimited wallet credit. Cash-ins (app and
  portal) now go through `SettlementService::todaCashIn()`, which allows at most ₱10,000 per
  driver and ₱50,000 per president in any 24 hours. Change the limits with
  `TODA_CASH_IN_DRIVER_DAILY_LIMIT` and `TODA_CASH_IN_PRESIDENT_DAILY_LIMIT`. It locks the
  president and the wallet first, so two cash-ins at once cannot both get under a limit. Both
  cash-in routes also allow at most 20 requests a minute.

- **Local MySQL and Redis are no longer open to the network (security fix VULN-003).** The Docker
  setup published both on every network interface, with MySQL root password `secret` and no Redis
  password, so anyone on the same Wi-Fi could read or change the database and the OTP store. Both
  now listen on this computer only and need real passwords, kept in the `.env` next to
  `docker-compose.yml`. `.env.example` explains that `DB_PASSWORD` and `REDIS_PASSWORD` must match it.

- **GitHub Actions are pinned to exact commits (security fix VULN-002).** The workflows used
  moving tags like `@v4`, so whoever controls an action's repo could change the code that runs
  here, including `appleboy/ssh-action`, which holds the server's SSH key during a deploy. Every
  action now points at a fixed commit, with its version in a comment. Both workflows run with a
  read-only token, and Dependabot opens a pull request each week when an action has a new version.

- **Admins and TODA presidents need their password and a texted code to sign in to the API
  (security fix VULN-001).** The portal already asked for both, but the API (`app=admin` or
  `app=toda`) gave a 90-day token for a texted code alone or for a password alone. So a stolen
  SIM, a phished code or a leaked password was enough to approve drivers, open their ID scans or
  credit wallets. Staff now sign in with the password, get a texted code, and send it back as
  `device_code`; a code alone is refused. Drivers and passengers sign in as before.

- **Store reviewer accounts sign in without the texted code (Phase 41).** App Store and Google
  Play reviewers sign in from abroad and cannot get a PH SMS. A super admin or a general admin can
  now flag a demo driver or passenger account as a store reviewer on its portal page ("Store
  reviewer: signs in without the texted code"). That account skips the new-phone code; the
  password, the app and role checks and the sign-in limits still apply, and the phone is still
  trusted as usual. Every reviewer sign-in, and every flag change, is written to the audit trail.
  Portal and TODA accounts can never be flagged. Turn the flag off after the app is approved.

- **Drivers can delete their own account in the app (Phase 41).** Both app stores require it. A
  driver confirms with their password, and it only works when their wallet is at exactly â‚±0,
  nothing is still being paid to them, and they are not on a trip, in a terminal queue, holding
  a scheduled ride or on hold. Each case tells them what to do first. Deleting signs them out
  everywhere, blanks their personal details, frees their mobile number and their TODA body
  number, and removes their vehicle and vehicle-care notes. Their license, papers, selfies,
  trips, earnings and commissions are kept for safety reports and the law. The portal's privacy
  request page still erases passenger accounts only.

- **App releases now know where an app was installed from (Phase 41.5).** Each release is an APK
  download, a Google Play release or an App Store release. Apps installed from a store are only
  offered that store's releases and are sent to the store page, never to an APK, which Google Play
  does not allow. Admins add a store release on the App releases page once the store has published
  it, so nobody is sent to an update they cannot get yet. Older APK apps work exactly as before.
  The App Store links are set with `APP_STORE_URL_CUSTOMER` and `APP_STORE_URL_RIDER` once Apple
  gives each app its id.

- **Fix: fairer drop-off fare cap when GPS was thin (Phase 39.4 follow-up).** If the driver's location wasn't being sent during the ride, the cap fell to the base fare, so an honest longer ride couldn't be charged properly. The cap now also uses the straight line to the trip's last known GPS point. GPS points after the drop-off time are ignored (drop-offs saved offline and sent later), and tiny GPS jumps while parked no longer add distance. A new test covers the town ordinance cap.

- **Fix: TODA pages no longer fail for app sign-ins (Phase 39.3 follow-up).** The new "switched-off account" check on TODA pages also runs on mobile API calls, which have no web session. That made some president API requests fail with an error. It now signs out only web sessions, and treats an account as switched off only when it really is.

## 2026-12-18

- **Masked calls (Phase 39.5).** New POST /api/v1/bookings/{id}/call. The server rings the caller from the iPasada number, then connects them to the passenger or driver on the other side, so neither sees the other's number. It works for riders who booked by text too. Calls go through a swappable provider: `CALLS_DRIVER=log` (logs the call, rings nobody, for trying the flow) or `twilio` (`CALLS_FROM_NUMBER`, `TWILIO_ACCOUNT_SID`, `TWILIO_AUTH_TOKEN`). An Infobip adapter can be added behind the same interface. Calls are off (no button) until `CALLS_DRIVER` is set. Only possible while the ride is on, max 5 calls per 10 minutes, and every call is logged.

- **Fare set at drop-off for text rides (Phase 39.4).** Someone who books by text to a place iPasada doesn't know no longer gets a made-up drop-off fare. The reply says the fare goes by distance and is set on arrival. At drop-off the driver types the fare. The server caps it at the town's ordinance fare for the distance actually driven, measured from the trip's GPS trail (or a straight line if the trail is thin), plus â‚±5 for rounding. If the town has no ordinance, the TODA's own fare is used. The passenger gets the final fare by SMS. This protects riders from overcharging without blocking honest drivers.

- **TODA dispatchers (Phase 39.3).** A TODA president can now add terminal staff under Operations â†’ Dispatchers: name, phone and password, up to 10 per TODA. A dispatcher signs in like a president (password plus a texted code) but only sees Book a ride, and only the rides they booked themselves. They can't open the queue, fares, drivers or any admin page. The president can switch a dispatcher off at any time, which also signs them out. Walk-in riders can now be booked by the staff at the bay, not only by the president.

- **Fix: the budget month and points expiry (Phase 38 follow-up).**
  - The monthly budgets now count the Philippine calendar month. Before, rides in the last 8 hours of a month were counted in the next month, and the totals did not match the Promos page.
  - Cancelling a ride that used points now gives the points back with their original age. Before, a cancelled ride made old points look newly earned, so booking and cancelling could keep points from ever expiring.

- **Checks against reward and bonus abuse (Phase 38.6).**
  - The fraud scan now flags a passenger whose referral code got 5 or more sign-ups within 7 days ("Many friends signed up with one code"). It shows how many were rewarded and how many signed in on the referrer's own phone.
  - Driver goals and streaks count at most 2 rides a day with the same app passenger. A driver and a friend can no longer reach a goal with short rides back and forth. Walk-ins and texts share one account, so each of those still counts.

- **Reward points expire after 12 months (Phase 38.5).** Unused points expire 12 months after they are earned, and the oldest are used and expired first. A daily job at 6:30 am (`itrike:rewards:expire-points`) takes off what has expired and pushes a reminder 30 days before points expire, once for each batch. Running the job twice takes nothing more off. The passenger rewards API now gives `expiring` (how many points and when) and `expiry_months`. The period is `REWARD_POINTS_EXPIRY_MONTHS` in Configuration, and 0 means points never expire. This stops points from piling up into a cost with no end.

- **Monthly budgets for discounts and driver bonuses (Phase 38.4).** There are two new settings in Configuration: `REWARD_MONTHLY_BUDGET` for passenger discounts and `BONUS_MONTHLY_BUDGET` for driver bonuses iPasada funds. A town can also set its own on the Towns page. Both start at 0, which means no limit. When a budget is used up for the month:
  - New promo claims, referral gifts and reward points stop until the 1st. Vouchers and points passengers already hold still work, so spending can go over the budget by what is already held.
  - iPasada-funded bonuses stop. TODA-funded bonuses go on.
  - The operator gets an email at 80% and at 100%, once a month for each budget.
  - The Promos and Incentives pages show a bar with how much of the budget is used.

  This keeps rewards from costing more than planned.

- **Each TODA sets its own pabili limit (Phase 38.3).** On the TODA portal's Fares page, a president can set the most a passenger may ask their drivers to spend on pabili items, up to iPasada's â‚±1,000 limit (ERRAND_MAX_BUDGET). The passenger app's fare sheet shows that TODA's limit, and a bigger budget is refused when booking. Leaving it empty uses iPasada's limit. This matters because drivers pay the store with their own money first.

- **Pabili item refunds (Phase 38.2).** Within 3 days of a pabili delivery, the passenger can ask for the item cost back (wrong items, some missing, damaged, or not delivered), up to what the receipt said. Admins see the requests at the top of Adjustments and refunds, next to the receipt and delivery photos. They decline with a reason, or approve and choose who pays: the driver (taken from their wallet) or iPasada. The passenger is paid back by GCash or cash outside the app, and the reference is kept. Big refunds wait for a second admin like other money changes; if that admin rejects it, the request goes back to the queue. Passenger history and booking details show the refund's status.

- **Rider app knows when to ask for the delivery code (Phase 38.1).** An errand now says whether its drop-off needs the receiver's code, without giving the code itself, so the rider app can show the code box only when it is needed.

- **Padala delivery code (Phase 38.1).** Each padala now gets a 4-digit delivery code. When the driver picks up the parcel, the receiver gets the code by text (English and Filipino), and the driver must enter it at the drop-off before the trip can finish. Five wrong codes lock it for 15 minutes, like the boarding PIN. The sender sees the code in their app in case the text is late; the driver never sees it. Padala booked before this change finish without a code. This proves the parcel reached the right person.

- **Code check fix for conduct reviews (Phase 37.6).** Declared the review's date fields and the TODA link so the static check (Larastan) passes without adding to its list of ignored errors. No change in behaviour.

- **Drivers are told when a review about them opens, and can give their side (Phase 37.6).** When repeated complaints open a conduct review, the driver now gets a notification. In the rider app's Conduct notices they can write their side, and change it until the review closes. The TODA president is notified when they do. The TODA and admins see the driver's side on the driver's conduct page, and a "Driver gave their side" tag in the review lists. When the review closes, the driver sees the outcome. No passenger names are shown to the driver.

- **On-call rota for late support requests (Phase 37.5).** New page: Support inbox â†’ On-call rota. Admins and support agents set who is on call each weekday and between which hours (Philippine time); the page shows who is on call now and how many hours a week have no one. When an iPasada request goes late, and again at the second alert, the person on call gets an email and a notification listing the requests, along with the support lead. If no one is on call, the lead's email says so. The Support inbox shows who is on call now.

- **Late iPasada requests get a second alert (Phase 37.4).** When an iPasada support request passes its deadline, the support lead is emailed as before. If it is still open 4 hours later, a second alert goes out and the request's history shows "Still late: support lead told again" (staff only). The wait is `SUPPORT_SECOND_ALERT_HOURS` in Configuration. Passing a request to another team resets both alerts.

- **TODA complaint deadlines pause at night and on holidays (Phase 37.2 and 37.3).** Decision: TODA officers answer by day, so a TODA's deadline now counts only open hours (7 AM to 8 PM by default) and skips the dates on a new holiday list. A ride complaint sent Friday morning with 48 hours is now due the following Tuesday evening, not Sunday morning. Configuration has `TODA_OPEN_HOUR`, `TODA_CLOSE_HOUR` and `SUPPORT_HOLIDAYS` (seeded with the fixed-date Philippine holidays; add Holy Week and other proclaimed days). Each town can set its own hours and add its own holidays, such as the fiesta, on the Towns page. iPasada's deadlines, including safety ones, still run around the clock.

- **Dispatch before and after (Phase 36.6).** The dispatch card on System health now compares the last 7 days with the 7 days before: time to first offer, time to accept, and the share of rides with no driver, each marked faster or slower. This shows whether a change to dispatch, like the wheelchair wait, actually helped. The new `DispatchStatsService::comparison()` reuses the Phase 32.3 numbers.

- **"Busy near ... now" for drivers (Phase 36.5).** New `GET /driver/demand-hint`. It returns the pickup spot in the driver's TODA (grouped to about 100 m, like the demand report) where most rides started at this weekday and hour over the last 6 weeks. It only returns a spot that averages at least 1.5 rides in that hour, so drivers aren't sent somewhere quiet. Cached for 10 minutes.

- **Arrival times learned from past rides (Phase 36.4).** A new `TravelTimeService` learns how fast tricycles really get around each town at each hour of the day. It uses finished rides from the last 60 days: the straight-line distance over the time from boarding to drop-off, taking the middle value and leaving out odd rides. An hour with fewer than 8 rides uses the town's all-day speed; a town without enough rides starts at 14 km/h. The passenger's trip now includes `eta` (minutes to the pickup, or to the drop-off once on board), and the fare estimate includes `trip_minutes`.

- **Wheelchair rides wait for a driver who can take the wheelchair (Phase 36.3).** Decided: when drivers are in line but none is tagged for wheelchairs, the ride now waits (3 minutes by default, new setting `DISPATCH_WHEELCHAIR_WAIT_SECONDS`, 0 turns it off) and looks at the line again every 30 seconds. A tagged driver who joins gets it, even without the ride's other tags. When the wait is over, the first in line is asked as before. The ride doesn't wait if the TODA has no driver tagged for wheelchairs, since there's nobody to wait for. The booking reports `waiting_for_help` so the passenger app can say why it's taking longer.

- **Fares above the town's ordinance stay refused (Phase 36.2).** Decided: a TODA fare request above the fare ordinance is refused, not lowered to the ceiling on its own, so the TODA always sees and approves the fare that goes live. A new test locks this in, including that every part over the ceiling is named, a fare exactly at the ceiling is fine, peak pricing stops at the town's cap and another town's ordinance doesn't count.

- **Roads where tricycles may not stop, for the apps' maps (Phase 36.1).** The town info the apps load (`/me/town`) now lists the town's no-stop roads that are in force, with their shape and reason. The passenger app draws them on the booking map and the driver app gets a map and list of them.

- **Ride offers by SMS when the driver app has no signal (Phase 40.4).** When a ride is offered to
  a driver whose app has sent nothing (no queue heartbeat, no GPS fix) for 60 seconds, the offer
  is also texted to the driver with a 4-digit code. The driver replies `OO 1234` to take the ride
  or `HINDI 1234` to pass, through the same number used for booking by text. Because a text is
  slower than the app, such an offer stays open for 90 seconds instead of 20. The 60 seconds is
  the new admin setting `DISPATCH_SMS_OFFER_AFTER_SECONDS` (0 turns it off). Every SMS offer is
  logged as `ride_offer_sent_by_sms`. It needs the inbound SMS number (SMS_INBOUND_SECRET) and
  Semaphore to be set up, like booking by text.

- **Each town's map area for saving it offline (Phase 40.2).** `GET /me/town` now includes
  `area`: the box around the town's terminals plus about 3 km, at most about 30 km a side (so one
  terminal placed far away by mistake cannot make a huge download). The passenger app uses it to
  save the town's map on the phone. It is null while a town has no terminals.

- **Trip steps sent late keep their real time (Phase 40.1).** The driver app saves boarded,
  dropped off and finish on the phone when there is no signal, and now sends the time each was
  tapped (`happened_at`). Boarding, drop-off, errand pickup and delivery, and trip completion
  record that time instead of when the signal came back, so trip lengths and dispute records are
  right. The phone's clock is only trusted within limits: not in the future, at most 3 hours old,
  and never before the step before it. Arrival still uses the server's time, because the
  passenger's 5-minute wait should start when they can be told. A step that arrives 2 minutes or
  more after it happened is written to the activity log as `trip_step_sent_late`.

## 2026-12-10

- **Admins per town on more pages (Phase 35.6).** An admin assigned to towns now sees only the
  passengers, discount checks and fraud flags of people in those towns: drivers by their TODA,
  passengers by the TODAs they ride with or their account's town. People with no known town
  yet, such as a new passenger with no rides, stay visible to everyone. Opening someone else's
  record gives "not your town". Driver bonuses show the admin's TODAs plus bonuses for every
  TODA. Only an admin covering every town can change or create a bonus for every TODA. Ads,
  promo codes and announcements stay open to every admin: they are system-wide, and an ad
  already names its towns.

- **More settings per town (Phase 35.5).** A town can now set its own support deadline, safety
  deadline, reward points per ride and passengers per shared tricycle. Blank uses the system
  setting. A request about a ride takes the ride's town's deadline. Points take the town of the
  ride. The shared-ride seat cap follows the trip's town. Working out "which town is this
  person in" moved to `Town::ofUser()`, so the hotline, deadlines and points agree.

- **Town hotline in text bookings (Phase 35.4).** Once a text names a known terminal, the
  replies (booking found, no tricycle waiting, booking cancelled) end with "Questions? Call the
  {town} hotline: â€¦" when the town has one. A text booking in a town that is not open yet now
  says so, instead of "no tricycle is waiting".

- **Your town's hotline (Phase 35.3, server).** New `GET /api/v1/me/town` gives the town a
  driver or passenger is in, with its hotline and support email, for the Safety and Help screens.
  A driver's town is their TODA's. A passenger's is where they are now (when the app sends a
  location), else their account's town, else the town of their last ride.

- **"Tell me when it opens" (Phase 35.2).** Passengers in a town that is not open yet can ask to
  be told when it starts (`POST /api/v1/passenger/town-waitlist`, and `DELETE` to stop). When an
  admin sets the town to Open, everyone waiting gets a push and an SMS in their own language,
  and the save message says how many were told. Each person is told once, so pausing and
  reopening a town does not text them again. The not-open fare reply now says whether the
  passenger is already waiting.

- **Town details when a town is not open (Phase 35.1).** The fare check for a town that is being
  set up or paused now also sends the town's name, status and hotline, so the passenger app can
  show a proper "coming soon" screen instead of a bare error.

- **Push and SMS in the person's language (Phase 34.4).** Every push the server sends (papers
  expiring, renewals, discounts, conduct notices, bonuses, wallet changes, refunds, rewards,
  booked rides, lost items, support replies, the ride check, trip chat, selfie checks, tricycle
  care) now uses the reader's saved language, and so does the inbox copy. The SOS and trip-share
  texts to emergency contacts use the passenger's language, since contacts are usually family.
  The Filipino is in `lang/fil.json`, keyed by the English, through the new `App\Support\Text`
  helper; Bisaya, Ilokano and any missing line fall back to English. `PushTextTest` scans the code
  and fails if a message has no Filipino or its placeholders differ. Still English: text written
  by staff (announcements, rejection reasons), dates, and SMS bookings from phones with no account.

- **Ads billing (Phase 33.8).** Advertisers now pay per 1,000 views plus per tap. The standard rates
  (â‚±50 per 1,000 views and â‚±2 per tap to start) are on the Configuration page, and each advertiser
  can have its own on the Advertisers page. Taps the fraud guard blocked are not charged. On the
  1st of each month, `itrike:ads:invoice` makes one invoice per advertiser for the month before,
  with a line per campaign; admins can also make them by hand. The new Ad invoices page (from Ad
  campaigns, for marketing and finance staff) lists them by status with the total unpaid, and each
  invoice can be printed or saved as PDF, marked paid (bank, cash, GCash, Maya, with a reference),
  voided with a reason, or sent as a GCash / Maya pay link that marks it paid by itself. Tested in
  `AdBillingTest`.

- **Link a GCash or Maya account (Phase 33.7, server side).** With Xendit as the gateway, a
  passenger can link GCash or Maya once (`/me/wallet-links`): they approve it in the wallet app,
  Xendit's webhook activates it, and from then on their GCash / Maya rides are charged from the
  linked account when a driver accepts, with no checkout page to open. Unlinking ends it at Xendit
  too, and deleting the account ends every link. Only a masked hint of the number (â€¢â€¢â€¢â€¢4567) is
  stored. PayMongo cannot link GCash, so with PayMongo the API says linking is not available.
  Tested in `GatewayPaymentTest`.

- **Daily match of online payments (Phase 33.6).** Every morning at 6:10 (`itrike:payments:match`,
  or with `--date=` for any day), the payments PayMongo and Xendit settled are compared with the
  rides and top-ups marked paid here. The fee each payment cost is saved on it. Each mismatch
  becomes a new "Online payment does not match" fraud flag: marked paid here but not at the
  gateway, a different amount, money the gateway took that matches nothing, or a refund still
  owed after the automatic one failed (that refund is tried again first). Mismatches also email
  `ALERT_EMAIL`, and so does a gateway whose list cannot be read. Running it twice updates the
  same flags. Tested in `GatewayPaymentTest`.

- **Driver top-ups by GCash or Maya (Phase 33.5, server side).** With a gateway connected,
  `POST /driver/wallet/topup` now opens a GCash or Maya checkout and returns its link; the wallet
  is credited once the gateway confirms (once only, even if the webhook repeats). If the gateway
  is down, the top-up fails cleanly with a message to top up in cash at the TODA. The wallet
  response says whether online top-ups are on, and the limits. Tested in `GatewayPaymentTest`.

- **Refunds go back through GCash and Maya (Phase 33.4).** A refund from a ride's page (Money
  controls) for a fare paid online is now sent back through the gateway it was paid with, and
  the reason, the gateway's refund reference and who approved it are kept (`gateway_refunds`)
  and shown on the ride page. If the gateway refuses, nothing is changed, the admin sees why,
  and the refund can be asked for again. Cash fares are still refunded by hand as before.
  Tested in `MoneyControlsTest`.

- **Pay a ride by GCash or Maya (Phase 33.3, server side).** GCash and Maya cannot hold money, so
  nothing is charged at booking: when a driver accepts, the server opens the checkout, and
  `GET /passenger/bookings/{id}/payment` gives the app the link (reused for 30 minutes, then a
  new one). The ride screen shows the payment status. If the passenger has not paid by drop-off,
  the fare is paid to the driver in cash as usual. A payment that lands after that, or for a
  no-show, is refunded in full automatically. Fares paid online reach iPasada, so at drop-off they
  are credited to the driver's wallet (minus the usual commission). The fare estimate tells the
  app whether GCash and Maya are on (`online_payment.available`). Tested in `GatewayPaymentTest`
  and `DispatchTest`.

- **Payment gateway service (Phase 33.2).** One `PaymentGateway` interface with PayMongo and Xendit
  adapters, picked by `PAYMENTS_GATEWAY`. It opens a GCash or Maya checkout, reads the gateway's
  webhook at `/api/v1/payments/gateway/{paymongo|xendit}/webhook` only after checking its signature
  (PayMongo's signed header, refused when over 5 minutes old; Xendit's callback token), and records
  the result against the ride payment or driver top-up. Replays change nothing and a wrong amount
  is refused. Every checkout and refund is kept in `gateway_payments` / `gateway_refunds`. After
  paying, people land on a short "go back to the app" page. Tested with the gateways faked in
  `GatewayPaymentTest`; check against each gateway's test mode on staging before going live.

- **Payment gateway decided (Phase 33.1).** GCash and Maya will go through a payment gateway behind
  one interface, with PayMongo (the default, lower fees) and Xendit as the two choices, picked by
  `PAYMENTS_GATEWAY`. `docs/PAYMENTS.md` records the comparison, how a ride is paid (GCash and
  Maya cannot hold money, so the payment is taken when the driver accepts and refunded in full if
  the ride is cancelled), the settings, and what to check before going live.

- **Security updates for Symfony and Carbon.** `composer audit` reported known vulnerabilities in
  the libraries under Laravel, so they are updated to patched versions: `symfony/http-kernel` and
  `symfony/http-foundation` 7.4.25, `symfony/mailer` and `symfony/mime` 7.4.24 (an attacker in the
  middle could inject mail-server replies after STARTTLS), `symfony/routing` 7.4.24 (generated
  URLs could point at another host), and `nesbot/carbon` 3.15.2 with `symfony/translation`
  7.4.24 (long date formats or duration strings could use a lot of CPU). Two Symfony polyfills
  got patch updates too. Only `composer.lock` changed; `composer audit` is now clean.

- **App versions in use (Phase 32.6).** The App releases page now shows, for each app, how many
  phones used each version in the last 30 days (with a bar and a share), plus a Phones column per
  release, so you can see when an old version is rare enough to force off. The apps send their
  version with each request; a phone is stored only as a keyed hash of its device ID, never
  linked to an account, and rows for phones not seen for 90 days are deleted nightly. Tested in
  `AppReleaseTest`.

- **Alerts when background work stops (Phase 32.5).** Before, only a site that was fully down
  got noticed. Now `ALERT_EMAIL` also gets an email when:
  - the queue workers stop: the scheduler queues a heartbeat job every minute, and no run for
    5 minutes means the workers are down (offers stop timing out, texts stop going out);
  - Reverb stops taking connections (the apps fall back to slower polling);
  - the scheduler stops. It cannot report itself, so web and API requests check its heartbeat
    after the response, at most every 5 minutes.
  System health shows the queue workers and Reverb next to the database and Redis, and
  `/health/ping` now answers 503 when either is down. Tested in `OperationsTest`.

- **Dispatch alerts (Phase 32.4).** The 15-minute health check now emails `ALERT_EMAIL` when, in a
  town over the last hour, too many rides found no driver (default 25%) or too many ride offers
  timed out (default 50%). Both limits, and the rides a town needs in the hour before either can
  fire (default 5), are on the Configuration page; 0 turns an alert off. Each town's alert goes
  out at most once per alert window. Tested in `DispatchTest`.

- **Deploying no longer resets Configuration.** `deploy.sh` runs `SystemConfigurationSeeder` on
  every deploy, and the seeder overwrote every setting with its default, so changes made on the
  Configuration page (fare commission, passenger capacity, money approval limit, retention days)
  were silently undone by the next deploy. It now only adds missing settings and refreshes their
  descriptions (tested in `OperationsTest`).

- **Dispatch numbers on System health (Phase 32.3).** A new "Dispatch, last 7 days" section shows,
  by town and by hour of the day: rides asked for, rides that found no driver (nobody waiting, or
  nobody accepted), the average time to the first offer and to a driver accepting, and offers
  that timed out. Admins limited to some towns only see theirs. To count this:
  - bookings now record their TODA (`bookings.toda_id`; older rides get their trip's TODA);
  - a new `dispatch_misses` table records each ride that found no driver, including refusals
    that made no booking at all, which left no trace before.
  Tested in `DispatchTest` and `ContentAndHealthTest`.

- **Static checks pass again.** Larastan (run in CI) found 5 problems in code from Phases 31.4
  and 32.1: the load test account command in `routes/console.php`, and the driver's town lookup
  in `AuthController`. Both are fixed without changing what they do.

## 2026-12-09

- **Error reports from the portal and API (Phase 32.2).** With `SENTRY_LARAVEL_DSN` set, every
  unhandled error in the portal, the API, queue jobs and scheduled commands goes to Sentry, tagged
  api, portal or console. Before it leaves the server, the user, request body, cookies, headers,
  query string, log details, phone numbers and coordinates are removed (`App\Support\SentryScrub`,
  tested in `ErrorReportingTest`). The existing alert emails are unchanged. Empty DSN = off, and
  tests never report.

- **The apps learn the driver's town (Phase 32.1).** `/auth/me` and the sign-in reply now include
  `town`: the town of a driver's TODA, or null for passengers. The apps only use it to tag their
  crash reports by town.

- **Outside security test brief (Phase 31.8).** New `docs/OUTSIDE_SECURITY_TEST.md` for the person
  who will try to break staging before launch. It covers the rules (staging only, no denial of
  service), the focus areas (TODA scoping, staff roles, admins per town, the payment, release and
  SMS webhooks, the booking API, sign-in and uploads), the test accounts to make for each role
  and town, and what to do with the findings. `docs/SECURITY_REVIEW.md` now has an "Outside test
  findings" table and marks the off-server backup and `.env` items done. The test itself still
  needs the staging server and a tester.

- **Stricter portal security policy (Phase 31.6).** The portal now runs Alpine's CSP build, so
  its Content Security Policy no longer allows `'unsafe-eval'`. Scripts in `onclick`/`onchange`
  attributes and `javascript:` links are blocked too (`script-src-attr 'none'`). An injected
  script in a page now has far fewer ways to run. What changed for that:
  - The 27 inline handlers and confirm prompts became `data-confirm`, `data-print` and
    `data-autosubmit`, handled by `resources/js/page-actions.js`. The error page's "Go back"
    link is now a plain link.
  - Views use the new `@alpine()` instead of `@js()`, which the CSP build cannot run.
  - Expressions that build doesn't accept (`??`, `?.`, inline methods, `confirm`, `Math`) moved
    into small components in `resources/js/components/portal.js`: `loginForm`, `adForm`,
    `fareCard`, `queueManager`, `autoReload`, `$join` and `$peso`.
  - `npm run check:alpine` checks every view expression with the CSP build's own parser and runs
    in CI. Checked in the browser: sign-in and the TODA application map work, with no policy
    errors.

- **Backups are copied off the server (Phase 31.5).** With `BACKUP_COPY_DISK=backups_offsite` and
  the `BACKUP_S3_*` values, every nightly backup is also copied to an S3-compatible bucket on
  another machine (AWS, Backblaze, Wasabi, Spaces or MinIO), and old copies are pruned there too.
  The weekly restore check now restores from that copy, which proves it works. If the copy fails,
  the local backup is kept and an alert email goes out. Preflight now fails in production when
  backups stay only on the server, or when the last copy failed. `docs/DEPLOY.md` and both `.env`
  templates show the settings.

- **Load test fixed and ready for staging (Phase 31.4).** The peak-hour load test's fare-estimate
  request left out the GPS fields the app sends, so every estimate failed and the test could never
  pass its 1% error limit. Now it sends the same fields as booking. New
  `php artisan itrike:loadtest:cleanup` removes the test passengers and revokes their tokens.
  `itrike:loadtest:tokens` now makes nothing when one of its +63999 numbers belongs to a real
  account (0999 is a real network prefix); before, it would have made a token for that person's
  account. New `LoadPathQueryBudgetTest` caps the database queries of each request the load test
  makes, so a slow change is caught before a load test. `loadtest/README.md` says how to run it
  and keeps the results. Measured one request at a time on a local PC, nothing was slow (booking
  190 ms). The real run with k6 against staging is still to do.

- **Staging secrets (Phase 31.2).** New `deploy/env.staging.example` with staging's own keys,
  database, Redis databases and Reverb port, and a "Secrets" section in `docs/STAGING.md`: nothing
  is copied from production, so a leaked staging `.env` cannot open production. New
  `SMS_ALLOWED_NUMBERS`: when set, texts and sign-in codes only go to those numbers, so staging
  can never text a real passenger. Preflight now fails when other users on the server can read
  `.env`, and on staging when `SMS_ALLOWED_NUMBERS` is empty. `docs/DEPLOY.md` makes `.env`
  private on install.

- **Staging server setup (Phase 31.1).** New `docs/STAGING.md` says how to run a staging copy
  that is kept apart from production: its own folder, domain, database, Redis databases, Reverb
  port and workers. `deploy/make-site.sh` makes its Nginx, Supervisor and cron files from the
  production ones. A staging server (`APP_ENV=staging`) now gets production's rules: HTTPS links,
  the HTTPS-only header, alert emails, and preflight failures instead of warnings. Fixes to
  `docs/DEPLOY.md` found on the way:
  - Ubuntu 24.04 has PHP 8.3, not 8.2, and its MySQL is 8.0 (the tests use 8.4).
  - `php artisan` (run as you) and the site (run as `www-data`) can now both write logs and caches.
  - `deploy/env.production.example` was missing the `VITE_REVERB_*` values, so the portal's
    live map and trip pages would only ever have polled.

- **Fix: booking a ride no longer fails when the live-update server (Reverb) is down.** The
  booking was saved and offered to a driver, but the passenger got "Something went wrong", and
  trying again said they already had a ride in progress. Live updates were meant to fail quietly, but the way they were sent
  let the error slip past. All 12 places that send live updates (ride offers, queue changes, trip
  status, chat, SOS, safety alerts, driver location) now use `App\Support\SafeBroadcast`, which
  logs the error and carries on, so the apps fall back to polling. New test:
  `tests/Feature/BroadcastOutageTest.php`.

- **README: "How tests run"**: what GitHub checks on every push (PHPUnit, then code style and
  static analysis), how to run each one locally, and that `main` should only accept pull requests
  whose checks are green.

- **Static analysis with Larastan** (`phpstan.neon`, level 3): it reads the code and catches
  mistakes such as calling a method that doesn't exist or passing the wrong type, without running
  anything. The 679 problems it finds in today's code are listed in `phpstan-baseline.neon` and
  ignored, so the check passes now and only new problems fail it. Run
  `vendor/bin/phpstan analyse` locally. It also runs on GitHub, in the code style job.

- **Code style is checked on GitHub too**: a new "Code style (Pint)" job runs
  `vendor/bin/pint --test` and fails when a PHP file isn't formatted the project's way. Run
  `vendor/bin/pint` locally to fix it. Every file already passes, so the check starts green.

- **Tests run on GitHub for every push and pull request** (`.github/workflows/tests.yml`). The
  workflow starts MySQL 8.4 and Redis 7, builds the web assets, and runs `php artisan test`, so a
  change that breaks a test shows up red on GitHub instead of being found later by hand.

- **TODA areas are now enforced**: a TODA's franchise lets it pick up passengers only inside its
  own area, and dispatch now follows that. Before, a ride went to the nearest terminal of any TODA
  within 5 km, so near a border, or when a TODA had nobody waiting, another TODA's driver could
  pick up in its area.
  - The TODA whose drawn area holds the pickup serves the ride: its fares are quoted and only its
    drivers get the offer, even when another TODA's terminal is nearer. Drop-offs can be anywhere.
  - A pickup outside every TODA's area is refused with "No iPasada TODA picks up at this spot yet".
  - **Neighbouring TODAs can help** (off by default): when a TODA has no driver waiting, the other
    TODAs of the same town may take the ride. The TODA president switches it on in Fare setup →
    Your area, or an admin on the TODA's page. Useful at night.
  - Shared rides only pick up a passenger with a passing tricycle of that area's TODA, and booked
    ahead rides, retries after a driver declines, and the president's hotline bookings keep to the
    area too.
  - The TODAs page warns when two areas overlap or an open terminal sits outside its own TODA's
    area, since either stops rides from going to the right TODA.

## 2026-12-08

- **Dark mode, phase 7: wrap-up**: corrected an old note in the portal's theme code. The default has
  been System since phase 3; the note still said Light. Nothing changes on screen.

## 2026-12-05

- **Dark mode, phase 3: maps, charts, and System by default**: the portal now follows the computer's
  light or dark setting unless the user picks Light or Dark in the switch.
  - Maps go dark with the page. The map tiles are inverted in the browser, so no new tile server is
    needed and the security policy is unchanged. Zoom buttons, the credits line, popups and tooltips
    use the dark colors too.
  - The "When people book" heatmap uses the theme for its empty cells. Busy cells keep dark numbers so
    they stay readable on the strong amber.
  - Printing always uses light colors, even when the screen is dark.

- **Dark mode, phase 2: every portal page**: all 74 portal pages now follow the theme switch. These
  are the admin, TODA and town pages, plus the partials they include.
  - Headings, body text, table heads, dividers and panels use the role colors in place of fixed navy
    and slate. Tinted notices and chips get matching dark tints.
  - Active filter chips use a new `chip-on` style that stays visible on the dark background.
  - Light mode looks the same as before. Each role color has the slate value it replaced.
  - Left as they are: public pages, sign-in, error pages, and the printable monthly reports and ad
    report. They don't load the theme.
  - Maps and charts still draw light. That is phase 3. The default stays Light until then.

- **Dark mode, phase 1: colors and switch**: the portal now has a System / Light / Dark switch at the
  bottom of the sidebar, remembered on each computer.
  - New role colors (`bg-canvas`, `bg-surface`, `text-ink`, `text-muted`, `border-line`, ...) and tinted
    `tone-*` chips with light and dark values. They share names with the mobile apps.
  - The page shell, cards, buttons, form fields, tables, status badges, KPI tiles, empty states, notices
    and the live queue table follow the theme. Page-specific parts are converted in phase 2.
  - `public/theme-init.js` applies the saved choice before the page draws, so there is no white flash
    (a file, not inline code, so the security policy stays strict).
  - Light stays the default until every page is converted; then the default becomes System.

- **Nicer, more reliable SOS alert sound**: the SOS command center now plays a soft two-note bell
  chime instead of three harsh beeps.
  - The sound unlocks on the first click or key press. Browsers kept the old beep silent until
    then, so an alert could arrive without a sound.
  - New **Sound on/off** switch (remembered on this computer) and a **Test sound** button.
  - A notice appears while the browser is still holding sound back, asking for one click.

## 2026-12-04

- **Admins per town, across the portal**: an admin with towns assigned now sees only those towns
  on the rest of the portal too.
  - The command center, earnings, the service and monthly reports, ratings, live map and fare
    change requests count only their towns' TODAs, and their TODA pickers list only those.
    Picking another town's TODA in the address bar falls back to their own towns.
  - The support inbox shows their towns' tickets and those not tied to a TODA. Paper renewals,
    money adjustments and lost items show only their towns' drivers and TODAs.
  - Passengers, discount checks, fraud flags, promo codes, driver bonuses, ads and announcements
    stay shared, since they are not tied to one town.

- **Admins per town**: a super admin can now pick which towns an admin looks after, on the
  admin's account page. Leaving every town unticked keeps the admin on all towns, as before.
  - An admin with towns ticked only sees the towns, TODAs, terminals, TODA applications, drivers,
    rides, SOS alerts, fare ordinances, road restrictions and town view of those towns.
  - Opening or changing a record from another town is refused, and so is adding a fare ordinance,
    road restriction, TODA or terminal outside their towns. Only an admin on every town can add a
    town.
  - The accounts list shows each admin's towns, and every change is written to the audit trail.

- **More towns (Phase 28)**: iPasada can now run several towns on one system, each with its own
  TODAs, fares, ads and reports.
  - **Towns page:** a new Network → Towns page lists every town with a status (open, being set
    up, or paused), a hotline and support email. Towns already in use were added as open.
  - **Not open yet:** passengers can only book in open towns. In a town being set up or paused,
    the fare estimate and booking say so, and no driver is offered the ride.
  - **Settings per town:** each town can set its own commission rate and pabili and padala fees;
    if left blank, the system setting is used.
  - **Start from another town:** a new town can copy another town's settings and its fare
    ordinances in effect (marked to be replaced), and can take on its town-wide ads. Renaming a
    town updates its TODAs, ordinances, roads, LGU accounts and ads.
  - **Compare towns:** a side-by-side page for up to six towns this month: size, rides, fares and
    commission, rating, complaints, SOS alerts and fare compliance.
  - **Town pickers:** the LGU view, fare ordinances, road restrictions, ads and portal accounts now
    use the towns list, so a town being set up can get its ordinance and LGU account before it has
    any TODAs.

- **More languages and inclusion (Phase 27)**: passengers who need help on a ride can say so,
  and dispatch tries to send a driver who can give it.
  - **Help on rides:** a passenger can ask for room for a folded wheelchair, a hand for a senior,
    or space for a lot of baggage, on the account (as a default) and on each booking, booking
    ahead and regular ride. A wheelchair needs a tricycle to yourself (iRide only); a lot of
    baggage also marks the ride as having bags.
  - **Driver tags:** TODA presidents and admins tick what each driver can help with on the
    driver's conduct page. When a ride needs help, the offer goes to the first driver in line
    who has every matching tag; if no one does, it goes to the first in line as before.
  - **Shown to the driver:** offers and the trip now list the help asked for. TODAs can also add
    it when booking a ride for a walk-in or caller, and admins see it on the ride page.
  - **Languages and text size:** the apps can now save Cebuano and Ilocano as well as English
    and Filipino, a text size (normal, large, extra large) for passengers and drivers, and a
    simple mode for passengers.

- **Complaints with deadlines (Phase 26)**: every request to support now has someone who owns it
  and a time it must be resolved by, so nothing sits unanswered.
  - **Owner and deadline:** a problem with a TODA ride goes to that TODA's president; safety,
    payment, lost items and account questions stay with iPasada support. Each gets a deadline
    (48 hours, 12 for safety; both are settings). The passenger's confirmation says who will
    reply and by when.
  - **Reminders and takeover:** a reminder goes out 6 hours before the deadline. If a TODA misses
    it, iPasada support takes the request over with 24 hours more. If iPasada misses it, the
    support lead gets one email alert. This runs every 15 minutes.
  - **Steps and rating:** each request keeps a list of steps (received, sent to a team, reply,
    passed on, resolved). The passenger sees the public ones and can rate how it was handled,
    once, after it is resolved (`POST /me/support-tickets/{id}/rating`).
  - **TODA complaints page:** presidents answer their requests at `/toda/complaints` or pass
    them to iPasada with a reason. They see only the passenger's first name, never the phone
    number, and never safety or payment requests.
  - **Support inbox:** admins see who has each request and its deadline, filter by late or by
    team, pass a request to the TODA or take it back, and see on-time rate, average time to
    resolve and the passengers' rating for the last 30 days.
  - **Driver reviews:** 3 complaints about one driver in 30 days (settings) open a review on the
    driver's conduct page. It changes nothing by itself and closes when a warning or suspension
    is given, or when someone records why no action is needed.

## 2026-12-03

- **LGU dashboard (Phase 25)**: the town gets its own read-only view of every TODA in it, and
  the town's rules now reach the app.
  - **LGU accounts:** a new `LGU` role, tied to one town (`users.lgu_municipality`). Only a super
    admin creates them. They sign in to the portal like anyone else and land on `/town`. They
    can only read; every admin and TODA page is closed to them. Admins can open the same pages
    and pick a town.
  - **Town pages:** an overview of each TODA (drivers, rides this month, rating, open complaints,
    SOS, expired papers, accreditation, fares); a franchise registry of every member's tricycle,
    plate, MTOP and the license, NBI and MTOP expiry dates, with filters and a CSV download; SOS
    alerts and complaints without passenger names or messages; and a monthly report for the
    Sangguniang Bayan (print or PDF, plus CSV).
  - **Fare ordinance:** admins record each town's ordinance (`/admin/ordinances`). The newest one
    in effect is the ceiling: a TODA fare request above it, or a peak window above its limit, is
    refused, and an admin can't approve one either. Fares set before the ordinance are flagged on
    the town and admin pages rather than changed.
  - **Road restrictions:** admins draw roads or areas where tricycles may not stop
    (`/admin/restrictions`), optionally with a start and end for closures. A fare estimate or
    booking with the pickup or drop-off inside one is refused (`ROAD_RESTRICTED`, 422) with the
    road's name and reason. The town sees them on a map.

- **Pabili and padala (Phase 24)**: passengers can send a parcel or ask a driver to buy
  something, using the same terminal queue, dispatch, commission and wallet as a solo ride.
  - **Booking:** `POST /passenger/bookings` takes an `errand` (`kind` PABILI or PADALA, `items`;
    `budget` for pabili; `recipient_name` and `recipient_phone` for padala). An errand is always
    an iRide. The fare is the ride fare plus an errand fee (₱25 pabili, ₱15 padala), and
    commission works as for any ride. For pabili the pickup is the store and the passenger's
    location check is done at the drop-off (home). Pabili is cash only, with a budget up to ₱1,000:
    the driver pays the store and is paid back at delivery. The fare estimate returns the fees and
    the budget limit, and takes `errand_kind`.
  - **Proof:** nobody boards, so there is no PIN. The driver sends a photo at pickup
    (`POST /driver/bookings/{id}/errand-pickup`, with the receipt total for pabili, refused if
    over the budget) and another at delivery (the drop-off now needs a `photo` for errands; it
    returns `amount_due`, the fare plus the items). Photos are kept in the private vault and
    shown through 30-minute links.
  - Offers, the driver's trip and the passenger's booking now carry the errand. The passenger gets
    a notification when the items are bought or the parcel is picked up.
  - **Portal:** the rides log can filter Pabili and Padala, and a ride's page shows the errand,
    the receipt total, what the passenger paid and both photos.
  - Settings in Configuration: `ERRAND_FEE_PABILI`, `ERRAND_FEE_PADALA`, `ERRAND_MAX_BUDGET`.
  - Why: medicine, groceries and forgotten items are a daily need in town, and they keep drivers
    earning between rides.

- **Passenger rewards and referrals (Phase 23)**:
  - **Points:** each completed ride booked in the app earns 10 points; every 100 points take
    ₱10 off a fare. Walk-in, hotline and text bookings earn nothing (they share one account).
  - **Promo codes:** portal → **Promos and rewards** (`/admin/promos`) makes codes for ₱ off or
    % off up to a cap, with an optional minimum fare, one TODA, first-ride-only, a limit on how
    many people, and how many days a code is good for after it is added. Passengers add a code
    once (`POST /passenger/rewards/promo`) and it becomes a voucher. The page also shows this
    month's discounts, points and referrals. Finance and Marketing staff can open it.
  - **Referrals:** every passenger has an invite code. A new passenger adds a friend's code in
    their first 14 days, before their first ride (`POST /passenger/rewards/referral`); after that
    first completed ride both get ₱10 off one ride (60 days to use it). An inviter earns at most
    10 rewards a month; past that, only the friend gets one.
  - **Using them:** one reward per ride, chosen when booking (`use_points` or `voucher_id` on
    `POST /passenger/bookings`). The fare and payment are after the reward. A cancelled or missed
    ride gives the points or voucher back. When the ride is completed, iPasada pays the discount
    into the driver's wallet (new wallet transaction type `REWARD_CREDIT`), commission is on the
    full fare, and the driver's earnings count the full fare, so drivers never lose the discount.
  - `GET /passenger/rewards` returns points (with history), usable vouchers and the invite code.
    The amounts are settings in Configuration (`REWARD_POINTS_PER_RIDE`,
    `REWARD_POINTS_PER_BLOCK`, `REWARD_BLOCK_PESOS`, `REFERRAL_REWARD_PESOS`,
    `REFERRAL_MONTHLY_CAP`); 0 turns points or referral rewards off.
  - Why: a reason to keep booking in the app and to invite friends, and a way to run town
    promos (fiesta, school opening) without drivers paying for them.

## 2026-12-02

- **Driver earnings and incentives (Phase 22)**:
  - **Portal → Driver bonuses** (`/admin/incentives` and `/toda/incentives`): set a **goal**
    (a bonus for N passengers in a day or a Monday–Sunday week), a **streak** (N passengers a
    day for several days in a row) or a **boost** (extra per passenger, on certain days and
    hours, or "switch on now for 3 hours" for a rainy afternoon). Admins set iPasada bonuses for
    every TODA or one TODA; these are paid into the driver's wallet the moment they are earned
    (new wallet transaction type `INCENTIVE`). A TODA president sets bonuses for their own
    drivers that the TODA pays in cash, and marks each one paid on the same page (the menu shows
    how many are unpaid). Limits: ₱50 per passenger for a boost, ₱2,000 for a goal or streak.
    Finance staff can open the page.
  - Bonuses are checked each time a driver drops off a passenger, each earned once per day,
    week or streak (`incentive_awards`, unique per period). Drivers get a push for goals and
    streaks. `GET /api/v1/driver/incentives` returns progress ("3 more passengers"), boosts on
    now and recent bonuses; the drop-off response now includes `bonus`.
  - **Earnings** now include bonuses (`bonus` per day; kept = fares − commission + bonuses).
    New `GET /driver/earnings/year` gives month-by-month totals, and
    `POST /driver/earnings/year/link` returns a 30-minute signed link to a printable summary
    page (print or save as PDF) and a CSV, for BIR or a loan application.
  - **Tricycle care**: maintenance reminders (oil change, brakes, tires, LTO registration, and
    the driver's own) due by date and/or by distance, and a fuel log with this month's spend and
    km per litre (`/driver/vehicle-care`, `/driver/fuel-logs`). A daily 7:00 AM job pushes a
    reminder three days (or 100 km) before each is due, once per due date.
  - Why: drivers see what they earn and what to aim for, TODAs can reward their own members,
    and the yearly summary and upkeep records help with loans and keeping the tricycle running.

- **Booking without a smartphone (Phase 21)**:
  - **TODA portal → Book a ride** (`/toda/book`): the TODA president books a tricycle for
    someone standing at the terminal ("At the terminal") or who called the TODA hotline
    ("Phoned in", with the pickup pinned on the map). The drop-off is pinned or picked from the
    TODA's landmarks, and a fare preview shows before booking. The ride goes to the terminal
    line like any iRide, paid in cash. The page lists today's assisted bookings, refreshing
    every 10 seconds, with the boarding PIN to read back, and pending ones can be cancelled.
  - **Rider's name and phone on the booking:** bookings now record their channel (APP,
    WALK_IN, HOTLINE, SMS), who booked them, and the rider's name and mobile number. With a
    number, the rider gets a text with the driver's name, plate and boarding PIN when a driver
    accepts, or a note if the ride is cancelled. The driver sees the rider's name and a
    `channel`, and in-app chat is refused for these rides.
  - **Book by text:** `POST /api/v1/sms/inbound` takes texts like "SAKAY BAY1 City Hall"
    (terminal code, then destination; a landmark name gives the exact fare), "CANCEL", and
    replies with how to book. Limits: one active ride and 6 texts an hour per number.
    - It stays switched off until `SMS_INBOUND_SECRET` is set and the SMS provider forwards
      texts from an iPasada number or shortcode.
    - TODA presidents set each terminal's text code on the Book a ride page.
  - **Walk-in account:** these rides are booked on one placeholder passenger account per
    TODA, which never signs in, so walk-ins need no account of their own.
  - **Privacy:** a new retention setting, "Walk-in and text riders' contacts" (30 days by
    default), clears those names and numbers; the ride records stay.

- **Book ahead and regular rides (Phase 20)**:
  - **Booking ahead:** passengers book an iRide 30 minutes to 7 days ahead
    (`POST /api/v1/passenger/scheduled-rides`). Repeat rules
    (`POST /api/v1/passenger/recurring-rides`, for example weekdays at 6:30) book the next 2
    days by themselves. Both are for identity-verified passengers, paid in cash, and limited to 10
    upcoming rides.
  - **Accepting ahead:** drivers of the pickup's TODA see open booked rides for the next 2 days
    and may accept one (`/api/v1/driver/scheduled-rides`). They cannot hold two rides less than
    45 minutes apart, and the passenger is told who will come. "Can't make it" puts the ride back.
  - **Every minute** (`scheduled-rides`):
    - a reminder goes out 30 minutes before;
    - 10 minutes before, the ride becomes a normal booking: straight to the accepted driver
      (ACCEPTED, with a trip) if they are free, otherwise offered to the nearest terminal line;
    - if no driver is free by 10 minutes after pickup, the ride is marked missed and the passenger
      is told to book now.
  - Bookings made this way carry `scheduled_ride_id`. Erasing an account cancels its booked rides
    and deletes its repeats.
- **Safer rides (Phase 19)**:
  - **Ride check:**
    - When the route watchdog sees a trip stop for over 7 minutes away from a stop, or go more
      than 500 m off its route, everyone on it gets "Is everything OK?" by push and in the app.
    - `POST /api/v1/ride-checks/{id}/answer` takes OK or HELP. HELP raises an SOS at once, and
      the check closes once every passenger on board says OK.
    - If no passenger answers within 3 minutes, a new "No answer" panel on the SOS command center
      shows the driver, the passengers, their numbers and where it happened, with "Mark checked".
  - **Trip chat:** `GET` and `POST /api/v1/bookings/{id}/messages` between a passenger and their
    driver while the ride is on, and for 30 minutes after drop-off. It is pushed over Reverb, so
    no phone numbers are shared. Chat pushes do not fill the notifications inbox. Messages are
    removed after 30 days (new Privacy setting "Ride chat") and when an account is erased.
  - **Auto-share:** a new passenger preference, `auto_share_trips`, texts the emergency contacts
    a live tracking link when each ride starts, once per ride.
  - **Mid-shift selfie check:**
    - 3 to 4 hours after joining a terminal line, at a random time, a waiting driver is asked for
      a new selfie and has 10 minutes to send it (`POST /api/v1/driver/queue/selfie-check`).
    - It is compared with the verified license photo, like the pre-shift selfie.
    - Missing it takes the driver out of line. It is never asked during an offer or a trip.
  - Masked phone calls need an outside calling provider. The chat covers pickup coordination
    until one is chosen.
- **The driver is told when a passenger cancels during an offer:** a new `DispatchOfferWithdrawn`
  event on the driver's private channel, so the rider app closes the offer at once.
- **Content Security Policy for the portal**:
  - **Fonts and icons are served by the portal itself.** Geist and Phosphor (regular, fill and
    bold) are now npm packages bundled into the CSS, so nothing is loaded from Google Fonts or
    unpkg.
  - **What the policy allows:** scripts, styles and fonts only from the portal, and map tiles
    only from OpenStreetMap. Live updates may connect only to Reverb. Forms may post only to the
    portal.
  - **What it blocks:** plugins (`object-src 'none'`) and framing by other sites.
  - **Two allowances remain:** Alpine.js expressions (`unsafe-eval`) and inline `onclick` and
    `onchange` attributes.
  - **`CSP_MODE`:** `enforce` (the default), `report` (browsers only report what would be
    blocked) or `off`.
  - **Checked in headless Chrome:** the sign-in page and the TODA application page with its map
    load with no blocked resources.

## 2026-12-01

- **Daily limit on wrong passwords per phone number:** 30 a day, from any IP, for both the portal
  and the apps. The existing limit was 5 per 5 minutes per phone and IP, so someone with many IPs
  could keep guessing. In the apps, signing in with a texted code still works, so the owner is not
  locked out by someone else's guessing. In the portal, the message says to ask a super admin.
- **Passengers can cancel a booking still looking for a driver**
  (`POST /api/v1/passenger/bookings/{id}/cancel`).
  - It is free: nothing is charged and pending payments are voided.
  - The driver who had the offer goes back to the same place in line, since it was not their
    fault.
  - If the driver accepted at the same moment, whichever came first wins, and the other gets a
    clear answer: `409 BOOKING_ALREADY_TAKEN` for the passenger, "no longer available" for the
    driver.
  - The 15-minute sweep also frees a driver left on hold by a cancel when the line was busy.
  - Before this, a booking made by mistake only ended once every driver in line had passed.
- **Quality and safety pass (Phase 18)**:
  - **Security review:** `docs/SECURITY_REVIEW.md` lists what was checked and what is still
    recommended (a Content Security Policy, a daily per-phone login limit, a passenger "cancel
    booking" action, and an outside test before launch).
  - **App sign-ins now expire after 90 days** (`SANCTUM_EXPIRATION`). Before this, a token on a
    lost phone worked forever. Expired tokens are deleted nightly.
  - **End-to-end test** (`MainJourneyTest`): sign up, book, driver accepts, PIN pickup, SOS,
    drop-off, complete and rate, all through the API in one run.
  - **Load test:** `loadtest/peak-hour.js` (k6) simulates a morning rush of 150 passengers on a
    staging copy. `php artisan itrike:loadtest:tokens` makes the test passengers and refuses to
    run in production.
  - **Contrast:** grey hint text in the portal is darker, to meet the 4.5:1 minimum.
- **TODA president tools (Phase 17)**:
  - **Monthly summary** (My TODA → Monthly summary; admins: Money → TODA monthly summary, any TODA):
    a print-ready page you can print or save as PDF for TODA meetings and the LGU. It covers:
    - passengers carried, fares, discounts and iPasada's commission;
    - missed pickups and cancellations, and the busiest day and hour;
    - service quality: average rating, low ratings, complaints, lost items (and how many were
      returned), SOS alerts, and warnings and suspensions issued;
    - every member driver's passengers, fares, days and hours online, and rating.
    - Passengers are never named. Viewing it is logged.
  - **On duty now** (My TODA → On duty now): drivers in a terminal line, with a ride offer, or on
    a trip, with body number, terminal and phone. It updates every 30 seconds and flags drivers
    whose app has had no signal for 5 minutes or more. A "Message all drivers" button opens
    Announcements, which already sends a banner and a push to every driver in the TODA.
- **Rider app catch-up, backend (Phase 16)**:
  - `GET /api/v1/driver/lost-items` lists items left in the driver's tricycle, with status, note
    and whether the driver reported it. The passenger is never named.
  - `GET` and `PATCH /api/v1/driver/preferences` read and save the rider app's language (English
    or Filipino).
- **Passenger app catch-up, backend (Phase 15)**:
  - **Notifications inbox:** every push (refunds, lost items, discount checks, support replies,
    wallet changes) is now also saved for the person, even when the push could not be delivered.
    `GET /api/v1/me/notifications` gives the last 30 days with an unread count, and
    `POST /api/v1/me/notifications/read` marks them read. It works for passengers and drivers.
    Entries are deleted after 90 days by the retention cleanup (new Privacy setting
    "Notifications inbox"), and when an account is erased.
  - **Lost items:** `GET /api/v1/me/lost-items` gives the passenger's reports with status and note.
  - **Refunds:** ride history and the passenger's data export now include `refund` (amount and
    date) for rides whose fare was refunded.
- **Ad analytics (Phase 14)**: how each ad is doing, from what passengers' phones report.
  - **Campaign page, new Results section:**
    - views, passengers reached, taps, tap rate and hides;
    - views per day, and splits by spot in the app and by TODA/town;
    - today's numbers, including how many passengers hit the daily limit.
  - **New Advertising → Ad results page:** all live campaigns for the last 7 days, the best and
    lowest tap rates (100+ views), and campaigns ending within a week.
  - **Advertiser report:** a print-ready page (print it, or save it as PDF from the browser) and a
    CSV download. Both hold totals only, never passenger names, numbers or locations. Downloads
    are logged.
  - **Fraud guard:**
    - repeated taps from one phone within 10 minutes, redraws within 20 seconds, and views past
      the daily limit are kept but not counted;
    - days with far more taps than usual are flagged on the campaign page.
  - **How the numbers are kept:**
    - counts are rolled up every hour into daily totals (`itrike:ads:rollup`, also an "Update
      now" button). The last three days are rebuilt because phones may send late.
    - raw events are deleted after 90 days by the retention cleanup (new Privacy setting "Ad
      views and taps"); the daily totals stay.
  - **Privacy Policy:** `php artisan itrike:ads:privacy-draft` drafts version 1.2 with a new
    "Ads in the app" section, for an admin to review and publish in Terms and privacy. Nothing is
    published automatically.
- **Ad serving for the passenger app (Phase 13)**:
  - `GET /api/v1/ads?placement=...` returns the one ad for that spot, or none. The ad must be:
    - approved and inside its dates and hours,
    - from an advertiser that is on, with an image,
    - for this spot and this passenger's area (TODA or town from the location sent),
    - not hidden today by the passenger, and under its daily cap.
  - Higher priority wins. Among equal ads, the one the passenger saw least today wins.
  - Passengers with promos off get ads only on the Ride tab.
  - `POST /api/v1/ads/events` takes batches of up to 50 views, taps and hides into a new
    `ad_events` table:
    - a resent event is not counted twice,
    - events older than 48 hours, or for a spot the ad is not in, are dropped.
  - Erasing an account keeps its ad counts without the person, for advertiser reports.
- **Ad management (Phase 12)**: admins can now manage ads from outside businesses for the
  passenger app. Ads are kept apart from announcements.
  - **Advertisers:** business name, contact person, phone, email and notes. Turning an advertiser
    off stops all its ads.
  - **Ad campaigns:** headline, short text, an image (JPG/PNG/WebP, up to 1 MB, at least 600 x 300)
    and a "Learn more" link (https only, no link shorteners) or a "Call now" number. Each campaign
    also sets the spots in the app, all passengers or chosen TODAs/towns, dates and optional
    hours, a cap per passenger per day and a priority. A live preview shows how it will look.
  - **Approval:** a campaign goes from draft to waiting to approved. Another admin has to approve or
    reject it (with a reason) against a written ad policy, which bans gambling, political ads,
    misleading claims and similar. Changing an approved ad sends it back for approval, so nothing
    unreviewed reaches passengers. Live ads can be paused, resumed or ended. Ads that were ever
    live are kept for reports, not deleted.
  - **New "Marketing" staff role** that sees only the advertising pages.
  - Every step is in the audit trail and on the campaign's history. The passenger app part comes
    in Phase 13.
- **Go-live setup (Phase 11)**: nightly backups and everything needed to run on a server.
  - **Backups:** `php artisan itrike:backup` (2 AM daily) saves the database as gzipped SQL,
    written in PHP so it needs no mysqldump and keeps map columns exactly, plus the document vault
    as a zip. It keeps 14 days.
  - **Restore check:** `itrike:backup:check` (Sundays) restores the newest backup into a scratch
    database and compares it with the live one. Its first run caught that generated columns could
    not be restored; they are now left out of the dump and rebuilt by MySQL. A byte-for-byte check
    on local data matched every table.
  - **Go-live checklist:** `itrike:preflight` lists what production needs, each with the fix. The
    same list and the backups are shown on System health.
  - **Uptime check:** `/health/ping` answers 503 when the database, Redis or the scheduler is down,
    for an outside uptime monitor.
  - **Alert emails:** with `ALERT_EMAIL` set, unhandled errors are emailed (once per hour per
    error), and `itrike:health-alerts` (every 15 minutes) emails about stale backups, failed jobs,
    low SMS credits and breach notices that are due.
  - **HTTPS and security:** HTTPS links when `APP_URL` is https, `TRUSTED_PROXIES`, and security
    headers on every response (no framing, no sniffing, HSTS over HTTPS in production).
  - **New `deploy/` folder:** Supervisor (queue workers and Reverb), cron, an Nginx site with
    Certbot, a production `.env` template and `deploy.sh`.
  - **New `docs/DEPLOY.md`:** a step-by-step server guide.
- **System health and content editor (Phase 10)**: a new System health page (System; general
  and super admins) shows whether scheduled tasks are running (a heartbeat every minute), the
  background job queue with stuck and failed jobs (retry or remove), texts that did not go out
  (now recorded, with the number masked), payment webhooks the server turned away (bad signature,
  unknown payment, provider not set up) and the SMS credits left at Semaphore. Two editors under
  System: Help center questions for the passenger app, the Rider app or both, and the Terms of
  Service and Privacy Policy as versions (write a draft, then publish it after typing the version
  number). Publishing with "ask everyone to accept it again" makes both apps ask signed-in users to
  agree before they go on; new sign-ups now record the published version. New public endpoints
  /content/faqs and /content/legal/{terms|privacy}, and /me/consents/pending and /accept for the
  apps. ContentSeeder starts both from the text the apps ship with (run it on existing installs).
- **Privacy compliance, RA 10173 (Phase 9)**: a new Privacy page (Compliance; also open to the
  Compliance staff role) has three parts. Data requests: record a person's request for a copy of
  their data, a correction, erasure or an objection, with a 30-day due date; a copy request
  downloads the passenger's data as a file, and an erasure request can erase the passenger account
  from the portal (same steps as deleting from the app, now shared in one place) after typing
  ERASE. Breach record: log each personal data breach; when serious harm is likely the page shows
  the 72-hour deadline to notify the National Privacy Commission and the people affected until the
  notice dates are filled in. Retention: how many days to keep trip GPS points (180), closed help
  requests and lost items (730) and audit-log entries (1,825), with a minimum for each, 0 to keep
  forever, and a preview of what tonight's 3 AM cleanup would remove. Decision recorded:
  erasing an account does not edit past audit-log entries; they leave with the audit trail's
  retention period. Run SystemConfigurationSeeder to list the retention settings in
  Configuration; the defaults apply without it.
- **Admin security and roles (Phase 8)**: portal sign-in now has two steps. After the password,
  the portal texts a 6-digit code to the account's phone, and nobody is signed in until it is
  entered (the code lasts 5 minutes, the step 10). Code requests are limited per phone number, not
  per connection, so staff sharing an office connection are not blocked. People already signed in
  stay signed in. Admins can now have a staff role: Support agent (support inbox, lost and found,
  passengers, rides, ratings, SOS, live map, announcements), Finance (earnings, reports, fare
  changes, adjustments and refunds, rides, passengers) or Compliance (driver approvals and
  discipline, renewals, discounts, fraud flags, blacklist, TODAs, terminals, audit trail). Each
  sees only its pages, in the menu and on the server. Admins without a staff role keep every page.
  Only a super admin sets staff roles, and only a super admin can now edit another admin's account.
- **Safety and fraud (Phase 7)**: a new admin page, Fraud flags (Compliance), lists signals found
  by a scan that runs every 15 minutes: one phone used by 3 or more accounts or by both a driver
  and a passenger, a driver and passenger who finished 5 or more rides together in 7 days, a
  driver's app caught faking GPS 3 or more times in 7 days, and a passenger with 3 or more
  high-risk bookings in 7 days. Each flag explains itself and links to the people involved; an
  admin records "acted on it" or dismisses it with a note. A reviewed flag only comes back when the
  activity grows, and the earlier note stays with it. A second new page, Lost and found (admins
  under Overview, presidents under My TODA), tracks "left something" help requests: the request
  becomes an item tied to the ride, its driver and its TODA, the driver is asked to check the
  tricycle, and the admin or that TODA's president marks it found, returned or not found. The
  passenger is told at each step and the help request closes with it. When a driver reports a
  found item for a ride, the passenger is told right away. Requests sent before this change are
  not converted.
- **Money controls (Phase 6)**: fare changes now need an admin. When a TODA president saves new
  fare rules or adds a peak-hour window, it goes to a new admin page, Fare changes (Money), and
  passengers keep paying the old fares until an admin approves; a rejection carries a reason. The
  president sees what is waiting (and can withdraw it) and a fare history on the Fare setup page.
  Removing a peak window stays immediate because it only lowers fares. A second new page,
  Adjustments and refunds, lets admins add or take money from a driver's wallet with a reason
  (the driver gets a notification, and the wallet locks or unlocks by its balance). A ride's page
  now has a Refund box that marks a paid fare refunded and tells the passenger; the money itself
  is sent back outside the system until a payment gateway is added, so a reference is kept.
  Adjustments and refunds of ₱500 or more wait for a second admin, never the one who asked. The
  limit is the new MONEY_APPROVAL_THRESHOLD setting (run SystemConfigurationSeeder to list it in
  Configuration; ₱500 is used when it is missing).
- **Demand and service reports (Phase 5)**: a new portal page, Demand and service (Money for admins,
  My TODA for presidents), shows when people book (a day-by-hour grid), the 12 busiest pickup spots
  on a map, each TODA's completion rate, cancellations, missed pickups and average waits for the
  driver, boarding and the ride itself, and each driver's hours online, trips, passengers and share
  of online time spent on trips. Both tables download as CSV for LGU reporting. Driver online time
  is now counted minute by minute from trip GPS and queue check-ins (new `driver_activity_days`
  table), so hours online only cover the time since this release; the page says so. Admins filter
  by date range and TODA; presidents see only their own TODA.
- **Live operations map (Phase 4)**: a new portal page, Live map (Overview for admins, My TODA for
  presidents), shows on one map the drivers whose app sent GPS in the last 10 minutes (blue on a
  trip, amber in a queue, green online), active trips with their pickups and drop-offs and a dashed
  line from the driver to the next stop, every terminal with its geofence and queue count, and open
  SOS alerts. It refreshes every 10 seconds; admins filter by TODA and presidents see only theirs.
  Totals sit on top (drivers online, on a trip, in a queue, active trips, open SOS), with a side list
  of open SOS alerts and terminal queues that flies the map to each. Popups link to the ride and to
  the driver's conduct record. Names and addresses in map popups and tooltips are now escaped
  (including the existing terminal and SOS tooltips), so user-typed text can't inject HTML.
- **Announcements (Phase 3)**: a new portal page, Announcements (Overview for admins, My TODA for
  presidents), publishes banners to the apps. Admins write to everyone, all drivers, one TODA's
  drivers or all passengers, and can send promos, which only reach passengers who turned promos on
  (`users.notify_promos`); a TODA president writes only to their own drivers. Each has an optional
  start and end time (Philippine time) and an optional push notification, sent once when it starts
  by a job that runs every minute (no queue worker needed). The list shows live, scheduled and ended
  announcements, how many people each reaches, and how many phones got the push; "End now" takes a
  banner down. The apps read them with `GET /announcements` and hide one with
  `POST /announcements/{id}/dismiss`. Run `php artisan migrate`.
- **Driver discipline record (Phase 2)**: each driver has a conduct page in the portal (Admin:
  driver page → Conduct record, or a driver's name on Ratings; TODA presidents: Driver ratings →
  driver name). It shows one timeline of warnings and suspensions, 1–2 star ratings, support requests
  about the driver's trips and SOS alerts on them, with links to each ride, and an "Act on this" link
  that ties a new action to that ride. Admins give warnings and suspensions of 1 to 90 days (with a
  reason the driver sees), end a suspension early or withdraw a warning; TODA presidents can give
  warnings to their own drivers only. A suspension takes the driver out of every queue and ends by
  itself (checked every 5 minutes). Conduct holds are tracked apart from expired-paper holds
  (`driver_profiles.conduct_hold`), so ending one never reactivates a driver the other still holds.
  Drivers read their notices with `GET /driver/conduct` and mark them read; every action sends a
  push notification and is written to the audit trail. Run `php artisan migrate`.
- **Renewed papers (Phase 1)**: working drivers (approved, or on hold because a paper expired) send
  a renewed license, MTOP franchise or NBI clearance with `POST /driver/renewals` (photo or PDF in the
  private vault, plus the new expiry date) and see its status with `GET /driver/renewals`. Admins
  check them on the new portal page **Renewals to check** (Compliance, with a waiting count): the
  file opens through a 5-minute link; Approve sets the new expiry (on the driver profile for a
  license, on the tricycle for an MTOP) and, if the nightly check had put the driver on hold and
  nothing else has expired, makes them active again; Reject keeps the reason for the driver. Either
  way the driver gets a push notification. A new daily job (08:00) reminds drivers 30 and 7 days
  before a paper expires. Fixed a loophole: the nightly expiry check counted any newly uploaded copy,
  checked or not, so an unchecked upload could clear an expiry; now an unchecked renewal doesn't
  count, and working drivers can no longer upload through the onboarding endpoint. Holds the
  expiry check sets are marked (`driver_profiles.compliance_hold`) so a renewal never lifts a hold
  an admin set for another reason. Run `php artisan migrate`.
- **Navigation bar on the public website pages**: sign in, Register your TODA and the
  application status pages now share one top bar with the iPasada logo, "Register your TODA",
  "Check application status" and a Sign in button ("Go to portal" when already signed in). The
  current page is highlighted, and on phones the links fold into a menu button. It replaces the
  TODA pages' own small header, and the sign-in page no longer shows the logo twice. The live
  trip page keeps its full-screen map without the bar.

## 2026-11-30

- **Web portal portfolio and LinkedIn showcase kit**: added 36 desktop screenshots covering every
  public, Super Admin, and TODA President portal screen under `portfolio_assets/web/` along with
  `PORTFOLIO_AND_LINKEDIN_SUMMARY_web.md` (screenshot gallery, two LinkedIn post variants,
  architecture diagram, and engineering case study).

## 2026-11-29

- **Driver ratings, earnings and support**: new `GET /driver/ratings` (average, 5-to-1 star
  breakdown and the latest 30 comments; passengers stay anonymous) and `GET /driver/earnings?days=7|30`
  (per Philippine day: passengers dropped off, fares, commission and what the driver kept). Both work
  for suspended drivers too. Support requests (`/me/support-tickets`) are now open to drivers, who can
  attach one of their own trips; the portal's Support inbox shows whether a request came from a
  passenger or a driver and links to the right account page.
- **Fixed a test that failed now and then**: the TODA application tests picked "the newest
  application", but two made in the same second tie, so the daily-cap test sometimes checked the
  wrong one. They now look it up by the mobile number just sent. The full suite passes again.
- **Rides log for TODA presidents** (My TODA → Rides): the same rides log and ride pages admins have,
  limited to rides their own TODA's drivers took. Presidents don't see passenger mobile numbers,
  booking risk scores, where a booking was made from, or support requests. Opening another TODA's
  ride is refused (the TODA scope check now treats a booking as belonging to its trip's TODA), and
  Driver ratings links to each rated ride.
- **Earnings report in the portal**: admins get Money → Earnings (every TODA, with a per-TODA
  table and a TODA filter) and TODA presidents get Operations → Earnings (their own TODA only). For
  a date range (this month by default, up to a year) it shows completed rides, fares, discounts
  given, iPasada's commission and wallet top-ups (by source), and a day-by-day table with what
  drivers kept (fares minus commission). "Download CSV" exports the daily rows; each download is
  written to the audit trail. Rides count on the day of drop-off; top-ups count under the driver's
  current TODA.
- **Ratings and feedback in the portal**: admins get People → Ratings and feedback, and TODA
  presidents get My TODA → Driver ratings (only rides of their own TODA, and no passenger names).
  It shows the average rating, number of ratings, share of low (1–2 star) ratings and comments for a
  date range (last 30 days by default), a driver table with the lowest average first, and every
  comment, newest first. A driver is flagged "Needs attention" when their average is below 3.5 with
  3 or more ratings, or after any 1-star rating. Filters: dates, TODA (admins), stars (or only low,
  or only with a comment) and driver name. Admins can open the ride behind each rating.
- **Senior, PWD and student fare discounts can now be checked**: the 20% discount only applied
  once a passenger's ID was marked checked, but there was no way to send or check an ID. Passengers
  now send a photo of their ID with `POST /me/discount` (stored encrypted in the private vault; only
  the last 4 characters of the ID number are kept; a senior must be 60 or older; a student ID needs
  a valid-until date) and see the result with `GET /me/discount`. Admins check them on the new
  portal page **Fare discount checks** (Compliance, with a waiting count): the ID photo opens through
  a 5-minute link written to the audit trail; Approve turns the discount on from the next booking,
  Reject sends the reason to the app; either sends a push notification. A discount now stops when
  the ID's valid-until date passes (`passenger_profiles.discount_expires_on`). Run `php artisan migrate`.
- **Rides log in the portal** (People → Rides log): every booking, filterable by date (last 7 days by
  default), TODA, status and ride type, with a search for passenger name or number, driver, plate or
  place. Totals at the top: rides, completed, missed pickups, cancelled and completed fares. Each
  ride opens to its route (with map links and the pickup note), fare, discount, payment, passenger
  and driver, tricycle, TODA, commission, who shared the ride, a timeline (booked, accepted,
  arrived, boarded, dropped off, completed), driver offers, the rating and comment, and any SOS
  alerts or support requests. The boarding PIN is never shown; opening a ride is written to the
  audit trail. Passenger pages and support requests now link to their rides.
- **Passengers page in the portal** (People → Passengers): admins can search passengers by name or
  mobile number (0917… or +63917… both work) and filter to suspended, unpaid penalty or verified.
  A passenger's page shows their account details, identity tier, discount, missed pickups, last 20
  rides (driver, plate, fare, rating, status), support requests, SOS alerts and emergency contacts.
  Admins can lift a suspension (which also resets the no-show strikes), suspend booking by hand, and
  mark a penalty as paid or waived; each needs a reason. Opening the page and every action are
  written to the audit trail. TODA presidents can't open it.
- **Support inbox and default payment method**: passengers can send support requests from the
  app (`POST /me/support-tickets`: problem with a ride, lost item, fare, safety, account, other;
  optionally about one of their own rides; at most 5 open at a time) and read replies
  (`GET /me/support-tickets`). Admins answer in the new portal page **Support inbox** (safety
  requests first, open count in the menu); a reply sends the passenger a push notification. Users
  also have a `default_payment_method` (Cash, GCash or Maya) in `preferences`. Support requests are
  included in the data export. Linking a GCash or Maya account still needs a payment gateway, so it
  isn't built. Run `php artisan migrate`.
- **App language and promo choice**: users now have a `locale` (`en` or `fil`) and `notify_promos`
  (off by default, as RA 10173 expects for marketing). `/auth/me` returns them under `preferences`,
  and `PATCH /me/preferences` changes them. Ride updates are always on. Nothing sends promos yet;
  whatever does later must check `notify_promos`. Run `php artisan migrate`.
- **Data privacy rights for passengers (RA 10173)**: `GET /me/consents` shows what the passenger
  agreed to, which version and when (no IP address). `GET /me/data-export` gives a JSON copy of their
  account, contacts, saved places, rides, ratings, consents, ID-check results and SOS alerts (not ID
  photos or GPS tracks). `DELETE /me` with the password erases the account: signs out everywhere,
  removes saved places, trusted phones and emergency contacts, blanks name, birthday, sex, email and
  address, frees the mobile number for a new sign-up, and soft-deletes the account. Rides, payments,
  SOS alerts and ID checks stay, without the person's details. Refused during an open ride or with an
  unpaid penalty or suspension. The erase is saved without copying the old details into the audit log.
- **Passenger ride history**: new `GET /passenger/bookings` lists the passenger's own rides, newest
  first, 20 a page: status, iRide/weRide, pickup and drop-off, fare, discount, their rating, and the
  driver's first name and plate. It never includes the boarding PIN or other passengers.
- **Passengers can see and edit their own details**: `GET /auth/me` now also returns a passenger's
  email, birthday, sex and home address, which were saved at sign-up but never sent back. New
  `PATCH /me/profile` updates name, birthday, sex, email and address; once a passenger is identity
  verified (Tier 2), name and birthday match the checked ID and are locked. Emergency contacts now
  return and accept a `relationship` (Mother, friend…), which was stored but hidden.
- **AI check of TODA application papers**: after a TODA applies, Claude (`claude-opus-5-5`, via the
  official `anthropic-ai/sdk`) looks over the accreditation, proof of presidency, ID and
  registration for signs of editing, the wrong kind of paper, unreadable scans, and details that
  don't match the form or each other. The admin sees a Low / Check these / High risk rating with
  findings per paper, in the list and on the review page. It cannot prove a paper is real and never
  approves or rejects; a failed check doesn't block review. Off until `ANTHROPIC_API_KEY` is set;
  tests never call the real API. The consent text now says papers get an automated AI check.
  **Kept cheap**: the automatic check goes through the Message Batches API at half price (collected
  every 5 minutes; "Run now" answers at full price and cancels the waiting batch); photos are
  shrunk to 1568 px; the member list and PDFs over 5 pages are not sent; effort defaults to
  `medium`; output is capped at 8,000 tokens; a finished check is never repeated; at most 30
  automatic checks a day (`DOCUMENT_CHECK_DAILY_LIMIT`); tokens used are saved per check. Prompt
  caching is left off on purpose: checks are hours apart, so cache writes would expire unread.
- **Stricter TODA application requirements**: applicants must now also upload proof they are the
  elected president (board resolution, list of officers or election minutes) and give the date
  their LGU accreditation expires (an expired one is refused). They can optionally add the
  association's DOLE, CDA or SEC registration and a member list with body and franchise numbers.
  The form opens with a "What you'll need" checklist. On approval the accreditation number and
  expiry are saved on the TODA; the TODAs list flags accreditations that expired or expire within
  30 days, and admins can update them when a TODA renews.
- **TODAs can apply to join, with admin approval**: a public "Register your TODA" form at
  `/toda-application` collects the TODA's details, member count, the area it serves (drawn on a
  map), the president's details and portal password, and two papers (accreditation and the
  president's ID, stored in the encrypted vault), with RA 10173 consent. Nothing goes live until an
  admin approves it under **Admin → TODA applications** (the menu shows how many are waiting). The
  admin checks the papers (5-minute links, logged), can adjust the name, code and area, then approves,
  which creates the TODA and the president's portal account together, or rejects with a reason.
  Applicants check progress with their reference number and mobile number at
  `/toda-application/status`. The portal sign-in page links to both.
- **Terms of Service consent is recorded too**: at sign-up the server now saves a
  `TERMS_OF_SERVICE` consent (version 1.0) next to the `PRIVACY_POLICY` one (version 1.1), each with
  IP and user agent. The app asks for both in separate boxes, so we can now prove which Terms
  version each user accepted.
- **Bookings no longer get stuck when the queue is busy** (`3a4c361`): if the terminal queue lock
  timed out while re-offering a ride, the booking stayed PENDING forever and blocked the passenger
  from booking again. Now the busy terminal is skipped and the booking is cancelled if no driver can
  be offered; the 10-second sweep later moves the skipped driver to the back of the line.
- **Saved places, recent drop-offs and a pickup note** (`b3eefb4`).
- **Sign-up details** (`0b55260`): name parts, stronger passwords, passenger details, new-phone code.
