# Phase 0 - Deployment guide

How to install, run, back up, restore and upgrade the MagicHand AVideo stack. Everything here was
executed on the development host (Windows 11, Docker Desktop, WSL2 backend, Docker VM = 4 vCPU /
~2.8 GiB RAM) unless marked **UNVERIFIED**. Architecture and the reasons behind the choices are in
`docs/architecture/SYSTEM-ARCHITECTURE.md`.

## 1. What gets deployed

| Piece | Source | Pinned to |
|---|---|---|
| AVideo Streamer | official GitHub repo `WWBN/AVideo`, its own `Dockerfile` | tag `v29.10.0`, commit `c9c724b87240d1c579add2bb0d478cdefb9cacf5` |
| AVideo Encoder | official GitHub repo `WWBN/AVideo-Encoder`, its own `Dockerfile` (unmodified) + one layer adding the PHP `pcntl` extension | tag `v8.7.0`, commit `86c8f0d804ad1e0b2ab751eb6b0c39ec08c3cf2c` |
| MariaDB | Docker official image | `mariadb:11.4` |
| memcached | Docker official image | `memcached:1.6-alpine` |
| MagicBusiness plugin | this workspace `plugin/MagicBusiness` | `0.1.0` |

The pins live in `deployment/versions.env` (and are mirrored as defaults in `docker-compose.yml`).
`deployment/scripts/fetch-sources.sh` refuses to continue if a tag does not resolve to the pinned
commit.

## 2. Prerequisites

* Docker Engine 24+ with Compose v2 (verified: Docker 29.6.1, Compose v5.2.0), BuildKit enabled.
* `git`, `bash` (Git Bash on Windows is fine), `curl`.
* Free disk: the images occupy roughly 3.7 GB (Streamer 1.79 GB including its base stage, Encoder 1.54 GB, MariaDB 0.33 GB; the
  PHPUnit image shares the Streamer layers), the first build also fills several GB of build cache (reclaimable with
  `docker builder prune`), and media and database add what you upload (about 155 MB after the Phase 0 runs). Allow 10 GB.
* Free host port **8443** (dev default). Ports 80/443 are deliberately not used: on the verified host
  another project already binds them.
* A Docker VM with >= 2.5 GiB RAM. The stack is limited to ~2.1 GiB in total (see section 8). If
  your VM is smaller, raise it in Docker Desktop settings (this repo never changes Windows/Docker settings).

## 3. First-time install (development)

```bash
# 1. random secrets -> .env (gitignored) and deployment/local-credentials.env (gitignored)
bash deployment/scripts/gen-secrets.sh

# 2. fetch the pinned official sources and build the three images (10-20 min, one time)
bash deployment/scripts/build-images.sh

# 3. local development CA + server certificate  (deployment/certs/, gitignored)
bash deployment/scripts/make-certs.sh

# 4. start everything; the first start runs the official AVideo installer (about 2-4 minutes)
docker compose up -d
docker compose ps            # streamer and encoder become "healthy"
```

Then apply the MagicHand migrations and look: sections 10.1 and 11 (`migrate.php up`, `bash deployment/scripts/apply-branding.sh`).

Patience: a start takes minutes, not seconds. Measured on this host (4-CPU Docker VM shared with other containers):
`docker compose down` followed by `up -d` needed **203 s** until all services reported healthy (`60-persistence.sh`).
Scripts and monitoring must wait for `healthy`, not for "running".

Open <https://localhost:8443/>. The certificate is signed by the local dev CA, so browsers warn until
you trust `deployment/certs/ca.crt` (optional, dev only). Command line check without trusting
anything globally:

```bash
curl --cacert deployment/certs/ca.crt https://localhost:8443/robots.txt
```

* AVideo administrator: user `admin`, password = `SYSTEM_ADMIN_PASSWORD` in `.env`.
* Test member/tutor accounts: `deployment/local-credentials.env` (created by `gen-secrets.sh`; the
  accounts themselves are created by `tests/acceptance/20-accounts.sh`).
* Encoder UI: <https://localhost:8443/Encoder/> (same origin on purpose, see the architecture doc).

### Start / stop / reset

