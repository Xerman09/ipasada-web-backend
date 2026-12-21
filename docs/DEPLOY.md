# Deploying iPasada

How to put the portal and API on a server and keep it running. Written for an Ubuntu 24.04 VPS
(any provider) with Nginx, PHP 8.3, MySQL and Redis. The files referred to are in `deploy/`. For a
staging copy next to (or instead of) production, follow this guide with the changes in
[STAGING.md](STAGING.md).

## 1. Install the server software (once)

```bash
sudo apt update
sudo apt install -y nginx mysql-server redis-server supervisor certbot python3-certbot-nginx unzip git \
  php8.3-fpm php8.3-cli php8.3-mysql php8.3-redis php8.3-mbstring php8.3-xml php8.3-curl php8.3-zip php8.3-gd php8.3-bcmath php8.3-intl
# Composer and Node 20+ as in their official install guides.
```

- Ubuntu 24.04 ships PHP 8.3; there are no `php8.2-*` packages without an extra repository.
  The app needs PHP 8.2 or newer.
- Ubuntu's `mysql-server` is MySQL 8.0. The tests run on 8.4; to match them, install 8.4 from
  MySQL's own APT repository instead.
- Add the deploy user to the web server's group, so files made by `php artisan` (as you) and by
  the site (as `www-data`) can both be written: `sudo usermod -aG www-data $USER`, then sign in
  again.

Create the database and a user that can also create and drop the `ipasada_restore_check`
database (used by the weekly restore check):

```sql
CREATE DATABASE ipasada CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'ipasada'@'localhost' IDENTIFIED BY 'a-long-random-password';
GRANT ALL ON ipasada.* TO 'ipasada'@'localhost';
GRANT ALL ON ipasada_restore_check.* TO 'ipasada'@'localhost';
```

## 2. Put the app on the server (once)

```bash
sudo mkdir -p /var/www/ipasada && sudo chown $USER:www-data /var/www/ipasada
git clone <repository-url> /var/www/ipasada
cd /var/www/ipasada
cp deploy/env.production.example .env      # then fill in every empty value
chmod 640 .env && sudo chgrp www-data .env # passwords and keys: you and the site only
composer install --no-dev --optimize-autoloader
npm ci && npm run build
php artisan key:generate
php artisan migrate --force
php artisan db:seed --force                # settings, the super admin, Help center and legal texts
php artisan storage:link
sudo chown -R $USER:www-data storage bootstrap/cache
sudo chmod -R ug+rwX storage bootstrap/cache
sudo find storage bootstrap/cache -type d -exec chmod g+s {} +   # new files keep the www-data group
```

`npm run build` bakes the `VITE_REVERB_*` values from `.env` into the portal's JavaScript, so fill
them in before building. Without them the live map and trip pages quietly fall back to polling.

## 3. Web server and HTTPS

```bash
sudo cp deploy/nginx/ipasada.conf /etc/nginx/sites-available/ipasada
# edit server_name (and the PHP socket if not 8.3)
sudo ln -s /etc/nginx/sites-available/ipasada /etc/nginx/sites-enabled/
sudo nginx -t && sudo systemctl reload nginx
sudo certbot --nginx -d portal.example.ph
```

Then set `APP_URL=https://...` and `SESSION_SECURE_COOKIE=true` in `.env` and run
`php artisan config:cache`.

## 4. Keep background work running

```bash
sudo cp deploy/supervisor/ipasada.conf /etc/supervisor/conf.d/ipasada.conf
sudo supervisorctl reread && sudo supervisorctl update
sudo cp deploy/cron/ipasada /etc/cron.d/ipasada && sudo chmod 644 /etc/cron.d/ipasada
```

- **Queue workers** run background jobs (route checks, offer timeouts, notifications).
- **Reverb** sends live updates (trip tracking, the live map, SOS).
- **The cron line** runs scheduled tasks every minute. These include expiry reminders,
  announcements, fraud scans, the 2 AM backup, the Sunday restore check, the 3 AM data cleanup and
  health alerts.

Check after a few minutes: the portal's **System → System health** page should show scheduled
tasks as running, and `php artisan itrike:preflight` lists anything still missing.

### Push notifications

Notifications to phones go through Firebase (free). `iTrikeMobile/docs/PUSH_SETUP.md` says how to make
the project and download the **service account key**. Copy that file to the server, outside the code
folder, readable only by the site:

```bash
sudo mkdir -p /etc/ipasada
sudo install -o root -g www-data -m 640 firebase-key.json /etc/ipasada/firebase-key.json
rm firebase-key.json   # and delete the copy on your PC
```

