# Changelog — itrike-backend

Every change to the iPasada backend is logged here, newest first. Add the entry in the same
commit as the change; `git log -- CHANGELOG.md` finds the commit for any entry.

## 2026-11-29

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
