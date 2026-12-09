# Outside security test (Phase 31.8)

A brief for the person outside the team who tries to break iPasada before launch, and the steps
to set them up. Findings go in `docs/SECURITY_REVIEW.md` under "Outside test findings".

## What iPasada is

A booking system for tricycle associations (TODAs) in Philippine towns: a web portal for
administrators, TODA presidents and town (LGU) officials, a passenger app and a driver app that
use a JSON API, and live updates over websockets. Each TODA may only operate in its own area, and
most people may only see their own town or TODA.

## Rules

- **Staging only:** `https://staging.portal.example.ph` and the staging APKs. Never production.
- **Time window:** agree dates in advance. Tell us before any heavy automated scanning.
- **No denial of service** and no attacks on the hosting provider, Semaphore, Firebase or
  OpenStreetMap.
- **Texts:** staging only texts the numbers in `SMS_ALLOWED_NUMBERS` (yours are added).
- **Report as you go** anything critical (for example reading another town's data); the rest at
  the end.

## Focus areas

1. **TODA scoping.** A TODA president must see and change only their own TODA: drivers, queue,
   bookings, fares, QR codes, wallet, complaints. Try other TODAs' record IDs in URLs and forms.
2. **Staff roles.** Admins with a staff role (Support, Finance, Compliance, Marketing) may only
   open their role's pages (`App\Support\StaffAccess`). Try pages and form posts outside the role.
3. **Admins per town.** An admin assigned to some towns must not see or change records of other
   towns (`App\Support\TownScope`, `EnsureStaffArea`), including through search, exports, reports
   and the live map.
4. **Webhooks.** `POST /api/v1/payments/webhook/{provider}` (GCash, Maya),
   `POST /api/v1/webhooks/github-release` and `POST /api/v1/sms/inbound` must refuse unsigned,
   wrongly signed or replayed requests.
5. **Booking API.** As a passenger: book for someone else, book outside a TODA's area, fake GPS,
   change fares, act on other passengers' bookings, skip the idempotency key, flood the API. As a
   driver: accept rides not offered to you, act on other drivers' trips, change your location
   history.
6. **The usual:** sign-in and codes (brute force, account takeover), sessions, file uploads
   (driver papers, IDs), cross-site scripting in names and addresses, and the public trip link
   (`/track/{token}`).

## Accounts to make for the tester

A super admin makes these on staging. Use two towns (A and B), each with at least one TODA, so
every scoping test has a "not mine" side.

| Account | How |
|---|---|
| Admin for town A only | Portal: System > Portal accounts > new admin, towns: A |
| Admin with each staff role (4) | Same, one per staff role |
| TODA president of a TODA in town A, and of one in town B | Portal accounts > new TODA president, then attach on the TODA's edit page |
| LGU official for town A, and for town B | Portal accounts > new LGU account, town A / B |
| Driver in each TODA | Staging rider app, then approve in the portal |
| Two passengers | Staging passenger app |

Give each its own password, sent separately from this brief. Add the tester's phone numbers to
`SMS_ALLOWED_NUMBERS`. For the webhooks, give them the endpoint list only, not the secrets: a
webhook that accepts a request without the secret is the finding.

## Afterwards

1. Record each finding in `docs/SECURITY_REVIEW.md` ("Outside test findings"): what, how bad,
   fixed in which commit, and a test that would catch it again.
2. Fix them on a branch, deploy to staging, and ask the tester to check the fixes.
3. Disable the tester's accounts and remove their numbers from `SMS_ALLOWED_NUMBERS`.
4. Rotate any staging secret the tester saw.