```bash
docker compose up -d                 # start (idempotent)
docker compose stop                  # stop, keep all data
docker compose down                  # remove containers, KEEP volumes (data survives)
docker compose down -v               # DESTROYS database and media volumes - only to start over
docker compose logs -f streamer      # follow logs (PHP errors go to stdout in "docker mode")
```

### Run the plugin tests (the one documented test command)

```bash
bash deployment/scripts/run-tests.sh                     # unit + DB integration
bash deployment/scripts/run-tests.sh --testsuite unit    # unit only
```

Expected: `OK` with the counts of the newest row of the table "Size of the plugin suite over time" in `tests/README.md` (398 tests, 5272 assertions on 2026-12-15;
Phase 0: 76 tests), with PHPUnit 12.5 on PHP 8.5 (throw-away container;
integration tests use scratch databases `mh_test_*` through an account that cannot touch the real databases; 4 to 10 minutes).

### Run the acceptance suite (black-box checks against the running stack)

```bash
bash tests/acceptance/run-all.sh             # 10 stack, 20 accounts, 30 plugin lifecycle (runs the plugin suite), 40 upload->encode->play,
                                             # 50 + 51 playback authorization (regression tests since Phase 1), 80 Phase 1 workflow
                                             # (about 20 minutes; the summary table prints the seconds of every script)
FULL=1 bash tests/acceptance/run-all.sh      # + 15 no-core-modification (byte comparison with upstream, ~4 min),
                                             #   70 backup + restore drill (3-5 min), 60 down/up persistence (~5 min, restarts the stack)
bash tests/acceptance/run-all.sh 20 30       # only some scripts, by number
FORCE_UPLOAD=1 bash tests/acceptance/run-all.sh 40   # upload fresh fixtures instead of re-using them
```

Output goes to `tests/.results/acceptance-<UTC>.log` (gitignored; contains no secrets). The scripts read the
passwords from `.env` / `deployment/local-credentials.env` and never print them. Lines marked `KNOWN` are documented
upstream limitations, not failures.

## 4. How the official installation is used

The first start of the `streamer` container runs `install/cli.php` from the pinned AVideo release
(`deployment/streamer/docker-entrypoint.sh`). That is AVideo's own non-interactive installer: it
creates the schema, the `admin` user (password from `SYSTEM_ADMIN_PASSWORD`), writes
`videos/configuration.php` and then runs `install/installPluginsTables.php` (option 1) which creates
every plugin's tables and enables the default plugins. On later starts the installer is skipped when
`videos/configuration.php` exists, and `install/updatedb.php` applies pending core schema updates.
The Encoder container runs the official Encoder entrypoint, whose `install/cli.php` registers the
Streamer (user `admin`) and creates the Encoder schema in `avideo_encoder`.

Deviations from the official Docker setup are listed in `docs/architecture/SYSTEM-ARCHITECTURE.md`
section 7.

## 5. Development workflow for the plugin

`plugin/MagicBusiness` is bind-mounted **read-only** into the Streamer
(`/var/www/html/AVideo/plugin/MagicBusiness`). Edit files on the host; PHP picks changes up within ~2 s
(`opcache.revalidate_freq=2`). After changing install/migration files:

```bash
docker compose exec streamer php plugin/MagicBusiness/install/migrate.php status
docker compose exec streamer php plugin/MagicBusiness/install/migrate.php up
docker compose exec streamer php plugin/MagicBusiness/install/migrate.php down 1   # rollback latest
```

Enable/disable the plugin in the AVideo admin UI (Plugins) or via the admin endpoints exercised by
`tests/acceptance/30-plugin-lifecycle.sh`. No AVideo core file is touched: the AVideo tree comes from the image.

Line endings: every file executed in a container must be LF. `.gitattributes` enforces it; if you edit
on Windows with a tool that writes CRLF, run `bash deployment/scripts/normalize-eol.sh`.

## 6. Production deployment (design; the Phase 0 acceptance was done in dev)

The same `docker-compose.yml` is the production definition. Differences (all environment-level):

