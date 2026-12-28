#!/usr/bin/env bash
set -euo pipefail

# Configure Apache to listen on the cloud platform's assigned $PORT (Render / Railway default: 8080 or 10000)
PORT="${PORT:-8080}"
sed -ri "s/Listen 80/Listen ${PORT}/g" /etc/apache2/ports.conf
sed -ri "s/<VirtualHost \*:80>/<VirtualHost *:${PORT}>/g" /etc/apache2/sites-available/000-default.conf

# Optional: support Firebase service account JSON pasted into FIREBASE_CREDENTIALS_JSON env var
if [ -n "${FIREBASE_CREDENTIALS_JSON:-}" ]; then
  echo "$FIREBASE_CREDENTIALS_JSON" > /tmp/firebase-credentials.json
  export FIREBASE_CREDENTIALS=/tmp/firebase-credentials.json
fi

# Ensure APP_KEY is always a valid 32-byte base64 key for Laravel AES-256-CBC
if [ -n "${APP_KEY:-}" ] && [[ "${APP_KEY}" != base64:* ]]; then
  export APP_KEY="base64:$(php -r 'echo base64_encode(hash("sha256", getenv("APP_KEY"), true));')"
fi

# Ensure writable runtime directories for mPDF and Laravel caches
mkdir -p storage/app/mpdf_tmp storage/fonts storage/logs storage/framework/cache storage/framework/sessions storage/framework/views bootstrap/cache
chown -R www-data:www-data storage bootstrap/cache

# Run database migrations and cache config/routes cleanly
php artisan storage:link 2>/dev/null || true
php artisan migrate --force
php artisan config:cache
php artisan route:cache

exec apache2-foreground
