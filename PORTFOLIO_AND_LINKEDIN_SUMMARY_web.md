# iPasada (iTrike) — Web Portal Portfolio & LinkedIn Showcase Kit

> **Category:** Web Application (Laravel 12 API + Multi-Tenant Admin & TODA Operations Portal + Public Live Trip Tracker)
> **Repository:** `itrike-backend`
> **Captured Viewport:** 1440 × 900 Desktop (36 full-module screenshots)

---

## 1. Screenshot Gallery

### A. Public & Authentication Modules

| # | Module | Preview |
|---|---|---|
| 01 | **Portal Sign-In** — Role-gated authentication exclusively for Super Admins, Platform Admins, and TODA Presidents (driver and passenger logins are rejected at the portal boundary), with quick links to TODA registration and status lookup. | ![Portal Sign-In](./portfolio_assets/web/01_login.png) |
| 02 | **Public Shared-Trip Live Tracker** (`/track/{shareToken}`) — Zero-login, real-time trip monitoring page shared by passengers or drivers with family/emergency contacts, displaying trip status, route, and tricycle details. | ![Public Shared-Trip Live Tracker](./portfolio_assets/web/02_public_tracking.png) |
| 03 | **Public TODA Registration Form** (`/toda-application`) — Self-service onboarding form with a "What you'll need" checklist, interactive Leaflet service-area polygon drawing, president credentials, encrypted document uploads (LGU accreditation, proof of presidency, ID, DOLE/CDA/SEC registration), and RA 10173 consent. | ![Public TODA Registration Form](./portfolio_assets/web/03_public_toda_application.png) |
| 04 | **TODA Application Status Lookup** (`/toda-application/status`) — Public tracking portal allowing applicant TODA presidents to check review status using their reference number and registered mobile number (rate-limited). | ![TODA Application Status Lookup](./portfolio_assets/web/04_public_toda_status.png) |

### B. Super Admin & Platform Operations Portal

