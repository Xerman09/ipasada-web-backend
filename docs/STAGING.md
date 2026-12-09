# Staging

A copy of iPasada that runs like production, where new versions, the load test, the staging apps
and the outside security test happen first. Build it with [DEPLOY.md](DEPLOY.md), with the
changes below. It can share a server with production or have its own (a small VPS is enough).

## What must be separate from production

| | Production | Staging |
|---|---|---|
| Folder | `/var/www/ipasada` | `/var/www/ipasada-staging` |
| Domain | `portal.example.ph` | `staging.portal.example.ph` |
| Database | `ipasada` | `ipasada_staging` |
| Database user | `ipasada` | `ipasada_staging` |
| Redis | databases 0 and 1 | databases 2 and 3 (`REDIS_DB`, `REDIS_CACHE_DB`) |
| Reverb port | 8080 | 8081 |
| Workers | `ipasada-queue`, `ipasada-reverb` | `ipasada-staging-queue`, `ipasada-staging-reverb` |

Never point staging at the production database or Redis: its queue workers would run production
jobs, and a test booking would reach real drivers.

## Steps

1. **Database** (DEPLOY.md step 1), with staging names:

   ```sql
   CREATE DATABASE ipasada_staging CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   CREATE USER 'ipasada_staging'@'localhost' IDENTIFIED BY 'another-long-random-password';
   GRANT ALL ON ipasada_staging.* TO 'ipasada_staging'@'localhost';
   GRANT ALL ON ipasada_staging_restore_check.* TO 'ipasada_staging'@'localhost';
   ```

2. **App** (DEPLOY.md step 2) in `/var/www/ipasada-staging`. In `.env` set `APP_ENV=staging`,
   `APP_NAME="iPasada Staging"`, the staging database, `REDIS_DB=2`, `REDIS_CACHE_DB=3`,
   `REVERB_SERVER_PORT=8081` and the staging domain. Check out the branch staging should follow (for example
   `staging`); `deploy/deploy.sh` keeps pulling that branch.

3. **Site files.** Make the Nginx, Supervisor and cron files with the staging names, folder and
   Reverb port:

   ```bash
   bash deploy/make-site.sh ipasada-staging staging.portal.example.ph /var/www/ipasada-staging 8081
   sudo cp deploy/out/ipasada-staging/nginx.conf /etc/nginx/sites-available/ipasada-staging
   sudo ln -s /etc/nginx/sites-available/ipasada-staging /etc/nginx/sites-enabled/
   sudo nginx -t && sudo systemctl reload nginx
   sudo certbot --nginx -d staging.portal.example.ph
   sudo cp deploy/out/ipasada-staging/supervisor.conf /etc/supervisor/conf.d/ipasada-staging.conf
   sudo supervisorctl reread && sudo supervisorctl update
   sudo cp deploy/out/ipasada-staging/cron /etc/cron.d/ipasada-staging && sudo chmod 644 /etc/cron.d/ipasada-staging
   ```

4. **Check it.** `php artisan itrike:preflight` on staging, and the portal's System health page.
   Staging runs with `APP_ENV=staging`, so the "Production mode" line is a warning there, not a
   failure. Everything else should read OK.

5. **Test data.** `php artisan db:seed --force` gives the settings and super admin. Add towns,
   TODAs and test accounts from the portal.

## Updating staging

`bash deploy/deploy.sh` in `/var/www/ipasada-staging`, the same as production. Deploy to staging
first, check it, then deploy the same commit to production.
