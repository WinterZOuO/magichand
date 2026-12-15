# Phase 0 - Acceptance report

**Verdict: Phase 0 is accepted.** All ten acceptance criteria of `docs/MASTER-PROMPT.md` ("Phase 0 Acceptance Criteria")
are demonstrated on the running stack and no check fails in the final runs (section 1: the first full run reported two
failures, both defects of the test scripts, which were fixed and re-run). Two items need the reader's attention:

* **BLOCKED:** playback in a real browser. The host does not trust the local development CA, and the project does not
  bypass certificate warnings or change a trust store without approval. Playback was proven at protocol level
  (status codes, content types, ranges) and by decoding the media with FFmpeg over the public HTTPS URL (section 7).
* **KNOWN (upstream):** the Encoder's HLS output is AES-128 encrypted and its key route belongs to the paid `VideoHLS`
  plugin, which is not installed, so **HLS cannot be played; progressive MP4 is the verified delivery format**.
  The playback-permission hook does cover direct MP4 and HLS-playlist URLs but has documented gaps (section 6).
  None of these requires editing AVideo.

## 1. Method, legend, environment

* **Evidence** comes from black-box scripts in `tests/acceptance/` run against the live stack, plus the plugin's own
  PHPUnit suite. Every run writes one log, `tests/.results/acceptance-<UTC>.log` (gitignored, contains no secrets). The
  excerpts in section 4 are trimmed copies of these logs and say which run they come from. Re-run any time:
  `bash tests/acceptance/run-all.sh` (add `FULL=1` for the heavy and disruptive scripts).

  | Run | Command (all 2026-12-03, UTC) | Result |
  |---|---|---|
  | A, 17:39 (`acceptance-20261203T173933Z.log`) | `FULL=1 bash tests/acceptance/run-all.sh` (10 15 20 30 40 50 51 70 60) | 10, 15, 20, 30, 40, 50, 60 PASS; **51 and 70 FAIL (test-script defects, below)** |
  | B, 18:28 (`...T182815Z.log`) | `FORCE_UPLOAD=1 bash tests/acceptance/run-all.sh 20 40 51 70` after the fixes: fresh uploads and encodes, fresh registration | 20, 40, 51, 70 PASS |
  | C, 19:25 (`...T192535Z.log`) | `bash tests/acceptance/run-all.sh 70` after the last hardening of the restore drill (two earlier tries of this run failed, see below) | 70 PASS |
  | D, 19:28 (`...T192830Z.log`) | `bash tests/acceptance/run-all.sh` (default suite: 10 20 30 40 50 51) on the final state, all scripts as delivered (fixtures `videos.id=7` and `8` re-used) | all six PASS; 150, 82, 203, 142, 102 and 193 s (about 15 min) |

  What runs A and C found, all on the test side (the stack itself was fine):

  1. `51` section A fetched the anonymous playlist with curl's default User-Agent, which AVideo's `isBot()` classes as a
     crawler, so the verdict file cache was read for up to 3 days instead of 60 s (K5). The test now sends a browser User-Agent.
  2. `70` stopped without a message: its wrapper discarded the output of a drill that exited non-zero. The failing check inside
     run A's drill could not be recovered. A later try of run C, made while a disk scan of mine was loading the host, failed
     visibly and exposed the likely class of cause: the official MariaDB image's entrypoint waits only 30 s for its temporary
     server and then exits 1 ("Unable to start server"), which a busy Docker VM can exceed (observed: 38 s). (Another try of
     run C was cut off by a time limit I had set.) The drill now retries the scratch start up to three times, counts the scratch
     database as ready only when it answers over TCP (the entrypoint's temporary server is socket-only), and ends with an
     explicit "environment problem" message; two pipelines that can die of SIGPIPE under `set -o pipefail` were made safe; the
     wrapper prints the drill's output and exit status.
* **Legend.** PASS = demonstrated by the command shown. FAIL = demonstrated not to work. BLOCKED = could not be demonstrated
  here, reason given. **UNVERIFIED** = not demonstrated (register in `CODEBASE-RECONNAISSANCE.md` section 7). KNOWN = a documented
  upstream limitation that the suite observed and reports without failing.
* **Secrets.** The scripts read passwords from the gitignored `.env` / `deployment/local-credentials.env` and never print them;
  none appears in this report.

| Item | Value |
|---|---|
| Host | Windows 11 Home; Docker Desktop (engine 29.6.1, Compose v5.2.0, WSL2); Docker VM 4 vCPU / ~2.8 GiB RAM; no PHP or FFmpeg on the host (everything runs in containers) |
| Streamer | AVideo **v29.10.0** (`c9c724b87240d1c579add2bb0d478cdefb9cacf5`): official Dockerfile unmodified + the `git archive` of the pinned tag; PHP 8.5.4, Apache 2.4.66 (prefork, mod_php), FFmpeg 8.0.1 |
| Encoder | AVideo-Encoder **v8.7.0** (`86c8f0d804ad1e0b2ab751eb6b0c39ec08c3cf2c`): official Dockerfile unmodified + one layer adding PHP `pcntl`; PHP 8.2, FFmpeg 7.1.5 |
| Database / cache | MariaDB 11.4 (schemas `avideo`, `avideo_encoder`); memcached 1.6 (PHP sessions) |
| Plugin | MagicBusiness 0.1.0 (`plugin/MagicBusiness`, tables `mh_*`) |
| Public URLs | `https://localhost:8443/` (Streamer, bound to 127.0.0.1) and `https://localhost:8443/Encoder/` (same origin through a reverse proxy) |

## 2. The ten Phase 0 acceptance criteria

| # | Criterion | Status | Evidence (section 4) |
|---|---|---|---|
| 1 | AVideo Core is running | **PASS** | `10-stack.sh`: db, memcached, streamer, encoder running and healthy; no OOM kill, no restart; image labels == pins == source checkouts; home page and `robots.txt` answer 200 over TLS verified against the local CA from the host and from inside both containers |
| 2 | Administrator can log in | **PASS** | `20-accounts.sh`: `admin` -> `isLogged=true isAdmin=true`; a wrong password -> `false` |
| 3 | A test member can register and log in | **PASS** (note) | `20`: `mh_member` created through AVideo's official sign-up API (authenticated with the API secret), DB row `status=a`, logs in with `canUpload=false`, refused by admin-only endpoints; on every run a fresh throw-away member is registered the same way, logs in and is deleted again (run B: `users.id=5`). Note: the public sign-up form is protected by a CAPTCHA; this project never solves or bypasses CAPTCHAs, so the form itself was not exercised |
| 4 | A test tutor can upload a video | **PASS** | `40`: `mh_tutor` (`canUpload=true`) uploads through the Encoder; anonymous and member uploads are refused ("This user can not upload files") and create no queue entry |
| 5 | Encoder successfully processes the video | **PASS** | `40`: queue -> background Encoder (concurrency 1) -> Streamer. Run B: MP4 (formats Low + SD) `videos.id=7` active 102 s after the upload call (renditions 640x360 and 960x540); "Dynamic HLS" `videos.id=8` active 87 s after the upload call (4 s, 640x360 test clip, one encode at a time). Files are written by `www-data` into the persistent volume. The format "multi-bitrate encrypted HLS" (29) **fails on v8.7.0** (K1, section 6) |
| 6 | The video can be played through AVideo | **PASS** (MP4 and HLS up to the key); real-browser playback **BLOCKED** | MP4: watch page offers `<source type="video/mp4">`, byte ranges answer 206, full GET 200 `video/mp4`, FFmpeg decodes both renditions completely over the public HTTPS URL. HLS: master and variant playlists 200 `application/vnd.apple.mpegurl`, segment 200 `video/mp2t`, segments valid MPEG-TS once decrypted with the key from the volume - but the key URL answers 404 (K2, section 6), so no player can decrypt it |
| 7 | Plugin MagicBusiness can be activated | **PASS** | `30`: registered under its stable UUID, `active`, version equals `version.json`; deactivate and re-activate round trip; AVideo stays up while it is inactive |
| 8 | Plugin database installation works | **PASS** | `30` and PHPUnit: `install.sql` and the migrator create `mh_schema_migrations` and `mh_plugin_meta`; migration 0001 recorded; re-running is a no-op; every table in the database is AVideo's own or `mh_*`; `OK (76 tests, 254 assertions)` |
| 9 | Actual AVideo integration interfaces are documented | **PASS** (UNVERIFIED items listed) | `docs/phase-0/CODEBASE-RECONNAISSANCE.md`, `docs/architecture/AVIDEO-INTEGRATION.md`, `SECURITY-DESIGN.md`; every finding cites file/class/method; the playback hook was determined by code reading **and** experiments `50`/`51`; paid plugins are marked UNVERIFIED (U1) |
| 10 | No direct modification of AVideo Core is required | **PASS** | `15-no-core-modification.sh`: 76,327 tracked Streamer files byte-identical to the pinned upstream tag (0 changed, 0 missing); Encoder 252 of 253 identical (the one difference is the `git archive` keyword expansion in `encoder-build.json`); the only bind mount inside the AVideo tree is `plugin/MagicBusiness`, read-only |

## 3. The other Phase 0 requirements (MASTER-PROMPT sections 0.1 to 0.5)

### 3.1 Installation (0.1)

| Requirement | Status | Evidence |
|---|---|---|
| Linux server environment | **PASS** | Linux containers built from the official Dockerfiles (Ubuntu based) |
| PHP compatible with the release, Apache, MariaDB, FFmpeg and FFprobe | **PASS** | PHP 8.5.4, Apache 2.4.66, MariaDB 11.4, FFmpeg 8.0.1 (Streamer) and 7.1.5 (Encoder); `ffprobe`/`ffmpeg` decode the delivered media in `40` |
| Streamer and Encoder; database, cache and media storage as separate services | **PASS** | four containers (`streamer`, `encoder`, `db`, `memcached`) and three named volumes (`db_data`, `streamer_videos`, `encoder_videos`); `10` |
| Official installation method | **PASS** | the pinned official Dockerfiles are built unmodified; AVideo's own `install/cli.php` creates schema and administrator; deviations (single origin, Encoder-less entrypoint, `pcntl` layer, memory limits) are listed in `SYSTEM-ARCHITECTURE.md` section 7 |
| Persistent video storage | **PASS** | `60`: `docker compose down` + `up` keeps database state and media byte-identical (4.8) |
| HTTPS | **PASS** (dev), **UNVERIFIED** (production) | dev: local CA + server certificate (`make-certs.sh`), verified from the host with `--cacert` and from both containers without `-k`; production approach (real FQDN, real certificate) is written down in `DEPLOYMENT.md` section 6 but was not exercised (U2) |
| Background processing | **PASS** | cron daemon in the Streamer (AVideo Scheduler and maintenance jobs) and the Encoder's queue worker (`10`, `40`) |
| Docker Compose configuration and environment template | **PASS** | `docker-compose.yml`, `.env.example` (placeholders only) |
| Installation, backup/recovery, development and production instructions | **PASS** (`restore.sh` not executed) | `docs/phase-0/DEPLOYMENT.md`; the restore drill into a scratch database was executed (4.7); `restore.sh` itself replaces live data and was not run (U8) |
| Never commit secrets | **PASS** | `.gitignore` excludes `.env`, `deployment/local-credentials.env`, certificates, backups, test output; a scan of every non-ignored file for the literal value of each generated secret found 0 hits |

### 3.2 Reconnaissance and integration specification (0.2, 0.3)

| Requirement | Status | Where |
|---|---|---|
| Plugin architecture, hooks, API endpoints | **PASS** | `CODEBASE-RECONNAISSANCE.md` section 1; `AVIDEO-INTEGRATION.md` section 3 |
| User and authentication system | **PASS** | reconnaissance section 2 |
| Video system (ownership, upload, encoding, storage) | **PASS** | reconnaissance section 3 |
| Existing commercial plugins (present or absent, free or paid, source readable) | **PASS** | reconnaissance section 6; the paid ones are absent from the tree, nothing was bought, their behaviour is **UNVERIFIED** (U1) |
| Playback-permission hook and whether it covers direct HLS/MP4 URLs | **PASS** (code and experiment) | reconnaissance section 5; experiments `50`, `51`; summary in section 9.4 below |
| Integration document with the twelve required topics | **PASS** | `docs/PHASE-0-AVIDEO-INTEGRATION.md` maps each topic to a section; every finding cites file, class or method *(Note 2026-12-15: that pointer file was removed in the review fixes; the same map is section 0 of `docs/architecture/AVIDEO-INTEGRATION.md`)* |

### 3.3 Plugin skeleton (0.4)

| Requirement | Status | Evidence |
|---|---|---|
| Installs successfully | **PASS** | `30` steps 1-2 |
| Activates and deactivates | **PASS** | `30` step 4 |
| Registers its own configuration | **PASS** | `getEmptyDataObject()`; stored as valid JSON in `plugins.object_data` (`30` step 1) |
| Creates and upgrades its own tables, avoids core tables | **PASS** | migrator + `updateScript()`; only `mh_*` tables are added (`30` steps 2 and 5) |
| Basic administrative page | **PASS** | `plugin/MagicBusiness/index.php`: anonymous 302, member 403, administrator 200 (`30` step 3) |
| Logs errors without exposing sensitive information | **PASS** | `Services/Redactor.php`; `30` step 6 and `RedactorTest` |
| Suggested structure | **PASS** | `MagicBusiness.php version.json index.php pluginMenu.html Objects/ Controllers/ Services/ Models/ API/ install/ view/{admin,tutor,member}/ assets/{css,js}/ tests/`; a `README.md` in each layer folder says what belongs there. *(Note 2026-12-15: the two empty placeholders `assets/css/magicbusiness.css` and `assets/js/magicbusiness.js` were removed in the review fixes, nothing referenced them; `assets/js/` is gone, the stylesheet is `assets/css/theme.css`.)* |
| One documented test command | **PASS** | `bash deployment/scripts/run-tests.sh` -> `OK (76 tests, 254 assertions)` |

### 3.4 Deliverables (0.5 and the section 6 layout)

| Deliverable | Status |
|---|---|
| `docker-compose.yml`, `.env.example`, `plugin/MagicBusiness/` | present |
| `docs/PHASE-0-AVIDEO-INTEGRATION.md`, `PHASE-0-DEPLOYMENT.md`, `PHASE-0-ARCHITECTURE.md`, `PHASE-0-ACCEPTANCE-REPORT.md` | present (short pointers to the canonical documents below) *(Note 2026-12-15: the four pointer files were removed in the review fixes; the topic map moved to `docs/architecture/AVIDEO-INTEGRATION.md` section 0, the quick start is in `README.md`)* |
| `docs/architecture/{SYSTEM-ARCHITECTURE,AVIDEO-INTEGRATION,SECURITY-DESIGN}.md` | present |
| `docs/phase-0/{DEPLOYMENT,CODEBASE-RECONNAISSANCE,ACCEPTANCE-REPORT}.md` | present |
| `docs/database/DATABASE-SCHEMA.md`, root `README.md`, `tests/`, `deployment/` | present |
| `docs/phase-1/*` | not part of Phase 0 |

## 4. Evidence by area (commands and trimmed output)

Every block is copied from the logs of the runs in section 1 (each heading names the run; long lines are shortened, nothing
secret is ever printed by the scripts, `...` marks omissions). `RESULT` lines are the script totals; `KNOWN` lines are explained
in section 6.

### 4.1 The stack runs, versions are pinned, HTTPS works from both sides (`10-stack.sh`, run A)

```text
$ bash tests/acceptance/10-stack.sh
  PASS  db is running and healthy / memcached is running / streamer ... healthy / encoder ... healthy
  /magichand-db-1 oom=false restarts=0;/magichand-encoder-1 oom=false restarts=0;/magichand-memcached-1 oom=false restarts=0;/magichand-streamer-1 oom=false restarts=0;
  Streamer image: v29.10.0 c9c724b87240d1c579add2bb0d478cdefb9cacf5
  Encoder image : v8.7.0 86c8f0d804ad1e0b2ab751eb6b0c39ec08c3cf2c
  PASS  vendor-src/AVideo checkout is at the pinned commit   (same for AVideo-Encoder; working trees have no modified tracked file)
  HTTP 200 text/plain;charset=UTF-8        <- https://localhost:8443/robots.txt from the host, TLS verified with the local CA (no -k)
  certificate: Verification: OK
  PASS  Encoder UI is reachable on the SAME origin (https://localhost:8443/Encoder/)
  streamer -> https://localhost:8443/robots.txt : HTTP 200
  encoder  -> https://localhost:8443/robots.txt : HTTP 200
  encoder  -> https://localhost:8443/Encoder/  : HTTP 200
  PASS  PHP (file_get_contents, system CA store) reaches the public URL
  Encoder knows these Streamer logins: https://localhost:8443/ admin;https://localhost:8443/ mh_tutor;
  volumes: magichand_db_data magichand_encoder_videos magichand_streamer_videos
  streamer bind mounts: /certs rw=false;/var/www/html/AVideo/plugin/MagicBusiness rw=false;
  PASS  the ONLY bind mount inside the AVideo tree is plugin/MagicBusiness, read-only (no core file is overlaid)
  PASS  cron daemon runs inside the Streamer (AVideo scheduler/maintenance jobs)
  GET /videos/ -> 403 ; /plugin/ -> 403 ; /objects/ -> 403 ; /videos/configuration.php -> 403 ; /videos/avideo.log -> 403 ;
  /plugin/MagicBusiness/install/install.sql -> 403 ; /plugin/MagicBusiness/Services/Logger.php -> 403 ; /.env -> 403
  PASS  no X-Powered-By header (expose_php=Off)
  KNOWN the Server header still shows the OS ('Server: Apache/2.4.66 (Ubuntu)') ...
  PASS  cookies are set Secure; HttpOnly
RESULT: 35 passed, 0 failed, 1 known-limitation(s) recorded
```

Run D read the same state again: 35 passed, 0 failed, 1 known.

### 4.2 No AVideo core file is modified (`15-no-core-modification.sh`, run A)

The script exports the pinned upstream commit with `git archive` and compares every tracked file with the file in the
**running** container by git blob hash.

```text
  streamer: upstream tracked files compared: 76327 ; files found in the container: 76329
  streamer: identical=76327  changed=0  missing-in-image=0  extra-in-image=2
  extra files in the image (not in git): plugin/YPTSocket/nodeSocket/build-info.json plugin/YPTSocket/nodeSocket/yptsocket
  PASS  the only untracked files are the 2 build artifacts of the official Dockerfile (YPTSocket helper)
  encoder: upstream tracked files compared: 253 ; files found in the container: 253
  encoder: identical=252  changed=1  missing-in-image=0  extra-in-image=0
  objects/encoder-build.json in the image: {"commit":"86c8f0d804ad1e0b2ab751eb6b0c39ec08c3cf2c","version":""}
  PASS  the only differing Encoder file is encoder-build.json (git export-subst expands its commit placeholder)
  PASS  Streamer layer copies only config/entrypoint files outside the AVideo tree (the AVideo tree itself is 'git archive' of the pinned tag)
  PASS  Encoder layer copies no file at all (it only installs the pcntl PHP extension; config is mounted)
RESULT: 12 passed, 0 failed, 0 known-limitation(s) recorded
```

### 4.3 Accounts (`20-accounts.sh`, run B)

```text
$ bash tests/acceptance/20-accounts.sh
  admin session: isLogged=true isAdmin=true canUpload=true id=1
  wrong password -> isLogged=false
  session cookie attributes (login response): Set-Cookie: PHPSESSID=<id>; path=/; secure; HttpOnly; SameSite=None
  mh_member  DB row: users.id=2 status=a canUpload=0 isAdmin=0   -> member session: isLogged=true isAdmin=false canUpload=false id=2
  mh_tutor   DB row: users.id=3 status=a canUpload=1 isAdmin=0   -> tutor session:  isLogged=true isAdmin=false canUpload=true  id=3
```

The two long-lived test accounts are created once and re-used, so a further step proves that the sign-up route works **now**:
a throw-away member is registered through the same official API (`signUp`, authenticated with the API secret), its row is
checked, it logs in, and it is deleted again through `User::delete()` so that no test data piles up.

```text
  signUp(mh_regcheck_182907) -> {"error":false,"msg":"Your user account has been created!","status":5}
  DB row: users.id=5 status=a canUpload=0 isAdmin=0 emailVerified=1
  fresh member session: isLogged=true isAdmin=false canUpload=false id=5
  removal through User::delete(): deleted
  PASS  the throw-away account is gone: user count is back to 3
  PASS  no row of that user name is left
  MEMBER -> admin endpoint objects/pluginSwitch.json.php : HTTP 403
  TUTOR  -> admin endpoint objects/pluginSwitch.json.php : HTTP 403
  anonymous -> admin endpoint : HTTP 403
  PASS  the refused calls changed nothing (MagicBusiness still active)
RESULT: 20 passed, 0 failed, 0 known-limitation(s) recorded
```

### 4.4 MagicBusiness lifecycle and the plugin test command (`30-plugin-lifecycle.sh`, run A)

```text
  plugins row: id=30 dir=MagicBusiness status=active version=0.1.0 uuid=bdd6721a-a0ed-4896-bd2d-5a40db0bc742
  configuration (plugins.object_data): valid=1 logLevel=warning probe=off
  mh_ tables: mh_plugin_meta,mh_schema_migrations
  | version | name        | checksum         | applied_at          | execution_ms |
  |       1 | plugin_meta | b3da65a1fa5c5dae | 2026-12-03 13:12:24 |           46 |
  live tables: 87 ; not defined by AVideo's own SQL files: mh_plugin_meta mh_schema_migrations
  PASS  every table in the database is either defined by AVideo's own SQL or an mh_ table of this plugin
  GET plugin/MagicBusiness/ : anonymous=302  member=403  admin=200
  POST migrate.json.php: anonymous=403  member=403  admin-without-token=403 ; forged token 403 ; foreign Origin 403
  admin POST with valid token + same origin: {"error":false,"applied":[],"msg":"ok"}
  switch off -> {"status":"30"} ; status now: inactive ; home page while inactive: HTTP 200 ; tables untouched
  switch on  -> {"status":"30"} ; status now: active   ; configuration survived the cycle
  run update script -> {"error":false,"msg":""} ; run database script (install/install.sql) -> {"error":false,"msg":"All queries executed",...}
  logged line: [MagicBusiness] acceptance-probe password=[REDACTED] token=[REDACTED] {"password":"[REDACTED]","api_key":"[REDACTED]","note":"card [REDACTED-PAN]","Authorization":"[REDACTED]"} ...
  PHPUnit 12.5.45 by Sebastian Bergmann and contributors.   Runtime: PHP 8.5.4
  OK (76 tests, 254 assertions)
RESULT: 36 passed, 0 failed, 0 known-limitation(s) recorded
```

Run D: 36 passed, 0 failed, with the same PHPUnit result.

### 4.5 Tutor uploads, Encoder processes, video plays (`40-upload-encode-play.sh`, run B with `FORCE_UPLOAD=1`; run D re-ran it on the same fixtures: 29 passed, 0 failed, 2 known)

```text
$ FORCE_UPLOAD=1 bash tests/acceptance/40-upload-encode-play.sh
== 1. Permission boundaries on the upload path (nothing is stored for a refused upload)
  test clip: 626555 bytes, 640x360, 4 s, H.264/AAC (generated with the Streamer's FFmpeg, not committed)
  anonymous upload -> {"error":true,"msg":"This user can not upload files"}
  member upload    -> {"error":true,"msg":"This user can not upload files"}   (member Encoder session: isLogged=true canUpload=false)
  PASS  refused uploads created no queue entry
== 2. Tutor uploads an MP4 video (formats Low + SD); the Encoder processes it in the background
  tutor Encoder session: isLogged=true canUpload=true
  uploaded MP4 as videos.id=7; Encoder queue: 7:queue:format18
  MP4: upload -> active in 102 s
== 3. Tutor uploads an HLS video (Encoder format 30, "Dynamic HLS")
  uploaded HLS as videos.id=8; Encoder queue: 8:queue:format30
  HLS: upload -> active in 87 s (Encoder queue rows left: 0)
  id=7 status=a owner=3 type=video only_for_paid=0 filename=video_261203183158_vc653 duration=00:00:04
  id=8 status=a owner=3 type=video only_for_paid=0 filename=video_261203183344_vc0c6 duration=00:00:04
  files (MP4): video_..._vc653.gif .jpg .webp _Low.mp4 _SD.mp4
  files (HLS): audio_tracks/Default/audio.m3u8 audio_000.ts enc_<id>.key index.m3u8 res240/index.m3u8 res240/index0.ts res360/index.m3u8 res360/index0.ts ...
  PASS  media is written by the web user into the persistent volume
== 4. MP4 plays: watch page, ranges, content type, full decode
  watch page <source>: .../video_..._vc653_SD.mp4 type="video/mp4"  .../video_..._vc653_Low.mp4 type="video/mp4"
  _Low.mp4: range 0-1023 -> HTTP 206 video/mp4 ; full -> HTTP 200 video/mp4 ; 402038 bytes delivered = 402038 on disk ; ffprobe over HTTPS: h264 640x360 + aac
  _SD.mp4 : range 0-1023 -> HTTP 206 video/mp4 ; full -> HTTP 200 video/mp4 ; 662494 bytes delivered = 662494 on disk ; ffprobe over HTTPS: h264 960x540 + aac
  PASS  both files: FFmpeg decodes the whole file fetched over the public URL
  headers: HTTP/1.1 206 Partial Content;Content-Range: bytes 0-9/402038;Content-Type: video/mp4;
== 5. HLS plays up to the key: manifest, variants, segments, content types
  master playlist: HTTP 200 application/vnd.apple.mpegurl ; variants: res240/index.m3u8 res360/index.m3u8 (VOD, ENDLIST)
  first segment index0.ts: HTTP 200 video/mp2t (244032 bytes)
  #EXT-X-KEY:METHOD=AES-128,URI="../enc_<id>.key",IV=0x00000000000000000000000000000000
  first byte of the segment decrypted with the key from the volume: 0x47 (MPEG-TS sync byte)
  GET key enc_<id>.key: HTTP 404 text/html; charset=iso-8859-1
  KNOWN HLS key request returns 404: the AES key route (.htaccess -> plugin/VideoHLS/downloadProtection.php) needs the paid VideoHLS plugin ...
  FFmpeg decoding the HLS URL as a player would: exit=183 Error opening input file https://localhost:8443/videos/video_.../index.m3u8. ... Invalid data found when processing input
  KNOWN HLS stream does not decode through the public URL (key request fails, see above)
RESULT: 29 passed, 0 failed, 2 known-limitation(s) recorded
```

First attempt of this script (kept as `tests/.results/evidence-40-first-run.log`, gitignored): the MP4 fixture was active after 116 s,
but the HLS upload with the Encoder's multi-bitrate format 29 (`videos.id=5`) never finished ("timed out after 480s"). The Encoder log of
that job (`evidence-encoder-format29-failure.txt`) shows the failure quoted in K1 (`Failed to open file ... /low/index0.ts`,
`Output validation failed: index.m3u8: output file is missing`), which is why the script now uses format 30.

### 4.6 Playback authorization: which hook decides, and does it cover direct URLs? (`50`, `51`)

This is the key integration question of Phase 0. The plugin's `Services/PlaybackProbe.php` implements both hooks in three
modes (`off` / `deny` / `grant`, set through the plugin configuration); it is inert (`off`) except while an experiment runs and
the scripts restore every setting on exit (checked again in section 4.9).

`50-playback-authorization.sh` (run D, on the fixtures `videos.id=7` and `8`; run A gave the same results on the earlier fixtures)

```text
  paid-only video (core flag only_for_paid=1, set by the tutor through videoAddNew.json.php), probe OFF:
    API user_can_watch_video: anonymous=0 member=0 tutor(owner)=0 ; watch page for anonymous: HTTP 302
    direct MP4 URL, anonymous: HTTP 200 video/mp4        <- without a plugin the core serves media files without a per-request check
  probe = grant for the member only (userCanWatchVideo returns +1 for that user):
    API: member=1 anonymous=0 tutor(owner)=0
    direct MP4 (xsendfilePreVideoPlay): anonymous HTTP 403 text/plain | member HTTP 200 video/mp4 | tutor (not granted) HTTP 403 | admin HTTP 200
    PASS  ranged request (what players send) is guarded too
  probe = deny on a PUBLIC video:   API anonymous=0 member=0 ; direct MP4 anonymous HTTP 403 text/plain
  HLS surface under deny:
    index.m3u8                      HTTP 403 text/plain
    res360/index.m3u8               HTTP 403 text/plain
    audio_tracks/Default/audio.m3u8 HTTP 200 application/vnd.apple.mpegurl     <- not protected
    res360/index0.ts                HTTP 200 video/mp2t                          <- not protected
    enc_<id>.key                    HTTP 404 (route to the absent paid plugin)
RESULT: 20 passed, 0 failed, 0 known-limitation(s) recorded
```

`51-playback-gaps.sh` (run B, on the new fixtures `videos.id=7` and `8`; run D: 18 passed, 0 failed, 3 known again)

```text
== A. How a refusal looks on the wire, and how fast a change of the core flag is seen by anonymous visitors
  via the hook (xsendfilePreVideoPlay), probe=deny: HTTP 403 text/plain;charset=UTF-8  body: Forbidden by MagicBusiness playback probe
  public video, anonymous browser (warms the 60 s verdict cache): HTTP 200 application/vnd.apple.mpegurl -> real playlist
  flagged paid-only a moment ago, no plugin opinion, first anonymous request: HTTP 200 application/vnd.apple.mpegurl -> real playlist
  core refusal reached after 50 s: HTTP 200 application/vnd.apple.mpegurl -> denial text served as the playlist ('HLS.php Can not see video...')
  KNOWN a change of access (public -> paid-only) is not seen immediately by anonymous visitors: User::canWatchVideo() keeps the verdict for 60 s per video (browser-like client, observed: 50 s; clients that isBot() classes as crawlers ...)
== B. Client-controlled trust signals in view/hls.php (spoofed User-Agent / ?download=1)
  spoofed UA 'AVideoMobileApp', plain playlist URL : HTTP 403 text/plain;charset=UTF-8
  ?download=1 + spoofed UA                          : HTTP 200 application/vnd.apple.mpegurl (0 bytes, starts with: )
  ?playHLSasMP4=1 + spoofed UA                      : HTTP 403 text/plain;charset=UTF-8
== C. ?ignoreXsendfilePreVideoPlay=1 (view/xsendfile.php, line 166)
  direct MP4 under deny: plain URL: HTTP 403 text/plain;charset=UTF-8 ; with ?ignoreXsendfilePreVideoPlay=1: HTTP 200 video/mp4
  KNOWN ?ignoreXsendfilePreVideoPlay=1 makes view/xsendfile.php skip xsendfilePreVideoPlay(): any anonymous client received a file that the hook denies. ...
== D. Revocation latency: userCanWatchVideo() decisions are cached per PHP session for 600 s
  1. granted, session S asks:                         userCanWatchVideo=true
  2. REVOKED, same session S asks again:              userCanWatchVideo=true
  3. REVOKED, a brand-new session asks:               userCanWatchVideo=false
  KNOWN revocation is NOT immediate for a session that already asked ... enforce on direct media through its own uncached check
  4. REVOKED, member's logged-in session on the direct MP4 URL: HTTP 403 text/plain;charset=UTF-8
== E. Same experiment through the real HLS playlist path
  1. entitled member, first playlist request:         HTTP 200 application/vnd.apple.mpegurl -> real playlist
  2. REVOKED, same login session, playlist again:     HTTP 403 text/plain;charset=UTF-8 -> other (41 chars: Forbidden by MagicBusiness pla)
  3. REVOKED, after a fresh login (new session):      HTTP 403 text/plain;charset=UTF-8
RESULT: 18 passed, 0 failed, 3 known-limitation(s) recorded
```

Reading the experiments together (these are the facts Phase 1 builds on; K3 to K6 in section 6):

* the file hook is the only per-request control that sees direct MP4 and HLS-playlist requests, and it is not cached (D4, E2);
* the page/API verdict is cached (D2) and the core's own refusal on the HLS path is an HTTP 200 text body (A);
* a client can skip the hook with `?ignoreXsendfilePreVideoPlay=1` (C): this needs a web-server rule, not a plugin;
* the `?download=1` and spoofed-User-Agent routes of `view/hls.php` deliver nothing while `allow_download=0` (B).

### 4.7 Backup and restore drill (`70-backup-drill.sh`, run C)

`backup.sh` writes a SQL dump of both databases and one archive per media volume, with a SHA-256 manifest. The drill loads the
dump into a throw-away MariaDB container (random password, no published port), compares row counts with the live database, and
restores one media file from the archive and compares its hash with the live file. `restore.sh` itself replaces live data and
was **not** run (U8).

```text
== 1. Hot backup (deployment/scripts/backup.sh)
  db.sql.gz  30588 bytes  sha256=e281ab1163c4bdc8ddad30e9d351c8dd2196dcacf9457535dd4d94380b04c54e
  streamer_videos.tgz  5713152 bytes  sha256=d01397d75a49526956798f72dbad026e206d0ad7e246acbdcc4964a9e3e43b23
  encoder_videos.tgz  63501 bytes  sha256=50410209e383a60d7ff83db0d5ee8176c51f482bf550bd68ca97750ba20cd46f
  [ok] backup written to deployment/backups/20261203T192537Z (contains secrets: protect it)
== 2. Restore drill into a scratch database (live stack untouched)
  [verify] 1. archive checksums: db.sql.gz, streamer_videos.tgz, encoder_videos.tgz match MANIFEST.txt; gzip/tar streams are readable;
           configuration.php is in the streamer archive
  [verify] 2. restore the SQL dump into a scratch MariaDB (mh-verify-db-1325, removed afterwards)
    PASS  scratch MariaDB accepts connections over TCP (attempt 1)
    PASS  dump loaded without errors
    scratch databases: avideo_encoder,avideo
  [verify] 3. row counts, restored copy vs live database
    PASS  avideo.users: 3 rows in the backup, 3 live
    PASS  avideo.videos: 4 rows in the backup, 4 live
    PASS  categories 1/1, plugins 20/20, configurations 1/1, mh_schema_migrations 1/1, mh_plugin_meta 1/1, avideo_encoder.streamers 2/2, formats 35/35
    PASS  MagicBusiness is active in the restored copy
  [verify] 4. media file restored from the archive equals the live file
    PASS  video_261203130700_v9ef9/video_261203130700_v9ef9_360.mp4: sha256 identical (archive vs live volume)
  [ok] backup ... is restorable (drilled into a scratch database; the live stack was not touched)
  PASS  the scratch container was removed
RESULT: 10 passed, 0 failed, 0 known-limitation(s) recorded
```

Negative control (a manual run, not in a log): after run B's backup had been taken (6 videos), the two superseded fixture
videos were deleted through AVideo's own delete endpoint; running `verify-backup.sh` on that older backup then printed
`FAIL  avideo.videos: backup has 6 rows, live has 4 (changed since the backup?)` and `[FAILED] see the lines above` and exited
with status 1. The drill therefore does report a difference between the restored copy and the live data.

Timing note: the drill needs about 2.5 minutes on an idle Docker VM and 4.5 minutes or more on a busy one (each `docker exec`
took about 5 s instead of about 1 s while a disk scan was running on the host).

### 4.8 Persistence across `docker compose down` and `up` (`60-persistence.sh`, run A)

```text
== 1. State before
  users=3 videos=4 plugins_active=20 mp4_sha=4ebd71fbf4f29c36 hls_key_sha=ceb5b105fe52cb74 master_sha=4d8c7b27bc7ce667
  volumes: magichand_db_data=2026-12-03T12:54:09Z magichand_streamer_videos=2026-12-03T12:58:20Z magichand_encoder_videos=2026-12-03T12:58:20Z
== 2. docker compose down (volumes are kept) and up again
  after down: 0 containers; volumes still present: 3
  stack healthy again after 203 s
  PASS  containers were re-created (new container ids)
== 3. State after
  users=3 videos=4 plugins_active=20 mp4_sha=4ebd71fbf4f29c36 hls_key_sha=ceb5b105fe52cb74 master_sha=4d8c7b27bc7ce667
  PASS  users, videos, plugin state and media/key/playlist checksums are identical
  PASS  the same named volumes (same creation timestamps) were re-attached
  PASS  admin can log in again
  MP4 over HTTPS: HTTP 200 video/mp4
  PASS  MagicBusiness is still active with its tables
  PASS  Encoder reachable and registered again
RESULT: 10 passed, 0 failed, 0 known-limitation(s) recorded
```

The checksums are the first 16 hex digits of the SHA-256 of the `_Low.mp4` file, the HLS key file and the HLS master playlist.

### 4.9 State of the stack after all runs (read at 19:44 UTC, after run D)

```text
$ docker compose ps
db          Up About an hour (healthy)
encoder     Up About an hour (healthy)
memcached   Up About an hour
streamer    Up About an hour (healthy)
$ docker inspect ...
magichand-db-1 oom=false restarts=0 ; magichand-encoder-1 oom=false restarts=0 ; magichand-memcached-1 oom=false restarts=0 ; magichand-streamer-1 oom=false restarts=0
plugins: MagicBusiness status=active version=0.1.0 ; playbackProbeMode=off, probe video and user lists empty (the probe is inert)
mh_ tables: mh_schema_migrations, mh_plugin_meta   (87 tables in schema avideo, all AVideo's own except these two)
users:   1 admin (admin) ; 2 mh_member (member) ; 3 mh_tutor (canUpload)
videos:  2 "Coin Vanish Basics" (MP4) ; 3 "Card Vanish HLS" (earlier agent's demo videos)
         7 "MH Acceptance MP4 ..." ; 8 "MH Acceptance HLS ..."   (fixtures of `40`; only_for_paid=0 on all four; 0 videos flagged paid)
Encoder queue: 0 rows     tests/.results/fixtures.env -> MP4_ID=7 HLS_ID=8
```

The containers were created at the end of run A (the persistence test) and have run without restart since. The two earlier fixtures
(`videos.id=4` and `6`) and their media were deleted through AVideo's own delete endpoint as the tutor, which is why the backup of run B
holds six videos and the later ones four.

## 5. Resources (Docker VM: 4 vCPU, ~2.8 GiB RAM, shared with other projects)

Hard limits are set in `docker-compose.yml`; usage is the `docker stats` reading taken by `10-stack.sh` right after the
first acceptance scripts had exercised the stack (idle between requests; run A). No container was OOM-killed and none restarted:
`oom=false restarts=0` for all four was read by `10-stack.sh` in runs A and D and again in section 4.9 (the persistence test
re-creates the containers on purpose, which resets the restart counters).

| Service | Limit | Measured, run A (after use) | Measured, run D (idle) | Notes |
|---|---|---|---|---|
| streamer (Apache prefork <= 10 workers, PHP, cron, FFmpeg for thumbnails) | 900 MiB | 452.8 MiB | 139.5 MiB | PHP `memory_limit` 256M |
| encoder (queue worker, FFmpeg, concurrency 1) | 700 MiB | 220.8 MiB | 75.4 MiB | the 4 s, 640x360 test clip encodes within these limits |
| db (MariaDB, `innodb_buffer_pool_size=128M`, `performance_schema=OFF`) | 400 MiB | 112.9 MiB | 79.2 MiB | |
| memcached (PHP sessions) | 96 MiB | 21.8 MiB | 19.4 MiB | |
| **Sum of limits** | **2.1 GiB** of ~2.8 GiB | ~0.8 GiB | ~0.3 GiB | the rest is left for the VM and other containers |

Disk after the Phase 0 runs (`docker images`, `docker system df -v`):

| Item | Size |
|---|---|
| image `magichand/avideo-streamer:v29.10.0` (official image + the pinned source layer; its `-base` stage is 1.07 GB) | 1.79 GB |
| image `magichand/avideo-encoder:v8.7.0` (official image + one `pcntl` layer; 36 of its 37 layers are the `-base` image's) | 1.54 GB |
| image `magichand/avideo-tests:v29.10.0` (PHPUnit runner: 41 of its 43 layers are the Streamer image's) | 1.79 GB as listed, about 9 MB more than the Streamer image |
| `mariadb:11.4`, `memcached:1.6-alpine` | 334 MB, 13 MB |
| volumes `magichand_db_data`, `magichand_streamer_videos`, `magichand_encoder_videos` | 148.9 MB, 6.0 MB, 1.0 MB |

Because the layers are shared, the images of this stack occupy roughly 3.7 GB. The Docker VM disk also holds other
projects; the engine-wide build cache was 10.2 GB at the time (6.3 GB reclaimable with `docker builder prune`).

Not measured: peak memory during an encode, encoding of long or high-resolution videos, and concurrent viewers (R6). The Docker VM
is shared with other projects: a `docker exec` took about 1 s when it was idle and about 5 s while a disk scan ran on the host,
and the official MariaDB image then failed to initialise within its 30 s limit (section 1); timing-sensitive scripts must
allow for that. Recommended change if the stack is to
be used beyond Phase 0 tests: raise the Docker VM memory (Docker Desktop setting or `%USERPROFILE%\.wslconfig`) to at least
4 GiB; this project does not edit either.

## 6. KNOWN limitations (observed upstream behaviour; none is a Phase 0 failure)

The suite prints `KNOWN` when it observes one of these. They are properties of AVideo or the Encoder at the pinned versions,
or consequences of a paid plugin that is not installed. None is worked around in core; the last column says who deals with it.

| ID | Observation | Evidence | Consequence and owner |
|---|---|---|---|
| K1 | The Encoder format 29 ("Multi Bitrate HLS VOD encrypted", option `inputHLS`) **fails on v8.7.0**: `Format::preProcessHLS` (`objects/Format.php:417-426`) calls `make_path()` (`objects/functions.php:1178`) without a trailing slash, so the `low/`, `sd/`, `hd/` directories are not created, FFmpeg cannot write `index0.ts` and the job ends `setStatusError(... Output validation failed: index.m3u8: output file is missing)` | Encoder log of the first upload attempt (2026-12-03 15:37 UTC): `[hls @ ...] Failed to open file '/var/www/html/videos/avideoTmpFile_5_streamers_id_2_/low/index0.ts'` | use "Dynamic HLS" (format 30, option `inputAutoHLS`, works) or the MP4 formats; retest on an Encoder upgrade (Phase 1 ops) |
| K2 | The HLS **key request returns 404**: `videos/.htaccess` routes `enc_*.key` to `plugin/VideoHLS/downloadProtection.php`, a paid plugin that is absent. The segments are AES-128 and valid MPEG-TS once decrypted with the key from the volume | `40` step 5: `GET key ...: HTTP 404`, then `FFmpeg decoding the HLS URL as a player would: exit=183 ...` | encrypted HLS cannot be played by any client; deliver MP4 (verified) or build an own key endpoint (spike, UNVERIFIED) - Phase 1 decision R1 |
| K3 | `?ignoreXsendfilePreVideoPlay=1` makes `view/xsendfile.php:166` skip the playback hook for direct media (the condition is `isAVideoEncoderOnSameDomain() \|\| empty($_GET[...])`; the first term is decided from the client's User-Agent) | `51` section C | deny the parameter at the web server (Phase 1 task 1) |
| K4 | `.ts` segments, `audio_tracks/*/audio.m3u8` and thumbnails are plain static files; the hook never sees them | `50` ("HLS surface under deny") | accept the "unguessable directory" model or add signed short-lived URLs (design decision) |
| K5 | Verdict caches: 600 s per PHP session (`userCanWatchVideo`), 60 s file cache for anonymous browser-like visitors (`canWatchVideoNOTLOGGED<id>`, `objects/user.php:1049-1056`); clients that `isBot()` classes as crawlers (empty or curl-like User-Agent) read that file for up to 3 days (`objects/Object.php:714`, code reading) | `51` sections A and D; A/B observation: with curl's default User-Agent (run A) the old playlist was still served after 90 s, with a browser User-Agent (run B) the denial appeared after 50 s | refunds/chargebacks must be enforced on the uncached file hook; purge the session cache on revocation |
| K6 | The core refusal in `view/hls.php` is **HTTP 200** with a text body (`HLS.php Can not see video ...`), not 403; `view/hls.php:105` trusts client-controlled `User-Agent` values and a `CDN-Host` header; `?download=1` skips the hook (harmless only while `configurations.allow_download=0`) | `51` sections A and E | rely on the hook's real 403; keep site downloads off; refuse these patterns at the web server |
| K7 | The `Server:` header shows `Apache/2.4.66 (Ubuntu)`: our `ServerTokens Prod` is overridden by Ubuntu's later-loaded `security.conf` | `10` exposure checks | cosmetic; rename the override file at the next image rebuild *(Closed 2026-12-15, review fix A2: `ServerTokens Prod` now stands in the rendered virtual host file; `SECURITY-DESIGN.md` S13)* |
| K8 | `GET /Encoder/API/submit_video.php` without input dies with a PHP fatal error (HTTP 500) | found while writing `10` | do not use it as a health check (the suite posts to `/Encoder/objects/login.json.php` instead) |
| K9 | AVideo's API accepts `user` and `pass` in the query string and Apache logs the full request line | code and log format | MagicBusiness endpoints are POST + session only; never put credentials in URLs |

Platform facts that shaped the deployment and are already handled (details in `SYSTEM-ARCHITECTURE.md` sections 7 and 8): the
Encoder needs PHP `pcntl` (without it FFmpeg receives an invalid `-user_agent` option and exits 8); `.ts` files needed
`AddType video/mp2t .ts` (the default MIME type was `text/vnd.trolltech.linguist`); AVideo's SSRF guard forces the Encoder to
be reached through the same public origin (hence the `/Encoder/` reverse proxy); `plugins.pluginversion` is `varchar(6)`;
`configurations.version=30.3` is a schema marker, not the release tag.

## 7. BLOCKED and UNVERIFIED

### 7.1 BLOCKED - playback in a real browser (B1)

The built-in browser rejects the dev certificate (`ERR_CERT_AUTHORITY_INVALID`: the local CA is not in the host's trust
store, by design). The TCP and TLS handshake reach the server, so name resolution, port publishing and the certificate chain
served by Apache are fine; only trust is missing. Trusting a CA is a system trust-store change, and clicking through a
certificate warning is a bypass; **neither was done**. What replaces it: the protocol-level checks and a complete FFmpeg decode
of both MP4 renditions over the public HTTPS URL (`40`), which exercise the same URLs the player requests.
How to unblock (the owner's decision): (a) trust `deployment/certs/ca.crt` in the browser used for development only, then open
`https://localhost:8443/`, log in as `mh_member` and play the fixture video; or (b) approve downloading a headless-browser image
so a container on the Compose network can do it with the CA installed inside that container.

### 7.2 UNVERIFIED register

The complete list with reasons is `docs/phase-0/CODEBASE-RECONNAISSANCE.md` section 7. In one line each:
U1 paid plugins (PayPerView, Subscription, FansSubscriptions, VideoHLS, SecureVideosDirectory, YPTStorage) are not in the tree
and nothing was bought; U2 production TLS/ACME behind this Compose file (designed, not exercised); U3 a remote Encoder host
with a public IP (not built); U4 real-browser playback (= B1); U5 effect of the default-enabled `Live`, `Meet`, `YPTSocket`
plugins without their services; U6 the `userCanUpload` hook end to end (code read only); U7 Encoder schema upgrades on container
start; U8 `restore.sh` end to end (destructive; the restore drill covers its database half); U9 the once-per-session marker in
`view/hls.php`. Additionally no payment-provider (Stripe, PayPal) webhook was exercised on the live stack: only the source of the
free plugins was read.

## 8. What was changed relative to the work found on disk

Phase 0 was started by an earlier agent and finished here. Its deployment, plugin skeleton and unit tests were **reviewed,
exercised and kept**; nothing was rebuilt from scratch.

| Area | Result |
|---|---|
| `docker-compose.yml`, `.env.example`, `deployment/**` (images, entrypoints, Apache and DB configuration), `plugin/MagicBusiness/**`, plugin PHPUnit tests, `tests/phpunit.xml.dist` | **verified, not modified** (file modification times pre-date all acceptance work; exercised end to end by `10` to `70` and by PHPUnit) |
| `deployment/scripts/verify-backup.sh` | **added**: non-destructive restore drill into a scratch MariaDB container |
| `tests/acceptance/` (`lib.sh`, `probe-lib.sh`, `run-all.sh`, scripts `10` to `70`), `tests/README.md` | **added**: the black-box evidence suite (an early ad-hoc experiment log of the earlier agent is superseded by `50`/`51` and was removed from the results folder) |
| `docs/phase-0/CODEBASE-RECONNAISSANCE.md`, `docs/architecture/{AVIDEO-INTEGRATION,SECURITY-DESIGN}.md`, `docs/database/DATABASE-SCHEMA.md`, the four `docs/PHASE-0-*.md` pointers (removed on 2026-12-15 in the review fixes, see `docs/review-fixes/A-B-REPORT.md`), root `README.md`, this report | **added** |
| `docs/architecture/SYSTEM-ARCHITECTURE.md`, `docs/phase-0/DEPLOYMENT.md` | **edited**: measured versions, Encoder `pcntl` layer, deviations table, platform limitations, restore-drill wording, test commands |

Statements in the earlier material that turned out to be wrong, and what replaced them:

1. `ServerTokens Prod` was documented as active; Ubuntu's `security.conf` overrides it (`Server: Apache/2.4.66 (Ubuntu)`). Now a `KNOWN` line (K7).
2. "Login returns the password hash" - it returns an encrypted, time-limited (7 days), revocable `_user_hash_` token. Corrected (S6).
3. Several source line references were corrected (for example the anonymous verdict cache is `objects/user.php:1049-1056`).
4. A "restore drill executed" claim was too broad: the drill into a scratch database was executed, `restore.sh` was not (U8).
5. `tests/README.md` named PHPUnit 9.6; the pinned runner is PHPUnit 12.5.

Findings that changed the plan (all in `AVIDEO-INTEGRATION.md`): encrypted HLS is not playable here and the Encoder's multi-bitrate
HLS format crashes (K1, K2), so **progressive MP4 is the delivery format**; the file-layer playback hook has the gaps K3 to K6.

Corrections to my own first versions of the acceptance scripts (test-side only): a media file name copied from the earlier
agent's fixture (`_360.mp4`, written by a different Encoder format) although the acceptance upload uses the formats Low + SD
and therefore produces `_Low.mp4` and `_SD.mp4`; a check for an `Accept-Ranges` header the server does not send (the
206 + `Content-Range` answer is what players use); an Encoder API check that called an endpoint which dies without input;
a verdict-cache test that assumed an immediate revocation and then used curl's default User-Agent, which AVideo treats as a
crawler (K5); and the backup drill's start-up assumptions (a scratch database that is "ready" over its socket although the
image's temporary init server is about to stop, no retry when the image's 30 s init limit is exceeded, two pipelines that can
die of SIGPIPE under `set -o pipefail`, an invisible failure in the wrapper) - see the run table in section 1.

Not touched: AVideo core, any third-party plugin, Windows or Docker Desktop settings, `.wslconfig`, any system trust store.
No git repository exists in the workspace and none was created.

## 9. Handoff to Phase 1

Phase 1 starts from: a running, pinned, unmodified AVideo stack; an installed and tested MagicBusiness skeleton with a
migration framework; a black-box acceptance suite; and the verified integration contract. **No Phase 1 module exists**
(no orders, ledger, entitlements, memberships, payouts, referrals or portals).

### 9.1 Start, stop, reset

```bash
docker compose up -d          # start everything (idempotent); first start of a new volume runs AVideo's installer, 2-4 min
docker compose ps             # streamer, encoder and db report "healthy" (after down + up: 203 s measured; wait for it)
docker compose stop           # stop, keep all data
docker compose down           # remove containers, KEEP the named volumes (this is what 60-persistence.sh exercises)
docker compose down -v        # DESTROYS database and media - only to start over
docker compose logs -f streamer
bash deployment/scripts/backup.sh                              # DB dump + both media volumes + SHA-256 manifest
bash deployment/scripts/verify-backup.sh deployment/backups/<timestamp>   # non-destructive restore drill
```

First-time set-up on a new machine (`gen-secrets.sh`, `build-images.sh`, `make-certs.sh`) is in `docs/phase-0/DEPLOYMENT.md` section 3.
If the Docker engine is unreachable, do not "repair" Docker Desktop from a script: stop and report.

### 9.2 Run the tests

```bash
bash deployment/scripts/run-tests.sh                 # THE plugin test command: PHPUnit 12.5 in a throw-away container, expect OK (76 tests, 254 assertions)
bash tests/acceptance/run-all.sh                     # black-box run against the live stack (scripts 10 20 30 40 50 51; about 15 min, seconds per script in the summary)
FULL=1 bash tests/acceptance/run-all.sh              # + 15 (byte comparison with upstream), 70 (backup drill), 60 (down/up persistence; restarts the stack, ~5 min)
FORCE_UPLOAD=1 bash tests/acceptance/run-all.sh 40   # fresh upload + encode of the two fixtures instead of re-using them (~8 min)
```

Add Phase 1 unit tests under `plugin/MagicBusiness/tests/Unit/` and database tests (extend `DbTestCase`) under `.../Integration/`.
Tests can only touch scratch schemas `mh_test_*` (restricted DB account), never the real data. After any AVideo upgrade run
`AvideoContractTest` first: it fails when an extension point MagicBusiness relies on changes.

### 9.3 Where credentials live (values are never in the repository)

| Credential | Location |
|---|---|
| AVideo administrator `admin` | password: `SYSTEM_ADMIN_PASSWORD` in the gitignored `.env` |
| Database root and application accounts, scratch-test account | `.env` (`MARIADB_ROOT_PASSWORD`, `DB_MYSQL_PASSWORD`, `MH_TEST_DB_PASSWORD`) |
| Test member `mh_member`, test tutor `mh_tutor` | `deployment/local-credentials.env` (generated; both accounts exist and are exercised by `20`) |
| AVideo API secret (`Authorization: Bearer ...` for `signUp`) | database: `plugins.object_data` of the `API` plugin (read with the `db` helper of `tests/acceptance/lib.sh`); admin-level, never put it in a URL |
| Encoder to Streamer credentials | `avideo_encoder.streamers` (a revocable `_user_hash_` token per uploader) |
| Local development CA | `deployment/certs/ca.crt` (public) and its private key in the same gitignored folder |
| AVideo salt and DB settings | `videos/configuration.php` inside the media volume (so it is in media backups: encrypt them) |

### 9.4 Verified hooks and APIs for entitlements and payments (details: `docs/architecture/AVIDEO-INTEGRATION.md` sections 3 and 5)

| Need | Verified extension point | Verified how |
|---|---|---|
| May user U watch video V (page, embed, API) | `PluginAbstract::userCanWatchVideo($users_id, $videos_id)` -> +1 / -1 / 0, aggregated by `AVideoPlugin::userCanWatchVideo()` (`plugin/AVideoPlugin.php:1707`), consumed by `User::canWatchVideo()` (`objects/user.php:1033`); `PlaybackAccess` (mandatory groups) is evaluated first | experiments `50`, `51` |
| Block direct media files | `PluginAbstract::xsendfilePreVideoPlay()` (no arguments; send a 403 and `exit`), called by `view/xsendfile.php:167` (mp4, webm, mp3, ogg) and `view/hls.php:69` (playlists) | experiments `50`, `51` |
| Who may upload | `userCanUpload` hook through `User::canUpload()` (`objects/user.php:3032`) | code only (U6) |
| New user / video ready / video changes | `onUserSignup`, `onEncoderNotifyIsDone`, `afterNewVideo`, `onVideoSetOnly_for_paid`, `beforeSaveVideo` | code; `onUserSignup`/`onEncoderNotifyIsDone` wired in the skeleton |
| Own HTTP endpoints, API | `plugin/MagicBusiness/Controllers/*.json.php`; `API_get_*` / `API_set_*` through `plugin/API/API.php` | `30` (status API, migrate endpoint) |
| Background work | `executeEveryMinute()` through the Scheduler plugin (cron as `www-data`) | cron verified in `10`; hook code only |
| Payment webhooks and idempotency | Stripe `plugin/StripeYPT/ipn.php` (signature check), PayPal `plugin/PayPalYPT/webhook.php`, `YPTWallet::processPaymentOnce()` (`plugin/YPTWallet/YPTWallet.php:414`: named lock + transaction + processed-payment log) | source read; not exercised live |

**Does the playback hook cover direct HLS and MP4 URLs?** Partly. The file hook (`xsendfilePreVideoPlay`) is enforced for direct `.mp4`
URLs and for HLS **playlists**; the core itself never checks direct files (without a plugin a paid-only MP4 answers 200).
It does **not** cover `.ts` segments, audio playlists or thumbnails, and any client can skip it with `?ignoreXsendfilePreVideoPlay=1`
(K3-K6). Verdicts on the page/API path are cached up to 600 s per session, so revocation must also be enforced on the uncached file hook.

### 9.5 First tasks for Phase 1 (ordered; the reasoning is in `AVIDEO-INTEGRATION.md` section 8)

1. Add the web-server rules for K3 and the `?download=` / trusted-User-Agent paths of `view/hls.php` in
   `deployment/streamer/apache/app-common.conf.tmpl`; re-run `51` (its `KNOWN` for the bypass must become `PASS`).
2. Decide the delivery model with the owner: MP4 + hook + rules (recommended, verified) versus HLS with an own key endpoint (spike, UNVERIFIED).
3. Replace `PlaybackProbe` by the Entitlement Service behind both hooks (fail closed; keep the probe tests as wiring regression tests).
4. Design the ledger in integer minor units (not the float wallet), webhook handling, refunds and chargebacks as first-class events (`SECURITY-DESIGN.md` section 4).
5. Give the Encoder its own database account (today one account has all privileges on both schemas).
6. Review the default-enabled plugins that need services this stack does not run (`Live`, `Meet`, `YPTSocket`, `User_Location`) and deactivate what is not needed.
7. Put the plugin test command and `tests/acceptance/run-all.sh` into CI; keep `AvideoContractTest` as the upgrade gate.
8. Cosmetic: rename the Apache override so it sorts after Ubuntu's `security.conf` (K7) at the next image rebuild.

### 9.6 Risks and open questions

| # | Risk or question | Why it matters |
|---|---|---|
| R1 | **Delivery model** (MP4 now; HLS needs an own key endpoint) | decides how strong "video protection" can be; encrypted HLS from the Encoder is unplayable here |
| R2 | Media gaps K3-K6 until the web-server rules exist | a paying-only video can be fetched by URL manipulation or by an unguessable-URL leak |
| R3 | No payment flow has been run on this stack; PayPerView, Subscription, FansSubscriptions are paid and absent (U1) | the whole purchase path is custom work; provider choice, currency and test-mode credentials are open (owner) |
| R4 | DRM and screen recording cannot be prevented by this platform (see `SECURITY-DESIGN.md` section 6) | set expectations; watermarking or signed short-lived URLs are the realistic deterrents |
| R5 | AVideo releases often and the Encoder had a crash bug in a main format | upgrades need the contract test, the acceptance suite and a restore drill first |
| R6 | Docker VM has about 2.8 GiB RAM, one encode at a time, tiny test clips only | production needs real sizing; long videos were not encoded |
| R7 | Public sign-up has a CAPTCHA that tests deliberately do not solve; tutor onboarding therefore needs an admin-driven route | Phase 1 identity design (admin creates or approves tutors) fits, but the member sign-up form is only manually testable |
| R8 | Real-browser playback still BLOCKED (B1) | do it once the owner trusts the dev CA or approves a headless browser |
| R9 | One shared database account (S7); secrets in container environment (S9); logs contain request URLs (S8) | production hardening list in `SECURITY-DESIGN.md` |
| R10 | `restore.sh` never executed (U8) | rehearse it on a spare host before launch |

Questions for the owner: payment provider(s) and currencies at launch; whether MP4 delivery is acceptable or HLS/DRM-like
protection is a hard requirement; production domain, TLS and Encoder placement; which stock AVideo features
(live, meetings, comments, social login) must be switched off; how tutors are onboarded (admin created vs application).