| # | Module | Preview |
|---|---|---|
| 05 | **Super Admin Command Center** (`/dashboard`) — Real-time platform KPIs, active queues, pending compliance counts, and live WebSocket-backed operations feed. | ![Super Admin Command Center](./portfolio_assets/web/05_admin_dashboard.png) |
| 06 | **TODAs Management** (`/admin/todas`) — Registry of accredited Tricycle Operators and Drivers' Associations with LGU accreditation expiry alerts (flagging expired or expiring-within-30-days accreditations). | ![TODAs Management](./portfolio_assets/web/06_admin_todas.png) |
| 07 | **Terminals Directory** (`/admin/terminals`) — List of all geo-fenced tricycle terminals mapped across TODAs with active queue capacities. | ![Terminals Directory](./portfolio_assets/web/07_admin_terminals.png) |
| 08 | **Interactive Terminal Geofence Editor** (`/admin/terminals/{id}/edit`) — Leaflet-powered spatial polygon editor persisting SRID 4326 geometries directly to MySQL 8.4 for strict terminal queue check-in validation. | ![Interactive Terminal Geofence Editor](./portfolio_assets/web/08_admin_terminal_editor.png) |
| 09 | **TODA Applications Review Queue** (`/admin/toda-applications`) — Admin triage queue showing pending TODA applications with automated AI document risk badges (`Low`, `Check these`, `High`). | ![TODA Applications Review Queue](./portfolio_assets/web/09_admin_toda_applications.png) |
| 10 | **TODA Application Detail & AI Document Check** (`/admin/toda-applications/{id}`) — Side-by-side review of applicant details, service area map, encrypted vault documents (5-minute audited signed URLs), and Claude-powered document verification findings. | ![TODA Application Detail & AI Check](./portfolio_assets/web/10_admin_toda_application_detail.png) |
| 11 | **Driver Audit & Approval Queue** (`/admin/drivers`) — Centralized driver compliance queue tracking onboarding status, TODA endorsement, and LTO document verification. | ![Driver Audit & Approval Queue](./portfolio_assets/web/11_admin_drivers.png) |
| 12 | **Driver Profile & Document Verification** (`/admin/drivers/{id}`) — Detailed driver audit view (Jun Dela Cruz, `DRV-1XUWIG`) with vehicle/MTOP records, encrypted document viewer, and one-click verification/approval actions. | ![Driver Profile & Document Verification](./portfolio_assets/web/12_admin_driver_detail.png) |
| 13 | **Passengers Directory** (`/admin/passengers`) — Searchable passenger registry (supporting both `0917...` and `+63917...` formats) with filters for suspended accounts, unpaid no-show penalties, and Tier-2 verified identities. | ![Passengers Directory](./portfolio_assets/web/13_admin_passengers.png) |
| 14 | **Passenger Detail & Penalty Management** (`/admin/passengers/{id}`) — Complete passenger profile with KYC tier, discount status, strike history, last 20 rides, emergency contacts, and audited suspend/unsuspend/penalty-settlement controls. | ![Passenger Detail & Penalty Management](./portfolio_assets/web/14_admin_passenger_detail.png) |
| 15 | **Portal Accounts & RBAC** (`/admin/users`) — Role-based access control management for Super Admins, Platform Admins, and TODA Presidents. | ![Portal Accounts & RBAC](./portfolio_assets/web/15_admin_users.png) |
| 16 | **Fare Discount Checks (20% Senior/PWD/Student)** (`/admin/discounts`) — Compliance queue for verifying statutory 20% fare discount IDs stored in the encrypted vault with automatic expiry enforcement. | ![Fare Discount Checks](./portfolio_assets/web/16_admin_discounts.png) |
| 17 | **Identity Blacklist** (`/admin/blacklist`) — Platform-wide identity blocking to prevent banned operators or malicious actors from re-registering across TODAs. | ![Identity Blacklist](./portfolio_assets/web/17_admin_blacklist.png) |
| 18 | **Rides & Bookings Log** (`/admin/rides`) — Filterable booking ledger across all TODAs (by date, status, iRide/weRide mode, passenger, driver, or plate) with summary totals for completed fares and missed pickups. | ![Rides & Bookings Log](./portfolio_assets/web/18_admin_rides.png) |
| 19 | **Detailed Ride Timeline & Audit View** (`/admin/rides/{id}`) — Full lifecycle view of a single booking: route map links, fare/discount/commission breakdown, dispatch offers, state timeline, ratings, and linked SOS/support events (with boarding PIN redacted). | ![Detailed Ride Timeline](./portfolio_assets/web/19_admin_ride_detail.png) |
| 20 | **Ratings & Feedback Analytics** (`/admin/ratings`) — Platform-wide service quality dashboard with star distribution, low-rating share, and automatic "Needs attention" driver flagging. | ![Ratings & Feedback Analytics](./portfolio_assets/web/20_admin_ratings.png) |
| 21 | **Platform Earnings & Commission Report** (`/admin/earnings`) — Multi-TODA revenue report showing completed rides, gross fares, statutory discounts, platform commission, net driver take-home, wallet top-ups, and audited CSV export. | ![Platform Earnings Report](./portfolio_assets/web/21_admin_earnings.png) |
| 22 | **Support Tickets Inbox** (`/admin/support`) — Unified customer and driver support queue prioritizing safety incidents first, with push notification replies back to the mobile apps. | ![Support Tickets Inbox](./portfolio_assets/web/22_admin_support.png) |
| 23 | **Live SOS Command Center** (`/admin/sos`) — Real-time emergency dispatch screen powered by Leaflet and Laravel Reverb WebSockets, streaming active SOS coordinates, trip context, and incident resolution controls. | ![Live SOS Command Center](./portfolio_assets/web/24_admin_sos.png) |
| 24 | **System Configuration** (`/admin/config`) — Centralized platform settings for commission rates, no-show penalties, strike thresholds, and dispatch timers. | ![System Configuration](./portfolio_assets/web/25_admin_config.png) |
| 25 | **Immutable System Audit Trail** (`/admin/audit`) — Complete forensic log of every sensitive read/write action (document views, approvals, CSV exports, mock-GPS blocks, penalty waivers). | ![Immutable System Audit Trail](./portfolio_assets/web/26_admin_audit.png) |
| 26 | **Mobile App Release Manager** (`/admin/releases`) — Over-the-air version control for both Android apps (`iTrike` and `iTrike Rider`), integrated with HMAC-signed GitHub Release webhooks. | ![Mobile App Release Manager](./portfolio_assets/web/27_admin_releases.png) |

### C. TODA President Portal (Hard-Scoped to `users.toda_id`)