1. **Hostname and TLS.** Set in `.env`: `PUBLIC_HOST=tv.example.com`, `PUBLIC_HTTPS_PORT=443`,
   `BIND_ADDRESS=0.0.0.0`; create a DNS A record. Provide a real certificate at
   `deployment/certs/server.crt` + `server.key` (full chain in `server.crt`) instead of running
   `make-certs.sh`: either your CA, or Let's Encrypt. The official AVideo image already contains
   `certbot` (`python3-certbot-apache`); using it behind this compose file is **UNVERIFIED** - the simplest
   verified-by-design alternative is to obtain the certificate on the host (certbot standalone / DNS-01 /
   your load balancer) and mount it, renewing with `docker compose restart streamer`. Keep `server.key` at mode 600: only Apache's master
   process, which runs as root in the container, has to read it (review fix A9; `make-certs.sh` now creates it that way).
2. **Secrets.** Run `gen-secrets.sh` on the server, keep `.env` mode 600, back it up in a secret
   manager. Compose passes secrets as environment variables (visible to anyone who can run
   `docker inspect`); for stricter setups move them to Docker/Swarm secrets or a secret manager (not done in Phase 0).
   **Rotation** of `DB_MYSQL_PASSWORD`, `SYSTEM_ADMIN_PASSWORD` and `MH_PAYSIM_SECRET` on a running stack:
   `bash deployment/scripts/rotate-secrets.sh` (updates MariaDB, the admin hash in AVideo and the Encoder, both
   `configuration.php` files and `.env`, then recreates streamer + encoder; prints no value).
   **Known leak path, closed for our scripts:** in the PHP CLI, `$_SERVER` holds the whole container environment and
   AVideo core logs `$_SERVER` verbatim when a call is slow (e.g. `clearCache()` waiting on the Live stats service).
   Every MagicBusiness CLI script (`install/{branding,job,migrate}.php`) therefore requires `install/cli-env.php`
   first, which drops secret-named keys from `$_SERVER`/`$_ENV` (`getenv()` still works). Any other ad-hoc
   `docker compose exec streamer php ...` that loads AVideo can still print them on a slow call; require
   `plugin/MagicBusiness/install/cli-env.php` first there too. Web requests are not affected (Apache does not
   pass the container environment into `$_SERVER`).
3. **Do not publish the database.** It is not published by default; keep it that way.
4. **Resource limits.** Raise `*_MEM_LIMIT` and `STREAMER_MAX_WORKERS` for the real hardware; set the
   Encoder `concurrent` value in `/var/www/html/videos/configuration.php` of the Encoder volume if you
   want parallel encodes (default 1).
5. **Storage.** `streamer_videos` holds all media. On a server use a dedicated disk/volume driver or
   bind mount on a fast local disk; AVideo's storage plugins (S3/B2/FTP/CDN) are separate
   plugins and **UNVERIFIED** here. Size for original + HLS + MP4 renditions.
6. **Hardening to do before launch** (see `docs/architecture/SECURITY-DESIGN.md`): firewall (only 80/443 in),
   a real certificate (HSTS, `ServerTokens Prod` and the other response headers are sent by our Apache configuration since review fix A2, item 8 below),
   the vhost rules that close the direct-media gaps
   (`AVIDEO-INTEGRATION.md` section 5), log shipping, backups off-host and encrypted, fail2ban or equivalent on
   the login endpoints, a reverse proxy/WAF if desired.
