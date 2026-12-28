# SeettuSure Production Deployment, Backups & Monitoring Guide

## 1. Backend Production Setup (Laravel API)
1. Deploy `seettusure-api` to a HTTPS host (e.g., Railway, Render, DigitalOcean App Platform, or Ubuntu VPS with Nginx + Let's Encrypt SSL).
2. Copy `.env.production.example` to `.env` and fill in your real database, SMTP, Groq, and Firebase credentials.
   - Ensure `APP_ENV=production` and `APP_DEBUG=false` so stack traces never leak to clients.
3. Run once after deploy:
   ```bash
   composer install --no-dev --optimize-autoloader
   php artisan key:generate --force
   php artisan migrate --force
   php artisan config:cache
   php artisan route:cache
   ```

## 2. Building the Production Android APK
Build the release APK pointing to your live HTTPS domain (no code edits needed):
```powershell
flutter build apk --release --dart-define=API_BASE=https://api.yourdomain.com/api/v1
```
*(When running locally without `--dart-define`, the app automatically defaults to `http://localhost/api/v1`.)*

## 3. Automated Daily PostgreSQL Backups
- **Manual / On-Demand Backup:**
  ```bash
  ./scripts/backup_db.sh
  ```
- **Daily Automated Cron (2:00 AM every day on Linux server):**
  ```cron
  0 2 * * * cd /var/www/seettusure-api && ./scripts/backup_db.sh >> storage/logs/backup.log 2>&1
  ```
- **Restore Rehearsal:**
  ```bash
  ./scripts/restore_db.sh ./storage/app/backups/seettusure_db_YYYYMMDD_HHMMSS.sql.gz
  ```

## 4. Uptime & Error Monitoring (Free Tier)
1. **Uptime Monitoring (UptimeRobot — Free):**
   - Create an HTTP(S) monitor pointing to `https://api.yourdomain.com/api/v1/health` (checks every 5 minutes, alerts your email if status ≠ `200 OK`).
2. **Error Alerts:**
   - Monitor `storage/logs/laravel.log` or connect Sentry (`sentry/sentry-laravel`) for instant email alerts on any HTTP 500 error.