In `.env`, set `FCM_PROJECT_ID` (the `project_id` inside the file) and
`FCM_CREDENTIALS=/etc/ipasada/firebase-key.json`, then:

```bash
php artisan config:cache
php artisan queue:restart     # the workers send the ride notifications
php artisan itrike:preflight  # Push notifications (FCM) must be OK
```

## 5. Backups

- `php artisan itrike:backup` saves the database (gzipped SQL) and the document vault (zip, when
  it is on local disk) to `storage/app/private/backups`, and keeps 14 days. It runs nightly at 2 AM.
- **Every backup is copied off the server.** If the server is lost, backups kept only on it are
  lost with it. Make a bucket on any S3-compatible storage (AWS S3, Backblaze B2, Wasabi,
  DigitalOcean Spaces, or MinIO on another machine) with a key that can only reach that bucket,
  and set:

  ```env
  BACKUP_COPY_DISK=backups_offsite
  BACKUP_S3_KEY=...
  BACKUP_S3_SECRET=...
  BACKUP_S3_REGION=ap-southeast-1
  BACKUP_S3_BUCKET=ipasada-backups
  BACKUP_S3_ENDPOINT=             # empty for AWS; the provider's address otherwise
  ```

  The nightly backup is then copied there, old copies are pruned after the same 14 days, and a
  failed copy keeps the local backup and emails an alert. Preflight fails in production without
  a copy, and after a failed one.
- `php artisan itrike:backup:check` restores the newest backup into a scratch database, compares
  it with the live one and drops it again. It runs every Sunday. With an off-server copy it
  restores **from the copy**, so the copy is proven to work. A backup that was never restored is
  not a backup.

**To restore** after a disaster (on a fresh install, steps 1 to 3), download the newest
`ipasada-db-…` (and `ipasada-vault-…`) file from the off-server bucket, then:

```bash
gunzip -c ipasada-db-YYYYMMDD-HHMMSS.sql.gz | mysql -u ipasada -p ipasada
unzip ipasada-vault-YYYYMMDD-HHMMSS.zip -d storage/app/vault   # if the vault was on disk
php artisan migrate --force
```

## 6. Alerts and uptime

- Set `ALERT_EMAIL` and the `MAIL_*` settings. Unhandled errors are emailed once per hour per
  error, and `itrike:health-alerts` (every 15 minutes) emails when:
  - backups are older than 26 hours,
  - background jobs fail,
  - SMS credits run low,
  - a breach notice to the National Privacy Commission is due.
  - in a town, in the last hour, too many rides found no driver or too many offers timed out.
    The limits are on the Configuration page (`DISPATCH_ALERT_*`; 0 turns one off).
  - the queue workers have not run a job for 5 minutes (a heartbeat job the scheduler queues
    every minute), or Reverb is not taking connections;
  - the scheduler has stopped. It cannot report this itself, so web and API requests check its
    heartbeat (at most every 5 minutes) and send this one.
- Optional but recommended: make a Sentry project (PHP / Laravel) and set `SENTRY_LARAVEL_DSN`.
  Every unhandled error in the portal, the API, queue jobs and scheduled commands then shows up
  there within a minute, grouped and with a stack trace, tagged `area` = api, portal or console.
  Reports carry no user, request body, cookies, headers, query strings, phone numbers or
  coordinates (`App\Support\SentryScrub`). The alert emails above keep working either way.
- Point an uptime monitor (UptimeRobot, Better Stack and the like) at
  `https://portal.example.ph/health/ping`. It answers 200 when the database, Redis, the
  scheduler, the queue workers and Reverb are fine and 503 otherwise. The JSON says only
  `{"ok": true}` or `{"ok": false}`. To see which service is down, set a long random
  `HEALTH_TOKEN` in `.env` and have the monitor send it in an `X-Health-Token` header (never in
  the URL); the reply then lists each service. The **System health** page always shows them.
  This also catches a stopped scheduler at night, when there is no traffic to notice it.

## 7. Updating

```bash
cd /var/www/ipasada && bash deploy/deploy.sh
```

It puts the site in maintenance mode, pulls the code, installs dependencies and runs migrations.
It then rebuilds the caches, restarts the workers and Reverb, brings the site back up and runs the
preflight check.

## Checklist before launch

Run `php artisan itrike:preflight`. Every item should be OK, and none may be FAIL:
- production mode with error details hidden,
- HTTPS with secure cookies,
- scheduled tasks running,
- a recent backup that passed a restore check, copied off the server,
- SMS and push keys set,
- email and alerts working.