7. **Scaling the Encoder.** A separate Encoder host is possible only if its URL resolves to a **public** IP
   (the Streamer's SSRF guard rejects private addresses) - not built or tested.
8. **Security response headers (review fix A2).** The Streamer's Apache sends `Server: Apache` (no version), `X-Content-Type-Options: nosniff`,
   `X-Frame-Options: SAMEORIGIN`, `Referrer-Policy: strict-origin-when-cross-origin`, `Content-Security-Policy-Report-Only` and, over HTTPS,
   `Strict-Transport-Security: max-age=31536000` (details and limits: `docs/architecture/SECURITY-DESIGN.md` section 7.4). Consequences to know:
   * **HSTS only works over a certificate the browser trusts** and is remembered per host name for a year, not per port. With the
     development CA it is ignored by browsers that do not trust it; in a browser that trusts it, `localhost` becomes HTTPS-only (clear it in
     the browser's HSTS settings if other local HTTP servers on `localhost` stop answering). On a production host this is what you want.
     There is no `includeSubDomains` and no `preload`: add them yourself only when every subdomain serves HTTPS and you accept that the
     preload list is hard to leave.
   * **`X-Frame-Options: SAMEORIGIN` stops other sites from embedding your videos** (AVideo's embed code, an iframe of `/videoEmbeded/...`). To allow
     it, add to `deployment/streamer/apache/app-common.conf.tmpl`, after the headers block:
     `<LocationMatch "^/videoEmbeded/"> Header always unset X-Frame-Options </LocationMatch>` (and the matching `frame-ancestors` source in the CSP when it is enforced).
   * **The CSP is report-only.** Enforcing it is a later, deliberate step (SECURITY-DESIGN 7.4).
   * The headers are rendered when the Streamer starts: after pulling this change run `docker compose up -d` (the compose file now also mounts
     `vhost.conf.tmpl`); `restart` is enough for later edits of the two templates. Then restart the Encoder if `/Encoder/` answers 503.

## 7. Backup and recovery

What is stateful: MariaDB (`avideo`, `avideo_encoder`), the `streamer_videos` volume (contains
`configuration.php` with the DB password and salts, uploads, encoded media, caches, logs) and the
`encoder_videos` volume (Encoder configuration, work files). Also `.env` and `deployment/certs/`.

```bash
bash deployment/scripts/backup.sh            # hot backup: consistent DB dump + volume archives
bash deployment/scripts/backup.sh --cold     # stops streamer/encoder first (fully consistent media)
# -> deployment/backups/<UTC timestamp>/{db.sql.gz,streamer_videos.tgz,encoder_videos.tgz,MANIFEST.txt}

bash deployment/scripts/restore.sh deployment/backups/<timestamp> --yes   # DESTRUCTIVE
```

* The archives contain secrets: encrypt them and keep them off the host (e.g. `age`, `gpg`). `.env` is not
  included on purpose; store it separately.
* Recovery on a new host: install Docker, clone this repo, restore `.env` (same DB passwords), run
  `build-images.sh`, `make-certs.sh` (or install the real certificate), `docker compose up -d db`, then
  `restore.sh <backup> --yes`.
* The MariaDB dump is `--single-transaction`, so a hot backup is consistent for InnoDB data; media files
  written during the backup may be missing from the archive (use `--cold` for a strict snapshot).
* **Restore drill (non-destructive, executed):** `bash deployment/scripts/verify-backup.sh deployment/backups/<timestamp>`
  checks the archive checksums, loads `db.sql.gz` into a throw-away MariaDB container (random password, no published
  port, removed at the end), compares row counts of the key tables with the live database (Phase 1: also the money tables
  of MagicBusiness, the number of `mh_` tables and append-only triggers, and that the restored ledger still refuses an
  edit) and compares one restored media file with the live file by SHA-256. `tests/acceptance/70-backup-drill.sh` runs `backup.sh` and then this
  drill; results are in `docs/phase-0/ACCEPTANCE-REPORT.md`. Run the drill right after the backup: any change of the
  live data in between is (correctly) reported as a row-count difference. It needs a reasonably idle Docker VM: the official
  MariaDB image gives up after 30 s when its temporary init server is slow, so the drill retries the scratch start up to three
  times and then fails with an "environment problem" message instead of a verdict on the backup.
* **`restore.sh` itself was not executed** in Phase 0: it replaces the live databases and volumes, so it was not run
  against the only copy of the data. Its database half is exactly what the drill performs on a scratch server;
  its volume half (extract the two `.tgz` into empty volumes) is only checked for archive readability.
  Treat a full `restore.sh` rehearsal on a spare host as a Phase 1 pre-launch task.

## 8. Resource budget on the 2.8 GiB VM

Hard container limits: db 400 MiB, streamer 900 MiB, encoder 700 MiB, memcached 96 MiB (sum 2.1 GiB;
typical idle usage is far lower, measured numbers are in the acceptance report). Other projects share the
same Docker VM on the verified host (about 500 MiB), which is why the limits are strict and the
encoder runs one job at a time. Out-of-memory kills show as container restarts
(`docker inspect -f '{{.State.OOMKilled}}' <container>`).

## 9. Upgrading AVideo / the Encoder

1. Read the release notes of the new tag; choose it (`AVIDEO_REF`/`AVIDEO_COMMIT` and/or `ENCODER_REF`/`ENCODER_COMMIT` in `deployment/versions.env`, `AVIDEO_VERSION`/`ENCODER_VERSION` in `.env`).
2. `bash deployment/scripts/backup.sh --cold`.
3. Delete `vendor-src/<repo>` (so `fetch-sources.sh` re-clones) and run `bash deployment/scripts/build-images.sh`.
4. `bash deployment/scripts/run-tests.sh --testsuite unit` - `AvideoContractTest` fails when a hook MagicBusiness relies on changed.
5. `docker compose up -d`: the Streamer entrypoint runs `install/updatedb.php`; the Encoder applies its own DB updates (`update/` scripts) when opened as admin (**UNVERIFIED** for automatic application on container start - check the Encoder admin page after upgrading).
6. `bash deployment/scripts/apply-branding.sh check`: an upgrade can reset a plugin option or the stock favicon; if it reports a difference run
   `bash deployment/scripts/apply-branding.sh` and open the home page, a watch page and a portal page (section 11).
7. Run `tests/acceptance/run-all.sh`.

Rollback: `docker compose down`, restore the backup (section 7) and the previous image tags.

## 10. Phase 1 additions (MagicBusiness business core)

Operational notes for the member and business core. The reasoning is in `docs/architecture/SYSTEM-ARCHITECTURE.md` section 9.

1. **Schema.** After pulling a version, apply the migrations: `docker compose exec streamer php plugin/MagicBusiness/install/migrate.php up`
   (idempotent; `status` shows what is applied; `down N` rolls back using the `.down.sql` files). Take a backup first
   (`bash deployment/scripts/backup.sh`); the live database was dumped to `deployment/backups/` (gitignored) before the first Phase 1 migration.
   The database account needs the `TRIGGER` privilege (append-only ledger, audit log and referral triggers) and, with binary logging on and no
   `SUPER` privilege, `log_bin_trust_function_creators=1`. The backup includes the `mh_*` tables and their triggers (the restore drill
   `70-backup-drill.sh` proves it: all 23 tables and all 8 triggers come back, and the restored ledger still refuses an edit). The triggers
   carry the DEFINER of the account that ran the migrations (the application account) and MariaDB checks that account's rights whenever a
   trigger fires, so restore into a server where the application account exists with its rights (the official image creates it from
   `MARIADB_USER`); without it every write to the append-only tables fails closed with error 1449 or 1142.
   AVideo records which plugin version it has "updated" in its own `plugins` table; that record changes only when an administrator runs
   AVideo's update action (Plugins, MagicBusiness, update), which also runs the plugin's `updateScript()` (the same migrations). After replacing
   the plugin files with a new version, run that action once (or the `pluginRunUpdateScript` call used by `tests/acceptance/30-plugin-lifecycle.sh`),
   otherwise AVideo keeps showing the old version and script 30 reports it (observed in the first Phase 1 run: the live site was migrated with
   `migrate.php up`, the registry still said 0.1.0, and the next run of script 30 passed after its section 5 had run the update action).
2. **Web-server rules.** `deployment/streamer/apache/app-common.conf.tmpl` carries the media protection rules (K3 to K6) and the
   `Cache-Control: no-store` rule for the portal paths. It is bind-mounted and rendered at container start, so a change needs
   `docker compose restart streamer encoder` (the Encoder shares the Streamer's network namespace and answers 503 on `/Encoder/` until it is restarted).
   The entrypoint runs `apachectl configtest` and refuses to start on a bad configuration.
3. **Scheduler.** The Streamer's cron runs AVideo's Scheduler every minute, which calls the plugin's `executeEveryMinute()` (commission
   maturity, order expiry). If the Scheduler plugin is deactivated or cron stops, commissions never become available; the admin
   dashboard warns when the last run is older than five minutes, and the admin action `run_maintenance` runs the job by hand.
4. **Settings in `.env`** (see `.env.example`): `MH_ENV` (`production` on a production host; **unset also means production**),
   `MH_DEV_PAYMENT_SIMULATOR` and `MH_PAYSIM_SECRET` (development only, must be 0 in production; the plugin refuses the simulator and the
   playback probe unless `MH_ENV=development` AND the flag is 1, so a flag copied from a development `.env` cannot switch them on),
   `MH_DEV_PLAYBACK_PROBE` (development only), `MH_STRIPE_SECRET_KEY` and `MH_STRIPE_WEBHOOK_SECRET` (empty until the owner supplies
   them; several webhook secrets may be listed for rotation), `MH_INTERNAL_ADDRESSES` (set it when a reverse proxy on the same host forwards public traffic).
   Generate the file with `bash deployment/scripts/gen-secrets.sh --production` on a production host (the default, without the flag, writes a
   DEVELOPMENT `.env` and says so when it is written). After editing `.env` run `docker compose up -d` so the Streamer is recreated with the new
   environment (`restart` keeps the old one).
   Business settings (default currency HKD, hold period 7 days, minimum payout HKD 50.00, open payout cap 3, commission default 30 percent) are in the admin portal, page `settings`.
5. **Stripe go-live checklist** (UNVERIFIED until done): create the keys in the Stripe dashboard yourself (this project never creates provider
   accounts or enters credentials), put them in `.env`, register the webhook endpoint
   `https://<host>/plugin/MagicBusiness/Controllers/webhook.json.php?provider=stripe` with the events checkout.session.completed, checkout.session.async_payment_succeeded,
   checkout.session.async_payment_failed, checkout.session.expired and charge.refunded, run a test-mode purchase and refund, compare the ledger with the Stripe dashboard (reconciliation page).
6. **Production hardening that Phase 1 does not do for you:** real certificate and HSTS, separate Encoder database account (S7), the stock plugin
   recommendations in `docs/architecture/AVIDEO-INTEGRATION.md` 9.5, removal of the Phase 0/1 test accounts, rotation of the generated secrets.
7. **Acceptance runs write to the live development database** (users `mhp1...`, videos, orders and ledger entries; the ledger is append-only):
   run `tests/acceptance/80-phase1-workflow.sh` on a development stack only.

## 11. Frontend branding (the MagicHand look)

Full description: `docs/frontend/THEME.md`. Operational summary:

1. **Apply** (fresh stack: after the installer has run and MagicBusiness is enabled; an upgrade; a change under `plugin/MagicBusiness/assets/brand/`):
   `bash deployment/scripts/apply-branding.sh`. It is idempotent (a second run reports `0 change(s)`); `bash deployment/scripts/apply-branding.sh check`
   writes nothing and exits 1 when the stack differs from the plan. It writes the same rows and files AVideo's admin screens write
   (`configurations` row, `videos/userPhoto/logo.png`, `videos/favicon.png`/`.ico`, a few Gallery / CustomizeAdvanced / MobileManager options) and then
   flushes AVideo's caches. Values the owner may edit later (site description, meta keywords, twitter handle) are written only while they are empty or still
   AVideo's stock text.
2. **Stylesheet and footer** need no step: `MagicBusiness::getHeadCode()` / `getFooterCode()` serve them (`plugin/MagicBusiness/assets/css/theme.css`).
   The plugin is bind-mounted, so an edit is live at once. Kill switch (stock AVideo look again, nothing else changes): admin, Plugins, MagicBusiness,
   option "MagicHand look" off, or `docker compose exec -u www-data streamer php plugin/MagicBusiness/install/branding.php theme-off` (`theme-on` reverses it).
3. **Backups** already contain everything: the settings are rows of the `avideo` database and the logo/favicon files live in the `streamer_videos` volume
   (`videos/userPhoto/`, `videos/favicon.*`). After a restore into an empty stack run the script once to be sure (it only reports `unchanged` when nothing is missing).
4. **Regenerating the PNG/ICO brand files** (only when `docs/brand/*.svg` change): `bash deployment/scripts/build-brand-assets.sh`
   (renders them in the official Playwright container; nothing is installed on the host).
5. **Screenshots**: `bash tests/visual/run-capture.sh before|after` (official Playwright image, development CA trusted inside the container only).
   The first run pulls the image (about 2 GB); the container is removed after each run.
