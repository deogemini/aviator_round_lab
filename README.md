# Aviator Round Lab

A research tool that tests, honestly, whether patterns in **completed** Aviator rounds help forecast
future multiplier ranges or flight durations. It is **read-only**: it never logs in to place bets,
never wagers, and the 1.20x "strategy" is a paper simulation in virtual units.

- `backend/` — Laravel 13 API, PostgreSQL, queued event processing, Reverb WebSockets.
- `mobile/` — Flutter Android app (Platforms, Live, Forecasts, History, Results, Settings).
- `docker-compose.yml` — PostgreSQL 16 on port **5433** (avoids clashing with a local 5432).

> **What to expect.** The demo generator draws each round independently from a seeded RNG
> (P(≥ x) = 0.97 / x), exactly like a provably-fair crash game. No rule can beat its baseline on
> that data except by chance. The app is built to show that plainly: every rule is scored
> against a matched baseline, and rules that do worse say so.

---

## 1. Requirements

| Tool | Tested with |
|---|---|
| PHP | 8.3+ with `pdo_pgsql`, `bcmath` |
| Composer | 2.x |
| Docker Desktop | for PostgreSQL (or any PostgreSQL 14+) |
| Node.js | only for `npx concurrently` in `composer lab` |
| Flutter | 3.44 (Dart 3.12), Android SDK + an emulator |

## 2. Backend setup (from a clean checkout)

```powershell
docker compose up -d
```

```powershell
cd backend
```

```powershell
composer install
```

```powershell
composer lab:setup
```

`lab:setup` copies `.env.example` → `.env`, generates `APP_KEY` and Reverb credentials **only
if blank** (never overwrites), and runs migrations. Rule versions are created from
`config/lab.php` on first use.

### Run everything

```powershell
composer lab
```

This starts five processes together:

| Name | Command | Purpose |
|---|---|---|
| api | `php artisan serve --host=0.0.0.0 --port=8000` | REST API |
| ws | `php artisan reverb:start --host=0.0.0.0 --port=8080` | WebSocket push to Flutter |
| queue | `php artisan queue:work` | Processes feed events (database queue) |
| schedule | `php artisan schedule:work` | `lab:maintain` every minute (unscores windows if a feed goes silent) |
| demo | `php artisan lab:demo-feed --room=demo-room-1` | Seeded demo rounds in real time |

Or run them in separate terminals. Useful demo options:

```powershell
php artisan lab:demo-feed --room=demo-room-2 --seed=42 --speed=2 --drop-every=20
```

`--drop-every=N` simulates a 40-second outage after every N rounds so you can see windows
become **Unscored** (never Miss). Restarting the demo resumes at the next round index; the
outcome of round *i* depends only on (seed, room, i).

### Historical replay

```powershell
php artisan lab:export-demo-history storage/app/history.csv --rounds=2000
```

```powershell
php artisan lab:replay storage/app/history.csv --room=replay-room-1 --coverage-gap=120
```

CSV columns: `round_id, started_at, ended_at, multiplier` (`started_at` may be blank → duration
unavailable). Replay output is labelled **replay** and never mixed with demo or live statistics.
On Docker Desktop for Windows each event takes ~150 ms (database round-trips), so 2,000 rounds take
roughly 10 minutes.

### Import results you copied from a game (no timestamps)