| # | Module | Preview |
|---|---|---|
| 27 | **TODA President Dashboard** (`/dashboard`) — Scoped operational overview for Sample Poblacion TODA showing live terminal queues, active drivers, and daily dispatch metrics. | ![TODA President Dashboard](./portfolio_assets/web/28_toda_dashboard.png) |
| 28 | **Live Terminal Queue Monitor** (`/toda/queue`) — Real-time FIFO queue board with WebSocket live updates (and 10s polling fallback), allowing dispatchers to reorder or remove drivers with audit logging. | ![Live Terminal Queue Monitor](./portfolio_assets/web/29_toda_queue.png) |
| 29 | **Driver Vetting & Endorsement** (`/toda/vetting`) — First-line association vetting workflow where TODA presidents endorse or reject local driver applicants prior to platform admin approval. | ![Driver Vetting & Endorsement](./portfolio_assets/web/30_toda_vetting.png) |
| 30 | **Fare Schedule & Peak-Hour Surcharges** (`/toda/fares`) — Configurable base fares, per-kilometer rates, shared-ride (`weRide`) pricing, and time-windowed peak-hour surcharges. | ![Fare Schedule & Peak-Hour Surcharges](./portfolio_assets/web/31_toda_fares.png) |
| 31 | **Destination Landmark QR Manager** (`/toda/qr`) — Create and manage fixed-destination QR codes for high-traffic barangay landmarks (e.g., Poblacion Municipal Hall) enabling one-scan passenger booking. | ![Destination Landmark QR Manager](./portfolio_assets/web/32_toda_qr.png) |
| 32 | **Printable Destination QR Poster** (`/toda/qr/{id}/poster`) — Print-ready A4 poster layout with high-contrast QR code and instructions for physical posting at terminals and landmarks. | ![Printable Destination QR Poster](./portfolio_assets/web/33_toda_qr_poster.png) |
| 33 | **Driver Wallet Cash-In Ledger** (`/toda/wallet`) — Over-the-counter cash-in management allowing TODA treasurers to top up driver commission wallets with official receipt tracking. | ![Driver Wallet Cash-In Ledger](./portfolio_assets/web/34_toda_wallet.png) |
| 34 | **TODA Scoped Rides Log** (`/toda/rides`) — Privacy-hardened ride history strictly scoped to the president's TODA (redacting passenger mobile numbers, risk scores, and support tickets). | ![TODA Scoped Rides Log](./portfolio_assets/web/35_toda_rides.png) |
| 35 | **TODA Driver Ratings** (`/toda/ratings`) — Anonymized passenger ratings and feedback strictly for the TODA's own fleet to monitor driver service quality. | ![TODA Driver Ratings](./portfolio_assets/web/36_toda_ratings.png) |
| 36 | **TODA Earnings Report** (`/toda/earnings`) — Association-scoped daily financial breakdown of completed rides, fares, discounts, commissions, net driver earnings, and CSV export. | ![TODA Earnings Report](./portfolio_assets/web/37_toda_earnings.png) |

---

## 2. LinkedIn Post Variants

### Option 1: Showcase Post (Engaging & Recruiter-Friendly)

🚀 **Digitizing Hyperlocal Philippine Transit: Inside the iPasada (iTrike) Web Operations & TODA Command Portal!** 🛺📍

Across Philippine municipalities, tricycles are the backbone of last-mile mobility—yet terminal queues, fare rules, driver vetting, and passenger safety still rely on paper logbooks and manual coordination.

I built the **iPasada Web Portal & API Backend**—a production-grade, multi-tenant operations platform powering both **Platform Administrators** and local **TODA Presidents** in real time:

✅ **Live Terminal Geofencing & FIFO Queues** — Interactive Leaflet polygon editor backed by MySQL 8.4 spatial queries (SRID 4326) and Laravel Reverb WebSockets.
✅ **AI-Assisted TODA Accreditation Review** — Automated document verification using the Anthropic SDK (Message Batches API) to flag forged or mismatched LGU papers while keeping humans in the loop.
✅ **Real-Time SOS Command Center & Public Trip Sharing** — Live emergency dispatch map plus zero-login `/track/{token}` links for family safety.
✅ **TODA President Self-Service Portal** — Strictly tenant-scoped tools for driver vetting, peak-hour fare setup, printable destination QR posters, wallet cash-ins, and earnings CSV exports.
✅ **RA 10173 Privacy & Audit Compliance** — Encrypted document vaults, 5-minute audited signed URLs, immutable activity logs, and zero-`DELETE` soft-deletion across all mutable tables.

