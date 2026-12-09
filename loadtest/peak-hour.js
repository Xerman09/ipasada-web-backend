// Peak-hour load test for booking and dispatch (Phase 18). Run with k6 (https://k6.io) against a
// staging copy, never production:
//
//   k6 run -e BASE=https://staging.example.ph -e TOKENS=tokens.txt loadtest/peak-hour.js
//
// tokens.txt holds one passenger API token per line (make them with
// `php artisan itrike:loadtest:tokens 200` on the staging server). Each virtual passenger:
//   1. opens the Ride tab (announcements, ads, saved places),
//   2. asks for a fare estimate,
//   3. books a ride (with an Idempotency-Key, as the app does),
//   4. polls the booking every 5 seconds for up to a minute, as the app does when Reverb is off,
//   5. waits; an unmatched booking ends by itself once every driver in line has passed.
// Thresholds: 95% of requests under 800 ms and fewer than 1% failures.

import http from 'k6/http';
import { check, sleep } from 'k6';
import { SharedArray } from 'k6/data';
import { uuidv4 } from 'https://jslib.k6.io/k6-utils/1.4.0/index.js';

const BASE = (__ENV.BASE || 'http://localhost:8001').replace(/\/$/, '') + '/api/v1';
const tokens = new SharedArray('tokens', () => open(__ENV.TOKENS || 'tokens.txt').split('\n').map((t) => t.trim()).filter(Boolean));

// The sample TODA's terminal area (SampleTodaAndFareSeeder). Override with -e LAT= -e LNG=.
const LAT = Number(__ENV.LAT || 14.0697);
const LNG = Number(__ENV.LNG || 121.3253);

export const options = {
  scenarios: {
    // Morning rush: ramp to 150 passengers booking at once, hold, then ease off.
    rush: {
      executor: 'ramping-vus',
      startVUs: 0,
      stages: [
        { duration: '2m', target: 50 },
        { duration: '3m', target: 150 },
        { duration: '5m', target: 150 },
        { duration: '2m', target: 0 },
      ],
    },
  },
  thresholds: {
    http_req_duration: ['p(95)<800'],
    http_req_failed: ['rate<0.01'],
    'http_req_duration{step:book}': ['p(95)<1200'],
  },
};

function headers(token, extra = {}) {
  return { headers: { Authorization: `Bearer ${token}`, Accept: 'application/json', 'Content-Type': 'application/json', ...extra } };
}

export default function () {
  const token = tokens[(__VU - 1) % tokens.length];
  const jitter = () => (Math.random() - 0.5) * 0.004; // about ±200 m
  const pickup = { latitude: LAT + jitter(), longitude: LNG + jitter() };
  const dropoff = { latitude: LAT + 0.015 + jitter(), longitude: LNG + jitter() };
  const trip = {
    pickup_latitude: pickup.latitude, pickup_longitude: pickup.longitude,
    dropoff_latitude: dropoff.latitude, dropoff_longitude: dropoff.longitude,
  };
  const gps = { booker_latitude: pickup.latitude, booker_longitude: pickup.longitude, gps_accuracy_meters: 8, is_mock_gps: false };

  // 1. Ride tab.
  http.get(`${BASE}/announcements`, { ...headers(token), tags: { step: 'home' } });
  http.get(`${BASE}/ads?placement=RIDE_HOME&lat=${pickup.latitude.toFixed(3)}&lng=${pickup.longitude.toFixed(3)}`, { ...headers(token), tags: { step: 'home' } });
  sleep(1 + Math.random() * 2);

  // 2. Fare estimate.
  const estimate = http.post(
    `${BASE}/passenger/fare-estimate`,
    // The same GPS fields as booking: the estimate runs the same pickup checks.
    JSON.stringify({ ...trip, ...gps, payment_method: 'CASH' }),
    { ...headers(token), tags: { step: 'estimate' } },
  );
  check(estimate, { 'estimate 200': (r) => r.status === 200 });
  sleep(2 + Math.random() * 3);

  // 3. Book.
  const book = http.post(
    `${BASE}/passenger/bookings`,
    JSON.stringify({
      trip_type: Math.random() < 0.7 ? 'IRIDE' : 'WERIDE',
      ...trip, ...gps, payment_method: 'CASH',
    }),
    { ...headers(token, { 'Idempotency-Key': uuidv4() }), tags: { step: 'book' } },
  );
  // 409/422 are expected answers (already has a live ride, outside the area); 5xx are not.
  check(book, { 'book answered': (r) => r.status < 500 });
  const id = book.status === 201 ? book.json('booking.id') : null;
  if (!id) return sleep(5);

  // 4. Poll like the app.
  let status = 'PENDING';
  for (let i = 0; i < 12 && status === 'PENDING'; i++) {
    sleep(5);
    const res = http.get(`${BASE}/passenger/bookings/${id}`, { ...headers(token), tags: { step: 'poll' } });
    check(res, { 'poll 200': (r) => r.status === 200 });
    status = res.status === 200 ? res.json('booking.status') : status;
  }

  // 5. Give dispatch time to finish before this passenger books again.
  sleep(status === 'PENDING' ? 30 : 5);
}
