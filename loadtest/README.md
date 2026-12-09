# Peak-hour load test

`peak-hour.js` books rides like 150 passengers at once during a morning rush (see the comment at
its top). Run it against **staging**, never production (docs/STAGING.md).

**Target:** 95% of requests under 800 ms, under 1% failed (booking alone: 95% under 1.2 s). k6
prints a red ✗ next to a target it missed.

## Run it

1. Install k6 on your own computer (https://grafana.com/docs/k6/latest/set-up/install-k6/).
2. On the staging server, make test passengers and their sign-in tokens:

   ```bash
   php artisan itrike:loadtest:tokens 200      # writes loadtest/tokens.txt
   ```

   It refuses to run in production, and makes nothing if any of its +63999 numbers belongs to a
   real account. Copy `loadtest/tokens.txt` to your computer; it is a list of passwords, so delete
   it when done.
3. Put drivers in the sample TODA's queue (or the TODA you test), so bookings get offers.
4. Run it:

   ```bash
   k6 run -e BASE=https://staging.portal.example.ph -e TOKENS=tokens.txt loadtest/peak-hour.js
   ```

   Other pickup area: add `-e LAT=… -e LNG=…`.
5. Remove the test passengers and revoke their tokens:

   ```bash
   php artisan itrike:loadtest:cleanup
   ```

## When it misses the target

- k6 reports times per step (`home`, `estimate`, `book`, `poll`). Start with the slowest.
- `tests/Feature/LoadPathQueryBudgetTest.php` holds each of these requests to a number of database
  queries. Use it to see what a request does (its query log), then fix and run the load test again.
- Check the server too: CPU (PHP-FPM workers busy), MySQL slow log, Redis, and whether the queue
  workers keep up (System health page).

## Results

Record each run here: date, server size, result, what was changed.

| Date | Where | p95 | Failed | Notes |
|---|---|---|---|---|
| 2026-12-09 | Local PC, one request at a time (not k6) | estimate 50 ms, book 190 ms, poll 30 ms | 0 | Baseline only. The estimate step always failed (422) because the script left out the GPS fields: fixed. |