Tech stack: **Laravel 12 · MySQL 8.4 (Spatial) · Redis 7 · Laravel Reverb · Blade · Tailwind CSS 4 · Alpine.js · Leaflet.js · Anthropic Claude SDK**

Swipe through the screenshots to see the full 36-screen platform in action! 👇
What part of local transit tech would you modernize next? Let's talk in the comments!

#Laravel #PHP #FullStackDevelopment #WebSockets #Geospatial #AI #MobilityTech #PhilippinesTech #SoftwareEngineering #Portfolio

---

### Option 2: Engineering Deep Dive (Technical Architecture & Problem Solving)

🛠️ **Engineering Deep Dive: Building a Multi-Tenant Geospatial Dispatch & Compliance Backend with Laravel 12, MySQL 8.4 Spatial, Redis & Reverb**

When building **iPasada (iTrike)**—a hyperlocal tricycle hailing and TODA management platform—the hardest problems weren't CRUD screens; they were **concurrency, geospatial accuracy, tenant isolation, and cost-controlled AI verification**.

Here are 4 architectural decisions that shaped the backend and web portal:

**1. Preventing Stuck Bookings Under Redis Queue Contention**
In a FIFO tricycle terminal queue, multiple passengers can request rides simultaneously while drivers enter/leave geofences. Early load testing revealed an edge case: if a Redis distributed lock timed out during ride re-offering, a booking could remain stuck in `PENDING`, blocking the passenger from rebooking. We redesigned the dispatch loop to gracefully skip contended terminals, cancel unfulfillable offers cleanly, and rely on a 10-second reconciliation sweep to rotate skipped drivers back into the queue.

**2. Spatial Geofencing with MySQL 8.4 SRID 4326**
Standard MariaDB lacked native SRID 4326 spatial indexing. Moving to MySQL 8.4 LTS enabled true WGS-84 polygon containment (`ST_Contains`) for terminal geofences drawn directly in our Leaflet web editor—stopping drivers from spoofing terminal check-ins from outside the physical queue boundary.

**3. Cost-Controlled AI Document Triage (Anthropic Message Batches API)**
Onboarding new TODAs requires checking LGU accreditations, board resolutions, and government IDs. We integrated `anthropic-ai/sdk` (`claude-opus-5-5`) with strict FinOps guardrails: asynchronous **Message Batches API** for 50% cost reduction, automatic image downscaling to 1568px, a 5-page PDF cap, an 8,000-token output ceiling, and a daily automatic quota (`DOCUMENT_CHECK_DAILY_LIMIT`). Every check outputs structured risk findings (`Low` / `Check these` / `High`) without ever auto-approving—preserving human accountability.

**4. Defense-in-Depth Multi-Tenancy & RA 10173 Privacy**
TODA Presidents share the same Laravel portal as Super Admins, enforced via `toda.scope` middleware bound to `users.toda_id`. Even on shared controllers (like Rides Log and Ratings), president views automatically strip passenger phone numbers, risk scores, and support tickets. Every sensitive view—from viewing an encrypted ID photo (via 5-minute signed URLs) to exporting an earnings CSV—writes an immutable record to `system_activity_logs`.

Full architecture diagram and 36-screen walkthrough in the case study below. Happy to dive deeper into any of these patterns!

#SystemDesign #BackendEngineering #Laravel12 #Redis #MySQL #Geospatial #Anthropic #WebSockets #CleanArchitecture #SoftwareArchitecture

---

## 3. Web Portfolio Case Study

### Executive Summary
**iPasada (iTrike)** is an end-to-end digital dispatch, compliance, and financial operations platform designed for Philippine Tricycle Operators and Drivers' Associations (TODAs). The **Web Portal (`itrike-backend`)** serves as the central nervous system for three distinct audiences: **Platform Super Admins**, **TODA Presidents**, and the **General Public** (live shared-trip safety tracking and self-service TODA accreditation).

### Problem → Solution Narrative
- **The Problem:** Traditional TODA operations rely on manual queue callers, unstandardized fares, paper driver rosters, and zero real-time visibility into passenger safety or driver compliance. Passengers face opaque pricing and no emergency escalation, while municipal regulators lack audit trails for accredited associations and drivers.
- **The Solution:** iPasada digitizes the entire lifecycle without disrupting local TODA governance. Each TODA operates inside a strictly scoped portal where presidents manage their own FIFO terminal queues, vet local drivers, configure peak-hour fares, generate printable landmark QR posters, and manage driver wallet cash-ins—while platform admins oversee geofences, AI-assisted accreditation checks, statutory 20% discount verification, live SOS emergencies, and platform-wide earnings from a unified command center.

