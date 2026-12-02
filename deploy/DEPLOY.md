# Deploying the backend (Linux VPS + Apache)

This puts the Laravel API, Reverb WebSockets, the queue worker, the scheduler and PostgreSQL on one
Ubuntu 22.04/24.04 (or Debian 12) server behind Apache with a free Let's Encrypt certificate.

```
Phone app ──HTTPS──▶ Apache :443 ──▶ PHP-FPM (Laravel API, /api/…)
          ──WSS────▶ Apache :443 /app/… ──▶ Reverb 127.0.0.1:8080
                                   Laravel ──▶ Reverb 127.0.0.1:8080 (publishes events, never public)
Supervisor: Reverb · queue worker · demo feed      cron: scheduler (every minute)
PostgreSQL: local only
```

The scripts only **add** an Apache site (`aviator-lab`), a Supervisor file and a cron file. They do
not modify other Apache sites, disable modules, or turn on a firewall.

## 0. Before you start

- A DNS **A record** for your domain (e.g. `lab.example.com`) pointing at the server's IP.
- Ports **80 and 443** open to the internet (80 is needed for the certificate check).
- `sudo` access on the server.
- Apache **2.4.47 or newer** (Ubuntu 22.04 ships 2.4.52, 24.04 ships 2.4.58).
- About 1 GB RAM free is plenty.

In the commands below, replace `lab.example.com` and `you@example.com` with your domain and the
email Let's Encrypt should use for expiry notices.

## 1. Put the code on the server

Pick one.

**A. Git (recommended for updates).** Push this repository to a private GitHub/GitLab repo from your
computer, then on the server:

```bash
sudo mkdir -p /var/www && sudo chown "$USER" /var/www
git clone <your-private-repo-url> /var/www/aviator-round-lab
```

**B. Copy from your Windows computer** (PowerShell, from the folder that contains
`aviator-round-lab`). This sends the code without dependencies, local secrets or mobile builds:

```powershell
tar --exclude=aviator-round-lab/backend/vendor --exclude=aviator-round-lab/backend/.env --exclude=aviator-round-lab/mobile --exclude=aviator-round-lab/.git -czf aviator-round-lab.tgz aviator-round-lab
```

```powershell
scp aviator-round-lab.tgz youruser@your-server:/tmp/
```

Then on the server:

```bash
sudo mkdir -p /var/www && sudo chown "$USER" /var/www
tar -xzf /tmp/aviator-round-lab.tgz -C /var/www
```

Never copy your local `backend/.env` to the server; the installer creates a production one.

## 2. Install server packages (once)

```bash
cd /var/www/aviator-round-lab
sudo bash deploy/setup-server.sh
```

Installs or keeps Apache, PHP 8.3 + PHP-FPM, PostgreSQL, Supervisor, Certbot (Apache plugin) and
Composer. On Ubuntu 22.04 it adds the `ondrej/php` PPA for PHP 8.3.

## 3. Install the app (once)

```bash
sudo bash deploy/install.sh lab.example.com you@example.com
```

This:

1. Creates the PostgreSQL role and database with a random password (stored only in `backend/.env`).
2. Creates `backend/.env` from `deploy/env.production.example` (production mode, debug off) and
   generates `APP_KEY` and the Reverb keys. An existing `.env` is never overwritten.
3. Installs PHP dependencies (`--no-dev`), runs migrations and builds Laravel's caches.
4. Adds and enables the Apache site, enabling `rewrite headers setenvif proxy proxy_fcgi proxy_http
   proxy_wstunnel`.
5. Starts `aviator-reverb`, `aviator-queue` and `aviator-demo` under Supervisor and adds the
   scheduler to cron.
6. Requests a Let's Encrypt certificate with HTTP→HTTPS redirect. **Running this step means you
   accept the Let's Encrypt Subscriber Agreement.**
7. Smoke-tests the site. You should see:

```
https://lab.example.com/up -> 200
https://lab.example.com/api/v1/platforms without a token -> 401
https://lab.example.com/app/… WebSocket handshake -> 101
```

