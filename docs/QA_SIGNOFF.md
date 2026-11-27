# iTrike final QA and security sign-off

Checked on 2026-11-27 against the local stack (Laravel 12, MySQL 8.4, Redis, Reverb).
Every item has an automated test. Rerun them all with:

```
php artisan test tests/Feature/QaSignOffTest.php tests/Unit/CustomSoftDeleteTest.php tests/Feature/QueueConcurrencyTest.php tests/Feature/FareCalculatorTest.php tests/Feature/DriverLocationTest.php tests/Feature/DriverQueueApiTest.php tests/Feature/CheckDocumentExpiriesTest.php tests/Feature/PortalAccessTest.php tests/Feature/AdminDriverApprovalTest.php tests/Feature/PinVerificationTest.php tests/Feature/NoShowTest.php tests/Feature/SosTest.php tests/Feature/AuthTest.php tests/Feature/TodaVettingTest.php tests/Feature/RbacTest.php tests/Feature/PurgeTelemetryTest.php
```

| # | Item | What was checked | Tests | Result |
|---|---|---|---|---|
| 1 | Soft-delete | `$user->delete()` keeps the row with `is_delete = 1` and `deleted_at` set; `User::find()` and other normal queries no longer return it. Query-builder deletes are soft too. | `QaSignOffTest::test_qa1_*`, `CustomSoftDeleteTest` | PASS |
| 2 | Queue locking | 10 separate PHP processes join one terminal at the same moment against MySQL. Positions come out 1 to 10 with no duplicates or gaps. The same driver joining 4 times at once gets one slot. | `QueueConcurrencyTest` | PASS |
| 3 | Isolated fares | Two weRide passengers on one trip each pay for their own pickup-to-drop-off distance (₱13.50 and ₱18.00 gross), not the combined route. The verified student gets exactly 20% off (₱14.40). Unverified IDs pay full fare. | `FareCalculatorTest` | PASS |
| 4 | Mock-GPS block | `is_mock_gps = true` on a location ping and on a queue join returns 422 and is logged. Live check on the dev server: the ping returned 422 `MOCK_GPS`. | `DriverLocationTest`, `DriverQueueApiTest`, `NoShowTest` | PASS |
| 5 | Expiry guard | `itrike:check-expiries` with an expired LTO license removes the driver from every waiting queue (slot set to SUSPENDED) and blocks them from working. See the note below. | `CheckDocumentExpiriesTest` | PASS, with a note |
| 6 | Vault security | A direct GET on a vault file returns 403, including with a made-up signature. Files open only through a signed link that lasts 300 seconds, and each view is logged. Live check on the dev server: 403 for both. | `PortalAccessTest`, `AdminDriverApprovalTest` | PASS |
| 7 | Boarding PIN | A wrong, missing or malformed PIN is rejected and the trip stays DRIVER_ARRIVED. Only the exact PIN starts the ride. | `PinVerificationTest` | PASS |
| 8 | No-show restoration | After the 5-minute wait, a no-show charges the passenger ₱25 and puts the driver back at `queue_position = 1`. Everyone else moves down one. Before 5 minutes, or more than 50 m from the pickup, it is refused. | `NoShowTest` | PASS |
| 9 | SOS alarm | SOS from the passenger (or the driver) broadcasts a HIGH-priority alert on `private-command-center`, which the Command Center map listens to. Each emergency contact gets a text with the live tracking link. | `SosTest` | PASS |
| 10 | Device cap | Registering a third account on the same device ID returns 403 "This phone already has the maximum of 2 iTrike accounts." A deleted account stops counting. | `AuthTest` | PASS |
| 11 | TODA scoping | A TODA president's queue, vetting, wallet and dashboard pages, and the pending-drivers API, show only their own TODA. Another TODA's terminal returns 403. Another TODA's driver returns 404, so the president cannot even tell it exists. | `QaSignOffTest::test_qa11_*`, `PortalAccessTest`, `TodaVettingTest`, `RbacTest` | PASS |
| 12 | Telemetry purge | `itrike:purge-telemetry` permanently deletes location tracks older than 90 days, keeps tracks from trips that had an SOS, and runs daily. | `PurgeTelemetryTest` | PASS |

## Note on item 5

The checklist says an expired license sets the driver to SUSPENDED. The app uses a separate
status, EXPIRED, for an expired license, and keeps SUSPENDED for an expired MTOP or other
compliance document. Both statuses block the driver from the queue and from offers in the
same way, and the queue slot itself is set to SUSPENDED. EXPIRED tells the driver and the
admin that renewing the license fixes it. If the status must read SUSPENDED, it is one line
in `app/Console/Commands/CheckDocumentExpiries.php`.

## Not covered by these tests

- Running both apps on physical iOS and Android phones.
- Background location while the rider app is minimized (needs a development build or the release APK).
- The APK build workflow (needs the GitHub repository, the signing keystore and the secrets).
