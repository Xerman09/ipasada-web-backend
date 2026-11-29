# Changelog — itrike-backend

Every change to the iPasada backend is logged here, newest first. Add the entry in the same
commit as the change; `git log -- CHANGELOG.md` finds the commit for any entry.

## 2026-11-29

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
