# MagicHand - System Architecture (Phase 0 baseline, extended in section 9 for Phase 1)

Status: Phase 0 (infrastructure and reconnaissance). Everything below describes what was actually
built and verified; items that were not verified are marked **UNVERIFIED**.
Pinned upstream: AVideo Streamer `v29.10.0` (commit `c9c724b87240d1c579add2bb0d478cdefb9cacf5`),
AVideo-Encoder `v8.7.0` (commit `86c8f0d804ad1e0b2ab751eb6b0c39ec08c3cf2c`).

## 1. Principle

MagicHand is **AVideo (unmodified) + one independent plugin, `MagicBusiness`**. AVideo owns
accounts, videos, encoding, HLS/MP4 delivery and the native permission checks. MagicBusiness owns
everything MagicHand-specific (roles, commerce, entitlements, ledger, payouts) in its own `mh_*`
tables, and talks to AVideo only through verified plugin hooks and public classes. No AVideo core
file and no third-party plugin is modified (verified: the Streamer image contains the exact
`git archive` of the pinned tag; only `plugin/MagicBusiness` is bind-mounted from this workspace).

```text
 Browser / API client
        |  https://localhost:8443/            (dev origin; production: https://tv.example.com/)
        v
 +------------------ container: streamer (owns the network namespace) ------------------+
 | Apache (mod_php, prefork, mod_ssl, mod_xsendfile, mod_proxy)                           |
 |   :8443 TLS  --> AVideo PHP application  (AVideo v29.10.0)                             |
 |   :80 (internal only) --> same app, used by AVideo "docker mode" self-requests         |
 |   /Encoder/  --reverse proxy--> 127.0.0.1:8002 ------------+                           |
 | cron (www-data): plugin/Scheduler/run.php every minute      |                          |
 | plugin/MagicBusiness  (bind mount, read-only)               |                          |
 +-------------------------------------------------------------|--------------------------+
 +------------------ container: encoder (network_mode: service:streamer) ----------------+
 | Apache :8002 (plain HTTP, only reachable through the proxy above)                       |
 | AVideo-Encoder v8.7.0: queue + FFmpeg workers (concurrency 1) + monitor cron           |
 +-----------------------------------------------------------------------------------------+
        |  mysqli                                        |  sessions
        v                                                v
 +-------------- container: db --------------+   +-- container: memcached --+
 | MariaDB 11.4: avideo, avideo_encoder      |   | PHP sessions (official     |
 | (+ mh_test_* scratch DBs for tests only)  |   | AVideo image requirement)  |
 +-------------------------------------------+   +----------------------------+
 volumes: db_data, streamer_videos (config + media + cache + logs), encoder_videos
```

## 2. Services