If TLS is terminated elsewhere (e.g. Cloudflare or a load balancer), run with `LAB_SKIP_CERTBOT=1`.

## 4. Build the app for your server

On your computer:

```powershell
cd mobile
```

```powershell
flutter build apk --release --dart-define=LAB_API_URL=https://lab.example.com
```

The APK is `mobile\build\app\outputs\flutter-apk\app-release.apk`. Existing installs can instead
change **Server address** on the sign-in screen to `https://lab.example.com`.

The app reads the WebSocket key and port from `/api/v1/settings` after sign-in, so nothing else
needs configuring. For Play Store distribution you also need your own signing key (see Flutter's
"Build and release an Android app"); keep keystores out of git (already ignored).

## 5. Create the administrator, then close sign-ups

1. Open the app and **create an account**. The first account on the server becomes the
   administrator.
2. Once your team has accounts, set `LAB_REGISTRATION_OPEN=false` in
   `/var/www/aviator-round-lab/backend/.env` and apply it:

```bash
sudo bash deploy/deploy.sh --no-pull
```

## 6. Updating later

```bash
cd /var/www/aviator-round-lab
sudo bash deploy/deploy.sh             # git checkouts: pulls, then deploys
sudo bash deploy/deploy.sh --no-pull   # after copying new code manually
```

It briefly enables maintenance mode, installs dependencies, migrates, rebuilds caches, restarts the
workers and reloads PHP-FPM. Your data and `.env` are untouched.

## Day-to-day operations

| Task | Command |
|---|---|
| Process status | `sudo supervisorctl status` |
| Restart WebSockets | `sudo supervisorctl restart aviator-reverb` |
| Stop the demo feed | `sudo supervisorctl stop aviator-demo` (set `autostart=false` in `/etc/supervisor/conf.d/aviator-lab.conf` to keep it off) |
| App log | `tail -f backend/storage/logs/laravel-$(date +%F).log` |
| Worker logs | `backend/storage/logs/{reverb,queue,demo-feed}.log` |
| Apache logs | `/var/log/apache2/aviator-lab-{error,access}.log` |
| Database backup | `sudo -u postgres pg_dump -Fc aviator_lab > ~/aviator_lab_$(date +%F).dump` |
| Restore backup | `sudo -u postgres pg_restore --clean -d aviator_lab ~/aviator_lab_YYYY-MM-DD.dump` |
| Certificate renewal | automatic (`certbot.timer`); test with `sudo certbot renew --dry-run` |

## Security checklist

- `APP_DEBUG=false` and `APP_ENV=production` (set by the template).
- `backend/.env` is mode 640, owned by the code owner with group `www-data`.
- PostgreSQL and Reverb listen on localhost only; only `/app/` WebSocket connections are proxied.
- Apache refuses dotfiles such as `.env`.
- Close registration after creating accounts (`LAB_REGISTRATION_OPEN=false`).
- If the server has no firewall yet, allow SSH **before** enabling one:

```bash
sudo ufw allow OpenSSH && sudo ufw allow 'Apache Full' && sudo ufw enable
```

- Operator secrets (`SPORTPESA_*`) belong only in `backend/.env` on the server.

## Troubleshooting

| Symptom | Check |
|---|---|
| Certbot fails | DNS A record points here; port 80 reachable; then `sudo certbot --apache -d lab.example.com` |
| `500` errors | `backend/storage/logs/laravel-*.log`; permissions: `sudo bash deploy/deploy.sh --no-pull` resets them |
| App says "session has ended" right after sign-in | Apache must pass the `Authorization` header (`CGIPassAuth On` is in the site file); run `sudo apache2ctl -S` to confirm `aviator-lab` is the site serving your domain |
| "Push updates: polling" in the app | `sudo supervisorctl status aviator-reverb`; the WebSocket handshake test above should return 101; `a2enmod proxy_wstunnel` |
| Forecasts stay Pending | `sudo supervisorctl status aviator-queue`; `/etc/cron.d/aviator-lab` exists |
| Another site broke after enabling the site | `sudo a2dissite aviator-lab && sudo systemctl reload apache2`, then check `ServerName` conflicts with `sudo apache2ctl -S` |
