#!/usr/bin/env bash
# Updates a running iPasada server to the latest code on the current branch.
# Run from the app folder as the deploy user:  bash deploy/deploy.sh
set -euo pipefail

cd "$(dirname "$0")/.."

php artisan down --retry=30 || true
trap 'php artisan up' EXIT

git pull --ff-only
composer install --no-dev --optimize-autoloader --no-interaction
npm ci
npm run build

php artisan migrate --force
php artisan db:seed --class=SystemConfigurationSeeder --force
php artisan db:seed --class=ContentSeeder --force
php artisan db:seed --class=AchievementSeeder --force
php artisan db:seed --class=AppSeasonSeeder --force

php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan event:cache

# Workers pick up the new code after their current job.
php artisan queue:restart
php artisan reverb:restart || true

php artisan up
trap - EXIT

php artisan itrike:preflight || echo "Preflight found items to fix (see above)."