| Service | Image (local tag) | Built from | Limit | Publishes | Persistent data |
|---|---|---|---|---|---|
| `streamer` | `magichand/avideo-streamer:v29.10.0` | official AVideo `Dockerfile` (unmodified, as `-base`) + `deployment/streamer` layer | 900 MiB | `127.0.0.1:8443` | volume `streamer_videos` -> `/var/www/html/AVideo/videos` |
| `encoder` | `magichand/avideo-encoder:v8.7.0` | official AVideo-Encoder `Dockerfile` (unmodified, as `-base`) + one layer that installs the PHP `pcntl` extension (`deployment/encoder/Dockerfile`); config is mounted, not baked: `ports.conf`, `magichand-encoder.conf`, `99-magichand.ini`, entrypoint wrapper | 700 MiB | none (shares `streamer`'s namespace) | volume `encoder_videos` |
| `db` | `mariadb:11.4` | Docker official image | 400 MiB | none | volume `db_data` |
| `memcached` | `memcached:1.6-alpine` | Docker official image | 96 MiB | none | none |
| `tests` (profile `test`) | `magichand/avideo-tests:v29.10.0` = the Streamer image + a locked PHPUnit 12.5 in `/opt/phpunit` (`deployment/tests/`) | - | - | none | none |

Software versions measured in the running containers: Streamer: Ubuntu, Apache 2.4.66 (prefork + `mod_php`), PHP 8.5.4,
FFmpeg 8.0.1, extensions `memcached`, `mysqli`, `pcntl`, `gd`, `curl`, `mbstring`; Encoder: PHP 8.2 (Apache),
FFmpeg 7.1.5, `pcntl` added by our layer; MariaDB 11.4. PHP sessions live in memcached (the official image appends
`session.save_handler = memcached` to Apache's `php.ini`).

Not deployed on purpose: the official `live` service (nginx-rtmp live streaming; out of MagicHand
scope), phpMyAdmin, YPTSocket websocket server (**UNVERIFIED** impact: AVideo pages work without it;
notifications that rely on the socket are inactive).

## 3. The URL pitfall and how it is solved

AVideo's Streamer and Encoder call each other by URL, and the browser loads media from the Streamer
URL, so the configured site URLs must resolve and be reachable **identically from the host browser
and from inside the containers**. Three concrete constraints were found in the source:

1. `objects/aVideoEncoder.json.php::downloadVideoFromDownloadURL()` makes the **Streamer pull** the
   encoded files from the Encoder (`downloadURL = Encoder webSiteRootURL + path`, built in the
   Encoder's `Encoder::sendFile()`), guarded by `objects/functions.php::isSSRFSafeURL()`.
2. `isSSRFSafeURL()` rejects `localhost`, loopback and every private range (10/8, 172.16/12,
   192.168/16 ...) **unless the URL is same-origin (host AND port) with the Streamer's
   `webSiteRootURL`** (short-circuit at the top of the function).
3. In "docker mode" (`/var/www/docker_vars.json` present) `url_get_contents()` rewrites same-origin
   self requests to `http://localhost/`, i.e. port 80 of the Streamer's own Apache.

Decision (ADR-1): publish **one origin** `https://<PUBLIC_HOST>:<PUBLIC_HTTPS_PORT>/` with the
Streamer at `/` and the Encoder at `/Encoder/` (the same layout as the official bundled setup), but
keep the Encoder in its **own container**:

* the Encoder container joins the Streamer container's network namespace (`network_mode:
  "service:streamer"`), so `localhost:8443` is the same Apache for the browser (published port),
  for the Streamer and for the Encoder;
* the Streamer's Apache reverse-proxies `/Encoder/` to the Encoder's internal HTTP port 8002
  (`deployment/streamer/apache/app-common.conf.tmpl`), which makes the Encoder same-origin and
  therefore acceptable to the SSRF guard;
* TLS terminates at the Streamer's Apache with a local dev CA (`deployment/scripts/make-certs.sh`);
  the CA is trusted inside both containers.

Rejected alternatives: `host.docker.internal` (maps to the changing LAN IP and forces publishing on
0.0.0.0), `*.localhost` names (libcurl resolves them to loopback itself), a hosts-file entry (needs
Windows administrator changes), separate Encoder host/port (blocked by the SSRF guard on private
IPs), the official bundled Encoder-in-the-Streamer-container (violates the separate-service
requirement and makes resource limits impossible).

Production: use a real FQDN with public DNS and `PUBLIC_HTTPS_PORT=443`; the same compose file
works unchanged (see `docs/phase-0/DEPLOYMENT.md`). A remote Encoder on a **public** IP is also
accepted by the SSRF guard (different topology, not built).

## 4. Background processing

| Job | Where | How |
|---|---|---|
| AVideo scheduler (releases, notifications, plugin `executeEveryMinute`) | Streamer | `cron` as `www-data`: `php plugin/Scheduler/run.php` every minute (official crontab line, run as `www-data` instead of root) |
| Encoding queue | Encoder | DB-backed queue; one worker at a time (`$global['concurrent'] = 1`); FFmpeg as child processes |
| Encoder monitor (stuck jobs, alerts) | Encoder | `install/installCron.php` writes `/etc/cron.d/avideo-encoder-*`; started by the official entrypoint |
| MagicBusiness | Streamer | Phase 1: `executeEveryMinute()` through the Scheduler: commission maturity, order expiry, rate-limit purge (section 9) |

## 5. MagicBusiness architecture (target, enforced by the skeleton)

```text
 AVideo hooks / HTTP entry points (thin)  ->  Controllers  ->  Services  ->  Models / Objects (mh_* tables)
                                                                  |
                                                       AVideo adapter (only place that calls AVideo classes)
```

* Entry points: plugin class hooks (`userCanWatchVideo`, `xsendfilePreVideoPlay`, `onUserSignup`,
  `onEncoderNotifyIsDone`, ...), `Controllers/*.json.php`, API methods `API_get_*`/`API_set_*`.
* Authorization is re-checked server-side inside every controller/service; views never decide.
* Own tables only (`mh_` prefix, unit-tested), UTC timestamps, versioned migrations with checksums and
  rollback (`Services/Migrator.php`), no foreign keys into AVideo tables.
* Own CSRF token (`Services/Csrf.php`): AVideo's `globalToken` is not session-bound (see
  `SECURITY-DESIGN.md`).
* Logging through AVideo's `_error_log` after `Services/Redactor.php`.

## 6. Resource budget (Docker VM: 4 vCPU, ~2.8 GiB RAM, shared with other containers)

See the measured numbers in `docs/phase-0/ACCEPTANCE-REPORT.md` ("Resources"). Design choices:
single MariaDB instance (two schemas) with `innodb_buffer_pool_size=128M` and `performance_schema=OFF`;
Apache prefork limited to 10 workers; PHP `memory_limit=256M`; Encoder concurrency 1; memcached 48 MiB;
hard `mem_limit` on every container so a runaway process cannot take the VM down.

## 7. Deviations from the official AVideo Docker setup

| Official (`docker-compose.yml` / `deploy/apache/docker-entrypoint` at v29.10.0) | MagicHand | Reason |
|---|---|---|
| Encoder cloned from the Encoder's default branch at container start and run **inside** the Streamer container | Separate, pinned Encoder service | requirement: separate services; reproducibility |
| Whole checkout bind-mounted (`./:/var/www/html/AVideo`) | Image contains the pinned source; only `plugin/MagicBusiness` and named volumes are mounted | Windows bind mounts are slow; immutable code |
| Two MariaDB containers (`mariadb:latest`) with 4-10 GB reservations | One `mariadb:11.4`, two schemas, 400 MiB limit | 2.8 GiB VM; pinned version |
| `live` (nginx-rtmp) service | omitted | live streaming out of scope |
| `User_Location` install.zip extracted (213 MB SQL import) | not extracted | not needed; plugin tolerates absence |
| Self-signed 4096-bit cert generated at every start; HTTPS on 443 | local CA + leaf cert, configurable port (8443 in dev) | host port 443 is taken on this machine; trust model |
| Crontab installed for `root` | installed for `www-data` | files created by cron must be writable by the web server |
| Entrypoint ends with an interactive `bash` | removed | non-interactive container |
| `Options Indexes` in the Apache vhost | `-Indexes` | no directory listings (verified: `/videos/`, `/plugin/` answer 403) |
| Encoder image without `pcntl` | `pcntl` PHP extension added (one `docker-php-ext-install` layer) | without it `Encoder::exec()` falls back to a path that injects `-user_agent` and FFmpeg 7.1 rejects it for local files (exit 8); verified link by link in `CODEBASE-RECONNAISSANCE.md` section 3 |
| Encoder PHP without `php.ini` (development defaults) | `99-magichand.ini` mounted: `display_errors=Off`, deprecations not shown | PHP 8.2 "Deprecated" notices otherwise corrupt JSON responses and drop session cookies |
| `.ts` served as `text/vnd.trolltech.linguist` (Ubuntu `mime.types`) | `AddType video/mp2t .ts` in `app-common.conf.tmpl` | players reject the wrong type; verified `video/mp2t` |
| Encoder reachable on its own HTTPS host/port | plain HTTP `:8002` inside the shared namespace, exposed only via the Streamer's `/Encoder/` proxy | same-origin requirement of the SSRF guard (section 3) |
| MariaDB account | one account `avideo` for both schemas (as in the official stack) + restricted `mh_test` | see `SECURITY-DESIGN.md` S7 (split the Encoder account in Phase 1) |

## 8. Known platform limitations that shape the architecture

| Limitation | Effect | Where documented |
|---|---|---|
| HLS key route needs the paid VideoHLS plugin (absent) | Encoder-produced HLS is AES-128 encrypted but cannot be decrypted by any player: **MP4 progressive is the working delivery** | `CODEBASE-RECONNAISSANCE.md` section 3, `AVIDEO-INTEGRATION.md` section 6 |
| Encoder format 29 (`inputHLS`) crashes on v8.7.0; format 30 "Dynamic HLS" works | use `inputAutoHLS=true` if HLS is ever needed | same |
| Static media has no per-request ACL; the file hook can be skipped with `?ignoreXsendfilePreVideoPlay=1` | closed in Phase 1 by web-server rules K3 to K6 and the Entitlement Service | `AVIDEO-INTEGRATION.md` sections 5 and 9 |
| Entitlement verdicts are cached (600 s per session, 60 s anonymous) | revocation latency on the page/API path | same |
| `Server:` header showed the OS | closed 2026-12-15 (review fix A2): the header is `Apache` | `SECURITY-DESIGN.md` S13 and section 7.4 |

## 9. Phase 1 additions (member and business core)

Status: implemented and exercised against the live stack by `tests/acceptance/80-phase1-workflow.sh`; the module list, the
tests and the open items are in `docs/phase-1/PROGRESS.md` and `docs/phase-1/ACCEPTANCE-REPORT.md`.

```text
 browser ---> Apache (K3-K6 rules, no-store rule) ---> AVideo (core, unmodified) ---> plugin hooks ---> MagicBusiness Services
    |                                                                                        ^
    +--> plugin/MagicBusiness/view/{member,tutor,admin}/index.php --> Controllers/Portal/* --+   (Portal::handle: auth, role,
    +--> plugin/MagicBusiness/Controllers/webhook.json.php?provider=...  (signature, no session)   Origin+CSRF, limits, audit)
    +--> plugin/MagicBusiness/Controllers/ref.php?code=...               (referral cookie)
 cron (Streamer container, every minute) --> AVideo Scheduler --> MagicBusiness::executeEveryMinute() --> Maintenance
```

| Part | Where | Notes |
|---|---|---|
| Hooks | `MagicBusiness.php`, `Services/Hooks.php`, `Services/MediaGuard.php` | `userCanWatchVideo`, `xsendfilePreVideoPlay`, `userCanUpload`, `onUserSignup`, `executeEveryMinute`; every one fails closed (an exception denies) |
| Entitlement Service | `Services/EntitlementService.php` | one decision function for both playback hooks, the API and the portals; replaces the Phase 0 `PlaybackProbe`, which stays as a development-only wiring probe |
| Commerce | `CatalogService`, `OrderService`, `MembershipService`, `PaymentService`, `Services/Payments/*` | only `PaymentService` can mark an order PAID or REFUNDED, and only from a verified provider event |
| Money | `Ledger`, `CommissionService`, `MaturityService`, `PayoutService`, `Reconciliation`, `Reports` | append-only double-entry ledger in integer minor units; commission snapshot per sold item; pending to available after the hold period; payouts reserve available balance |
| People | `RoleService`, `Roles`, `Actor`, `TutorService`, `ReferralService` | roles resolved from the database on every request; the only places that construct an `Actor` are `Roles` and `ReferralService` (a static test enforces it) |
| Portals | `Controllers/Portal/*`, `view/*/index.php` | one `Portal` base class, three portals; JSON and HTML renderings of the same page data |
| Foundation | `Db`, `Migrator`, `Csrf`, `RateLimiter`, `AuditLog`, `Redactor`, `Logger`, `Settings`, `Clock` | the services work on the plugin's own tables and read AVideo data through `AvideoGateway`/`SqlAvideoGateway`; AVideo classes are touched by the plugin class, the front controllers (session user, page layout, session-cache purge) and the logger |

Deployment changes made for Phase 1 (all in our own configuration; no core or third-party file is modified):

* `deployment/streamer/apache/app-common.conf.tmpl`: media protection rules K3 to K6 (see `AVIDEO-INTEGRATION.md` section 9) and a
  `Cache-Control: no-store` rule for `/plugin/MagicBusiness/(view|Controllers)/`, because AVideo's own `.htaccess` replaces the header
  that PHP sends with `max-age=1, private, must-revalidate`. The template is bind-mounted and rendered when the Streamer starts.
  **Operational note:** the Encoder container shares the Streamer's network namespace, so after `docker compose restart streamer`
  the Encoder must be restarted too (`docker compose restart encoder`); otherwise `/Encoder/` answers 503.
* `.env`/`docker-compose.yml`: `MH_ENV` (`development` | `production`; unset = production), `MH_DEV_PAYMENT_SIMULATOR` and `MH_PAYSIM_SECRET`
  (development payment simulator), `MH_STRIPE_*` (empty in development), `MH_DEV_PLAYBACK_PROBE`, `MH_INTERNAL_ADDRESSES`. The simulator and the
  probe run only with `MH_ENV=development` AND their own flag (`Services/Environment.php`); `.env.example` has `MH_ENV=production` and both flags 0.
* The database account of the plugin needs the `TRIGGER` privilege (append-only triggers).

Background processing: `MagicBusiness::executeEveryMinute()` runs through AVideo's Scheduler (the container's cron every minute)
and calls `Maintenance`: matures commissions whose hold period ended, expires stale pending orders, purges old rate-limit rows
and records the time of its last run (the admin dashboard warns when it is older than five minutes). The administrator action
`run_maintenance` runs the same job on demand. GET requests never write.