### Technology Stack
- **Backend & API:** Laravel 12 (PHP 8.3+), Laravel Sanctum (mobile API tokens), Laravel Reverb (first-party WebSockets)
- **Database & Spatial:** MySQL 8.4 LTS with SRID 4326 spatial geometry columns (`POINT`, `POLYGON`)
- **Caching, Locks & Queues:** Redis 7 (distributed queue locks, OTP throttling, background jobs)
- **Web Frontend:** Laravel Blade, Tailwind CSS 4, Alpine.js, Leaflet.js (geofence polygon editor & live SOS map)
- **AI & Integrations:** Anthropic PHP SDK (`claude-opus-5-5` via Message Batches API), HMAC-signed GitHub Release Webhooks

### System Architecture

```mermaid
flowchart TD
    subgraph Clients["Client Applications"]
        WebBrowser["Web Portal (Blade + Alpine + Leaflet)"]
        PublicWeb["Public Pages (Live Trip Tracker & TODA Apply)"]
        MobileApps["Mobile Apps (Customer & Rider APKs)"]
    end

    subgraph Core["Laravel 12 Backend (itrike-backend)"]
        Auth["Auth & RBAC Middleware (Sanctum / Session / toda.scope)"]
        Dispatch["FIFO Dispatch & Fare Engine"]
        Compliance["Encrypted Vault & RA 10173 Privacy Engine"]
        Audit["Immutable Audit Trail & Soft-Delete Trait"]
        Reverb["Laravel Reverb WebSocket Server (:8080)"]
        Workers["Redis Queue Workers"]
    end

    subgraph Data["Infrastructure & External Services"]
        MySQL["MySQL 8.4 LTS (Spatial SRID 4326)"]
        Redis["Redis 7 (Locks, Cache, Queues, OTP)"]
        Claude["Anthropic API (Message Batches Document Check)"]
        GitHub["GitHub Releases Webhook (OTA Updates)"]
    end

    WebBrowser --> Auth
    PublicWeb --> Auth
    MobileApps --> Auth
    Auth --> Dispatch
    Auth --> Compliance
    Dispatch --> Audit
    Compliance --> Audit
    Dispatch --> MySQL
    Dispatch --> Redis
    Dispatch --> Reverb
    Reverb --> WebBrowser
    Reverb --> MobileApps
    Compliance --> Workers
    Workers --> Claude
    GitHub --> Core
```

### Key Engineering Challenges & Solutions

| Engineering Challenge | Root Cause / Constraint | Implemented Solution |
|---|---|---|
| **Terminal Queue Race Conditions & Stuck Bookings** | Concurrent ride dispatches competing for the same terminal queue Redis lock caused lock timeouts that left bookings stuck in `PENDING`. | Re-architected dispatch re-offering to skip contended terminals cleanly, cancel unfulfillable offers, and run a 10-second reconciliation sweep that rotates skipped drivers to the back of the queue. |
| **Geofence Integrity & GPS Spoofing** | Drivers could attempt to join terminal queues remotely or submit mocked GPS coordinates. | Standardized on MySQL 8.4 LTS SRID 4326 spatial polygons drawn via Leaflet, paired with server-side containment checks and mock-GPS rejection (`422`) logged to `system_activity_logs`. |
| **AI Document Verification Cost Control** | Running vision LLMs synchronously on high-res uploads and large PDFs can rapidly inflate API costs. | Integrated Anthropic's Message Batches API (50% discount) collected every 5 minutes, resized images to ≤1568px, excluded >5-page PDFs, capped output at 8,000 tokens, and enforced a daily automatic quota. |
| **Multi-Tenant Privacy & Data Isolation** | TODA Presidents need operational visibility into rides and ratings without exposing passenger PII or cross-TODA records. | Enforced `toda.scope` middleware bound to `users.toda_id` across all `/toda/*` routes and dynamically redacted passenger phone numbers, risk scores, and support tickets from president views. |
| **RA 10173 Compliance & Forensic Integrity** | Philippine Data Privacy Act requires right-to-erasure and data export, while financial and safety compliance require preserving transaction/SOS history. | Built `HasCustomSoftDeletes` (zero SQL `DELETE`), 5-minute audited signed URLs for encrypted vault files, one-click JSON data export, and PII-scrubbing account erasure that preserves anonymized ledger/SOS records. |