In the app: **Platforms → Imported history → Import round history** (administrators). Paste the
multipliers exactly as the game's history strip shows them, e.g. `9.72x 1.89x 1.40x 1.01x`, choose
*Newest first* (the strip's order) or *Oldest first*, and import. API: `POST /api/v1/imports/rounds`
with `label`, `text`, `order` (`newest_first|oldest_first`) and optional `continues_previous`.

- Pasting again later is safe: rounds that overlap the end of the existing history (3+ in a row)
  are skipped. A paste that does not connect is stored after a recorded gap, so no rule is scored
  across it — unless you tick *These rounds follow straight on from my last import*.
- The strip shows round **order but not times**. Imported rooms are marked order-only: Rule C,
  S1–S7, the next-round range forecast, observations and the paper simulation run; clock-minute
  rules (A, B, hourly slots), flight duration and the 7x timing experiment show **Not applicable**.
  Rounds get placeholder times only to keep them in order, and the app shows "time not recorded".
- A few hundred rounds are needed before comparisons mean anything (30 scored forecasts per rule
  minimum; the range model needs 50 earlier rounds).

### Choose parameters on earlier data, then freeze them

```powershell
php artisan lab:calibrate-rule-c 1 --candidates=3,5,10 --until=2026-12-01T00:00:00Z --apply
```

Picks Rule C's horizon N using only rounds before `--until`, then saves it as a **new rule
version** effective from that point. The earlier data is never used to judge the frozen version.

## 3. Android emulator

1. Start an emulator (Android Studio → Device Manager, or `emulator -avd Pixel_10`).
2. Keep `composer lab` running on the host.
3. Run the app:

```powershell
cd mobile
```

```powershell
flutter run
```

The emulator reaches the host at **`http://10.0.2.2:8000`** (the default server address). The
WebSocket host is derived from the same address, port 8080, and the public Reverb app key is
fetched from `/api/v1/settings` at runtime — no keys are compiled into the APK.

**Physical phone:** same Wi-Fi as your computer, then Settings → Server address →
`http://<your-computer-LAN-IP>:8000`. Allow ports 8000 and 8080 through Windows Firewall.

To change the default at build time: `flutter run --dart-define=LAB_API_URL=http://192.168.1.20:8000`.

## 4. Accounts and sign-in

Every lab endpoint requires a signed-in user (Laravel Sanctum bearer tokens).

- **Create an account** on the app's first screen (*New here? Create an account*). The **first
  account on a server becomes the administrator**; later accounts are members.
- **Members** can view everything. **Administrators** can also change settings and rule versions
  and connect operator accounts.
- Set `LAB_REGISTRATION_OPEN=false` in `backend/.env` to close sign-ups once your team has
  accounts (the very first admin account can still be created on an empty server).
- Tokens expire after `SANCTUM_TOKEN_EXPIRATION_MINUTES` (30 days by default). Sign-out revokes
  the token on the server. The app stores the token in Android's encrypted storage and returns to
  the sign-in screen when it expires or is revoked.
- Five failed sign-ins per email and IP lock that combination for a minute.
- WebSocket updates use private channels (`private-lab.stream.{id}`), authorised with the same
  token at `POST /api/broadcasting/auth`.
- Two endpoints stay public by design, each protected another way: the operator OAuth callback
  (one-time `state` value) and pushed feed events (HMAC signature).

This lab account is **not** a betting account; never enter betting-site passwords in the app.

API: `POST /api/v1/auth/register` (`name, email, password, password_confirmation`),
`POST /api/v1/auth/login` (`email, password`), `GET /api/v1/auth/me`, `POST /api/v1/auth/logout`.
Send `Authorization: Bearer <token>` on every other request.

## 5. Acceptance walkthrough

0. On the first screen, create an account (you become the administrator).
1. **Platforms** → Demo → *Demo room 1*. SportPesa shows **Integration unavailable**.
2. **Live** shows the round ID, state, elapsed flight time ("The current flight has lasted…"),
   current multiplier, then the final multiplier + colour + measured duration. The status says
   *Demo feed receiving* — demo data is never labelled Live.
3. When a purple/pink round closes, **Forecasts → Pending** shows e.g.
   *"At least one pink round ends in this minute — during 09:35"* with window
   `09:35:00–09:36:00 (start inclusive, end exclusive)`, before that minute starts.
4. After the window and a 10-second grace period are observed, it moves to **Hit** or **Miss**
   (or **Unscored** if the feed had a gap). Tap it to see triggers and every round in the window.
5. **Results** shows, per rule and variant: triggers, forecasts, hits, misses, unscored, hit rate,
   matched baseline rate and difference in percentage points, plus the verdict.

## 6. What is implemented

### Colours (decimal arithmetic, never floats)
Blue 1.00–1.99x · Purple 2.00–9.99x · Pink ≥ 10.00x. Multipliers are stored as `numeric(12,2)`
and compared with `bcmath`; extra decimals are truncated to the displayed two.

### Timestamps
Provider timestamps (`provider_started_at`, `provider_ended_at`) and arrival timestamps
(`received_*`) are stored separately, in UTC, with milliseconds. Duration =
provider end − provider start for the same round; if either is missing, duration is unavailable.
Display timezone defaults to Africa/Dar_es_Salaam (Settings).

### Forecast experiments (each registered and versioned separately)

| Code | Trigger | Target | Window |
|---|---|---|---|
| A_PURPLE / A_PINK | purple / pink round ends | ≥1 round of same colour | clock minute +3 (one forecast per minute; all triggers kept) |
| B_11X | exactly 11.00x | ≥1 round ≥ 20.00x | clock minute +3 |
| C_BLUE_INDICATORS | 1.43, 1.13, 1.29, 1.49, 1.00, 1.11, 1.12, 1.42 | ≥1 round ≥ 50.00x | next N rounds (N = 5, experimental default); each value reported separately |
| H_PINK_02_03 … H_PINK_55_57 | scheduled hourly | ≥1 pink | minutes 02–03, 08–09, 20–22, 28–30, 38–39, 55–57 (final minute included), Dar es Salaam time saved in the version |
| H_PINK_41_AFTER_QUIET | 38–39 fully observed and pink-free | ≥1 pink | minute 41; baseline uses the same "quiet" condition |
| S1_BALANCED_TWO_BLUES | 6 rounds with exactly 3 blue + 3 purple, then 2 blues | pink next round | next round; blue outcome → 5-round cooldown |
| S2_BLUE_STREAK | blue streak reaches 6, 7, 8 (separate variants) | ≥ 10.00x (researcher-set) | next 1 round (researcher-set) |
| S3_FIVE_PURPLES | purple streak first reaches 5 | strictly > 20.00x | next round (assumption) |
| S4_PPB_5X / S4_PPB_PINK | purple–purple–blue batches | 5.00x / pink | **disabled** until batch boundaries are defined |
| S5_PURPLE_AFTER_TWO_BLUES | 4th consecutive purple, then 2 blues | purple on the 3rd round | exactly that round |
| S5_FALLBACK_ABOVE_4X | …and the 3rd was not purple | strictly > 4.00x on the 4th | exactly that round; "only fallback succeeded" is counted |
| S6_FOUR_PURPLES_RATIO | 4th purple, purple two rounds later | exactly 3 purple + 3 blue | next 6 rounds (count-based) |
| S7_ONE_X_STREAK | many exact 1.00x | researcher-set | **disabled** until threshold/lookback/target/horizon are set |

Rule D (purple trains, blue streaks within a minute, exact-1.00x runs, colour proportions) is
reported as descriptive observations on the Settings screen; no stability threshold is invented.

### Separate timing scorecards
- **Historical flight-duration estimate** — median, middle-50 % range and sample size of earlier
  durations, saved before the next round starts, bound to that round only if verifiable.
  Compared on the same rounds with a feature-based estimate (median after a round of the same
  colour). Mean absolute error in seconds + "inside range" rate. Shows *Insufficient data* or
  *Timing accuracy unavailable* when appropriate.
- **Estimated time of next event above 7x** — second + (second − first) for successive
  qualifying rounds (> 7.00x), scored against the first subsequent qualifying event even if a
  later one lands closer; compared with second + median of previous gap-free intervals. Pairs
  spanning feed gaps are excluded.
- **Next-round range** — SHORT / MEDIUM / FAR probabilities saved before each round. Baseline =
  earlier category frequencies (its top category is the most-frequent baseline). Feature model
  adds last category, streak length and recent volatility (naive Bayes). Reports accuracy, Brier
  score, log loss, FAR precision and calibration bins including the ~70 % band.

A colour or multiplier hit never counts as a timing success; the scorecards are computed from
different tables.

### 1.20x paper simulation (assumptions — the screenshot itself was not available)
100 virtual units, stake the full balance every round, cash out at 1.20x, round down to 0.01,
no skipped rounds, all fully observed 20-round windows (overlapping). Results are shown under both
"exactly 1.20x counts as a win" and "…as a loss". Change these in `config/lab.php → simulation`.

### Honest evaluation
- States: **Pending, Hit, Miss, Unscored**. A match after the window closes stays a Miss.
- Coverage intervals are tracked from event timestamps (heartbeats every 2 s in demo); a window is
  scored only if one continuous interval covers it plus the grace period. Missing data → Unscored.
- Forecasts issued after their window opened are Unscored.
- Rule history only loads rounds that ended before the trigger **and** had arrived by the issue
  time, so later rows in the database cannot leak into features.
- Late events inside an already-scored window re-score it and increment `revision_count`.
- Parameter changes create a new frozen rule version; existing forecasts keep their version,
  target and window. Statistics are reported per version (its own evaluation period).
- Baselines: same target, same room, same period — ordinary fully observed clock windows of the
  same length, or gap-free runs of the same number of rounds.
- Verdict wording: "Worse than baseline", "…but within normal random variation" (±2 standard
  errors), or "insufficient data" below 30 scored forecasts.

### Robustness
Duplicate events (unique event key per stream), job retries (unique forecast/trigger/estimate
keys), reconnects (coverage gaps), out-of-order delivery (start after end still yields duration;
late rounds re-score), missing starts, and round IDs reused across rooms (rounds keyed by stream).

## 7. Live operator integrations

No operator endpoints are hard-coded. SportPesa stays **Integration unavailable** until the
server `.env` is configured with documented values:

**Shared feed** (`SPORTPESA_FEED_MODE=shared_feed`, `SPORTPESA_INGEST_SECRET=...`): the operator
(or a documented adapter you write) pushes events to:

```
POST /api/v1/feeds/sportpesa/events
X-Lab-Signature: sha256=<hex HMAC-SHA256 of the raw body with SPORTPESA_INGEST_SECRET>
```

```json
{"events": [
  {"type": "round_started", "room": "table-7", "round_id": "R1", "provider_ts": "2026-12-02T09:32:40.120Z", "sequence": 1201},
  {"type": "round_tick",    "room": "table-7", "round_id": "R1", "provider_ts": "2026-12-02T09:32:43.000Z", "multiplier": "1.20"},
  {"type": "round_ended",   "room": "table-7", "round_id": "R1", "provider_ts": "2026-12-02T09:32:47.900Z", "multiplier": "14.20", "sequence": 1201},
  {"type": "heartbeat",     "room": "table-7", "provider_ts": "2026-12-02T09:32:50.000Z"}
]}
```

Send heartbeats at least every 15 s while idle so coverage stays continuous. Rooms appear in the
app as soon as events arrive.

**Account-linked** (`SPORTPESA_FEED_MODE=account_linked` plus `SPORTPESA_OAUTH_*`): the app opens
the operator's own sign-in page in the system browser; passwords and OTPs never touch this app.
The server exchanges the code and stores access/refresh tokens **encrypted** in
`platform_connections`. Authorization alone shows *Authorized — waiting for feed events*; the
status becomes **Live** only after fresh, valid events arrive for the selected room.

Secrets live only in the server environment. They are never returned by the API, logged, or
bundled into the Flutter app.

## 8. Tests

```powershell
cd backend
```

```powershell
php artisan test --compact
```

```powershell
cd mobile
```

```powershell
flutter test
```

Backend tests need the Docker PostgreSQL (`aviator_lab_test` database is created by
`docker/postgres-init.sql`). Coverage includes colour boundaries, exact decimal triggers, minute/
hour/day rollover, duplicate triggers and events, incomplete windows, late-arriving events, rule
version changes, future-data leakage, timing experiments, OAuth token storage, signed ingest,
"Live" gating, registration/login/logout, token expiry, login throttling, admin-only actions and
private-channel authorisation.

## 9. What still requires operator access

- Any real SportPesa (or other operator) feed: documentation, credentials, the event delivery
  mechanism and a mapping into the event format above.
- Verifying that operator timestamps are trustworthy enough for duration and clock-minute scoring.
- Production hardening: HTTPS/WSS, a non-development web server, and email verification or
  password reset if accounts are opened beyond a trusted team.
