# MagicHand - AVideo integration contract (Phase 0 result; Phase 1 result in section 9)

How MagicBusiness plugs into the unmodified AVideo `v29.10.0` / Encoder `v8.7.0`, which extension
points were **verified** (code reading + experiment), and what Phase 1 must build around the gaps.
The evidence for every statement is in `docs/phase-0/CODEBASE-RECONNAISSANCE.md` (file/line references)
and `docs/phase-0/ACCEPTANCE-REPORT.md` (commands and output). Items not verifiable here are **UNVERIFIED**.

## 0. Where the twelve required topics are

The Phase 0 brief asked for twelve topics. The short pointer file that used to list them (`docs/PHASE-0-AVIDEO-INTEGRATION.md`) was removed in the
review fixes of 2026-12-15; its map lives here. The content is in this document and in `docs/phase-0/CODEBASE-RECONNAISSANCE.md` (the evidence:
file / class / method / line references into AVideo v29.10.0 and Encoder v8.7.0, and the UNVERIFIED register). Paths are relative to `docs/`.

| Required topic | Where |
|---|---|
| AVideo version and installation details | `phase-0/CODEBASE-RECONNAISSANCE.md` (header), `phase-0/DEPLOYMENT.md` sections 1-4 |
| Plugin architecture findings | `phase-0/CODEBASE-RECONNAISSANCE.md` section 1 |
| Available hooks | `phase-0/CODEBASE-RECONNAISSANCE.md` section 1 ("Hooks relevant to MagicHand"), `architecture/AVIDEO-INTEGRATION.md` section 3 |
| Available API endpoints | `architecture/AVIDEO-INTEGRATION.md` section 3 ("Endpoints verified against the live stack") |
| User model integration | `phase-0/CODEBASE-RECONNAISSANCE.md` section 2, `architecture/AVIDEO-INTEGRATION.md` section 4 |
| Video model integration | `phase-0/CODEBASE-RECONNAISSANCE.md` section 3 |
| Payment integration | `phase-0/CODEBASE-RECONNAISSANCE.md` section 6, `architecture/AVIDEO-INTEGRATION.md` section 7 |
| Wallet integration | `phase-0/CODEBASE-RECONNAISSANCE.md` section 6 ("Payment callback flow and wallet recording") |
| Permission integration | `phase-0/CODEBASE-RECONNAISSANCE.md` sections 4-5, `architecture/AVIDEO-INTEGRATION.md` section 5 |
| Known limitations | `architecture/AVIDEO-INTEGRATION.md` sections 5-6, `architecture/SYSTEM-ARCHITECTURE.md` section 8, `phase-0/CODEBASE-RECONNAISSANCE.md` section 7 |
| Required custom development | `architecture/AVIDEO-INTEGRATION.md` section 8 |
| Third-party plugin dependencies | `phase-0/CODEBASE-RECONNAISSANCE.md` section 6 (present or absent, free or paid, source readable) and `architecture/AVIDEO-INTEGRATION.md` section 7: MagicBusiness depends on **no** other plugin today; the free in-tree YPTWallet, StripeYPT and PayPalYPT are optional adapters; the paid ones (PayPerView, Subscription, FansSubscriptions, VideoHLS, SecureVideosDirectory) are absent and not assumed (UNVERIFIED) |

## 1. Rules of the integration

1. **No core edits, no edits to other plugins.** The Streamer image holds the exact `git archive` of the
   pinned tag (`tests/acceptance/15-no-core-modification.sh` compares every tracked file with upstream:
   76,327 identical, 0 changed, 0 missing). Only `plugin/MagicBusiness` is bind-mounted.
2. **Own state only.** MagicBusiness creates and migrates tables prefixed `mh_` and nothing else
   (`tests/acceptance/30` proves that every table in the DB is AVideo's own or `mh_*`). No foreign keys into AVideo
   tables (AVideo may truncate/restore its own schema); reference `users.id` / `videos.id` by value and
   re-validate on use.
3. **One adapter.** Only a thin adapter layer may call AVideo classes (`User`, `Video`, `UserGroups`,
   `AVideoPlugin`, `PlaybackAccess`); services and models are pure PHP and unit-testable without AVideo.
4. **AVideo fields editable by a tutor are untrusted.** A tutor can change title, privacy groups and the
   `only_for_paid` flag of their own videos (`objects/videoAddNew.json.php`, `Video::canEdit()`); prices,
   plans and entitlements live in `mh_*` only.
5. **Re-check server-side.** Every Controller/Service verifies authentication, authorization, CSRF and input
   itself; views never decide. AVideo's `globalToken` is not a CSRF defence (not session-bound) - use
   `Services/Csrf.php`.
6. **Pinned and contract-tested.** `plugin/MagicBusiness/tests/Unit/AvideoContractTest.php` reads the real AVideo
   source of the pinned release and fails when a relied-on extension point changes. Run it after every upgrade
   (`bash deployment/scripts/run-tests.sh`).

## 2. What exists in the skeleton (Phase 0)

| Piece | File | Notes |
|---|---|---|
| Plugin class | `plugin/MagicBusiness/MagicBusiness.php` | UUID `bdd6721a-a0ed-4896-bd2d-5a40db0bc742` (never change), tags `FREE, MONETIZATION, UNDERDEVELOPMENT`, version from `version.json` (`0.1.0`, max 6 chars: `plugins.pluginversion` is `varchar(6)`) |
| Config | `getEmptyDataObject()` | `logLevel`, `playbackProbeMode/VideoIds/UserIds` (probe is **off** by default) |
| Migrations | `Services/Migrator.php`, `install/migrations/NNNN_*.sql` (+ `.down.sql`), `install/migrate.php` (CLI `status|up|down N`), `updateScript()` | checksums, advisory lock, rollback; `mh_schema_migrations`, `mh_plugin_meta` |
| `install/install.sql` | line-based (AVideo's executor runs one statement per line) | creates only `mh_*` tables, idempotent |
| Admin page | `index.php` (admin only), `Controllers/migrate.json.php` (POST, admin + Origin + session-bound CSRF) | status + "apply migrations" |
| API | `API_get_status` -> `plugin/API/get.json.php?APIName=status&APIPlugin=MagicBusiness` | liveness for everyone, details for admins |
| Hooks | `userCanWatchVideo`, `xsendfilePreVideoPlay` (probe only), `onUserSignup`, `onEncoderNotifyIsDone` (debug log only) | inert unless the probe is switched on |
| Logging | `Services/Logger.php` -> AVideo `_error_log()`, always through `Services/Redactor.php` | no secrets in logs (`30` step 6) |
| Tests | `plugin/MagicBusiness/tests/` (PHPUnit 12.5, 76 tests / 254 assertions) | `bash deployment/scripts/run-tests.sh`, scratch DBs `mh_test_*` only |
| Layer folders | `API/`, `Controllers/`, `Services/`, `Models/`, `Objects/`, `view/{admin,member,tutor}/` | `README.md` in each says what goes there |

Not built (Phase 1): orders, ledger, entitlements, memberships, payouts, referrals, portals.

## 3. Extension points Phase 1 will use (all verified in code; marked where also verified by experiment)

| Need | Extension point | Notes / limits |
|---|---|---|
| Decide "may user U watch video V" | `PluginAbstract::userCanWatchVideo($users_id, $videos_id)`: `+1` approve (first approval wins), `-1` deny (only if nobody approves), `0` no opinion. Experiment-verified (`50`, `51`). | Used by the watch page, embed, API and `view/hls.php`. Cached 600 s per PHP session (60 s file cache for anonymous visitors) - revocation is not immediate on this path. |
| Block direct media | `PluginAbstract::xsendfilePreVideoPlay()` called by `view/xsendfile.php` (mp4/webm/m3u8/mp3/ogg) and `view/hls.php`. Experiment-verified. | Takes no arguments; map the request to a video with `Video::getVideoFromFileName()` (see `Services/PlaybackProbe::requestedVideoId()`); deny with a real `403` and `exit`. Not cached. Gaps in section 5. |
| Who may upload | `PluginAbstract::userCanUpload($users_id)` (`+1`/`-1`) through `User::canUpload()` and therefore Encoder uploads | code-read only (U6) |
| React to a new user | `onUserSignup($users_id)` from `objects/userCreate.json.php:107` (also via the API sign-up) | |
| React to "video ready" | `onEncoderNotifyIsDone($videos_id)` / `afterNewVideo($videos_id)` | status already `a` at that point |
| React to field changes | `onVideoSetStatus`, `onVideoSetOnly_for_paid`, `onVideoSetUsers_id`, `onVideoSetVideoGroups`, `beforeSaveVideo(Video $this): array` | can veto/alter saves |
| Mandatory membership rule | `playback_access_rules` (`PlaybackAccess`) + AVideo user groups (`UserGroups::updateUserGroups()`) | native, enforced before plugin grants on page/API/embed; **not** on direct media |
| Background work | `executeEveryMinute()` via the Scheduler plugin (cron as `www-data`) | one-minute granularity; keep jobs idempotent |
| Own HTTP endpoints | `plugin/MagicBusiness/Controllers/*.json.php` (full control over auth) or `API_get_*`/`API_set_*` (AVideo authenticates by session, `user`+`pass`, or `APISecret`) | API calls with credentials in the query string leak into access logs (`CustomLog /dev/stdout`): require POST + session |
| Admin UI | `getPluginMenu()` + `index.php` | |
| Provider webhooks (Stripe/PayPal) | own `Controllers/webhook-*.json.php`; AVideo's `autoCSRFGuard()` exempts `webhook*.json.php`/`ipn*.json.php` | verify provider signatures; copy the idempotency pattern of `YPTWallet::processPaymentOnce()` (`plugin/YPTWallet/YPTWallet.php:414`) |

### Endpoints verified against the live stack (all via `https://localhost:8443`, same-origin headers where AVideo's CSRF guard needs them)

| Endpoint | Auth | Used for | Verified |
|---|---|---|---|
| `POST /objects/login.json.php` | form `user`, `pass` | session login; JSON `isLogged/isAdmin/canUpload/id` | `20` |
| `POST /plugin/API/set.json.php?APIName=signUp` | `Authorization: Bearer <APISecret>` (admin-level secret; no CAPTCHA) | create member / tutor accounts | `20` |
| `GET /plugin/API/get.json.php?APIName=user_can_watch_video&videos_id=&users_id=` | none (reports for the `users_id` given) | verdict of the `userCanWatchVideo` aggregation | `50`, `51` |
| `GET /plugin/API/get.json.php?APIPlugin=MagicBusiness&APIName=status` | none (admins get details) | plugin liveness | `30` |
| `POST /objects/pluginSwitch.json.php`, `pluginAddDataObject.json.php`, `pluginRunUpdateScript.json.php`, `pluginRunDatabaseScript.json.php` | admin session (+ `globalToken` for the switch) | activate/deactivate, save config, update, run `install.sql` | `30`, `50` |
| `POST /objects/videoAddNew.json.php`, `/objects/videoDelete.json.php` | owner or admin | edit/delete a video (owner can set `only_for_paid`) | `40`, `50` |
| `POST /Encoder/objects/login.json.php` | Streamer user + password | Encoder session (stores a `_user_hash_` token) | `40` |
| `POST /Encoder/view/upload.php` (multipart field `upl`; options `inputLow`, `inputSD`, `inputAutoHLS`) | Encoder session of a user with `canUpload` | upload + queue an encode | `40` |
| `POST /Encoder/API/delete_queue.php` | Streamer credentials | remove a failed queue row | `40` |
| `/objects/aVideoEncoder.json.php`, `aVideoEncoderNotifyIsDone.json.php`, `aVideoEncoderReceiveImage.json.php` | called by the Encoder (same origin) | create the video row, deliver files, mark active | code-read; the effect is `40` |
| `GET /videos/<filename>/<file>.mp4`, `/videos/<filename>/index.m3u8` | none by default; hook if present | media | `40`, `50`, `51` |

Listing/search endpoints (`get_api_video`, `get_api_videos`, ... in `plugin/API/API.php`) exist and apply `PlaybackAccess::filterVideoRows()`; they were not exercised.
`GET /Encoder/API/submit_video.php` without input dies with a PHP fatal error (upstream); do not use it as a health check.

## 4. Roles mapping (decision for Phase 1, verified building blocks)

| MagicHand role | AVideo representation | Source of truth |
|---|---|---|
| Member | any logged-in user with `canUpload=0`, not admin | `users` + `mh_*` profile |
| Tutor | user with upload right (`users.canUpload=1` and/or `userCanUpload` hook `+1`) | `mh_*` tutor record; grant/revoke through `userCanUpload` so suspending a tutor really blocks uploads |
| Admin | `users.isAdmin=1` | AVideo |
| Membership / purchase entitlement | `mh_*` entitlement rows consulted by `userCanWatchVideo`; optionally mirrored to AVideo user groups so `PlaybackAccess` rules apply on pages | `mh_*` |

Verified with the test accounts `mh_member` and `mh_tutor` (`20-accounts.sh`): registration through the secret-authenticated
API, login, `canUpload` false/true, admin-only endpoints refuse both.

## 5. Playback authorization - what Phase 1 can and cannot rely on

> Phase 0 baseline, kept for the record. What Phase 1 changed (K3 to K6 closed, Entitlement Service behind both hooks): section 9.2.

Verified behaviour (experiments `50-playback-authorization.sh`, `51-playback-gaps.sh`, run on the live stack):

```
                         anonymous / non-entitled           entitled member        admin
watch page, API, embed   denied (userCanWatchVideo)         allowed                allowed
direct  .mp4 (hook on)   403 text/plain                     200 video/mp4          200
direct  .mp4 (no plugin) 200 video/mp4  <- core never checks                       200
index.m3u8, res*/index.m3u8 (hook on)   403                  200                    200
res*/index0.ts, audio_tracks/*/audio.m3u8   200 for everybody (static files)
enc_*.key                404 (route to the absent paid VideoHLS plugin)
```

Known holes (upstream behaviour, cannot be fixed in core; each one is reported as `KNOWN` by `51`):

| # | Hole | Mitigation without core changes (Phase 1 task) |
|---|---|---|
| H1 | `?ignoreXsendfilePreVideoPlay=1` on a media URL makes `view/xsendfile.php:166` skip the hook; any client can send it. Only CloneSite uses it (not enabled). | Vhost rule in `deployment/streamer/apache/app-common.conf.tmpl`: refuse (403) any `/videos/` request whose query string contains `ignoreXsendfilePreVideoPlay`. Re-run `51` section C: the `KNOWN` becomes `PASS`. **UNVERIFIED until implemented.** |
| H2 | `view/hls.php:105` trusts client-controlled `User-Agent` (`AVideoMobileApp`, `AVideoEncoder ...`, `AVideoStreamer`...) and a `CDN-Host` header; with `?download=1` it also skips the hook. Harmless here only because `configurations.allow_download=0` (`downloadHLS()` needs `CustomizeUser::canDownloadVideos()`). | Keep site downloads disabled, or refuse `?download=` and the trusted UAs on `/videos/` at the web server. |
| H3 | `.ts` segments, audio playlists/segments, thumbnails are static files without any check. | Accept the "unguessable directory name" model (upstream's), or put signed, short-lived URLs in front (vhost rewrite + a MagicBusiness endpoint); design decision for Phase 1. |
| H4 | Verdicts are cached: 600 s per session (`userCanWatchVideo`), 60 s anonymous (`canWatchVideoNOTLOGGED<id>`; crawler-class User-Agents such as curl's default read that file for up to 3 days, see reconnaissance section 5). | For revocation (refund/chargeback) rely on the **uncached** file hook (`xsendfilePreVideoPlay`), not on the page/API verdict; accept up to 10 minutes on the page path or add a session-cache purge on revocation. |
| H5 | Core refusal in `view/hls.php` is HTTP 200 with a text body, not 403. | Rely on the hook's real 403 for HLS/MP4. |

## 6. Delivery format decision (HLS vs MP4)

* Encoded HLS is AES-128 encrypted by the Encoder and the key route needs the paid VideoHLS plugin (absent):
  **HLS does not play**; the encrypted multi-bitrate variant (Encoder format 29) additionally crashes on v8.7.0
  (`Format::preProcessHLS`, see reconnaissance section 3).
* Working today: **progressive MP4** (`<filename>_Low.mp4`, `_SD.mp4`, Encoder formats 15-21) with HTTP range
  requests answered `206 video/mp4` and FFmpeg-decodable over the public HTTPS URL (`40`).
* Recommended Phase 1 default: MP4 + hook + vhost rules (H1/H2). If HLS is required later, run a **spike** for
  an own key endpoint: a vhost-level rewrite of `/videos/<dir>/enc_*.key` to a MagicBusiness controller that
  checks the entitlement and streams the key from the volume (no core edit; **UNVERIFIED** - the rewrite
  ordering against the generated `videos/.htaccess` has not been tested).
* The Encoder option "Dynamic HLS" (`inputAutoHLS=true`, format 30) is the only HLS format that completes on this version.

## 7. Payments

* Present and free, readable: YPTWallet, StripeYPT, PayPalYPT (`plugin/*`, not enabled). Absent and paid: PayPerView,
  Subscription, FansSubscriptions (and VideoHLS, SecureVideosDirectory, YPTStorage). Nothing was purchased.
* The purchase-to-access path of AVideo is implemented by the absent plugins; therefore MagicHand's order,
  ledger and entitlement logic is MagicBusiness's own (Phase 1). The free wallet is a possible adapter but stores
  floating-point balances (`DOUBLE(20,10)`) and never reverses credit on refunds: keep the authoritative ledger in
  integer minor units in `mh_*`.
* Webhook handling patterns to copy: signature verification before parsing (Stripe `ipn.php:23-53`), idempotency
  by provider payment id inside one DB transaction with a named lock (`processPaymentOnce`), whitelist of event
  types, no session/CSRF dependence, rollback so the provider retries.

## 8. Phase 1 prerequisites raised by Phase 0 (ordered)

> Status after Phase 1: section 9.7.

1. Add the vhost rules for H1/H2 and re-run `51` (expect no `KNOWN` for C).
2. Decide the media delivery model (MP4 only vs spike for an own key endpoint) - section 6.
3. Implement the Entitlement Service behind `userCanWatchVideo` + `xsendfilePreVideoPlay` replacing `PlaybackProbe`
   (keep the probe tests as regression tests for the wiring).
4. Give the Encoder its own DB user (today one `avideo` user has access to both databases) - see `SECURITY-DESIGN.md`.
5. Decide which default plugins to deactivate (`Live`, `Meet`, `YPTSocket`, `User_Location` need services that are not deployed).
6. Run the MagicBusiness test command and `tests/acceptance/run-all.sh` in CI.

## 9. Phase 1 result: what the integration does now

Everything in this section was observed on the live stack (scripts `50`, `51`, `80` of `tests/acceptance/`; evidence in
`docs/phase-1/ACCEPTANCE-REPORT.md`). No AVideo core or third-party plugin file was modified (`15-no-core-modification.sh`).

### 9.1 Hooks of `MagicBusiness.php` and what they do

| Hook (called by) | Behaviour | On error |
|---|---|---|
| `userCanWatchVideo` (watch page, embed, API `user_can_watch_video`) | one vote per request: +1 allowed, -1 denied, never 0, from `EntitlementService::decide()` | -1 (deny) |
| `xsendfilePreVideoPlay` (`view/xsendfile.php` for `/videos/<dir>/<file>.mp4|webm|mp3|ogg|m3u8`, `view/hls.php` for `index.m3u8`) | `MediaGuard::authorize()`: EVERY candidate filename of the request must map to a video and be allowed for the session user; answers HTTP 403 and exits; not cached, so a refund or revocation works on the next request | 403 |
| `userCanUpload` (Encoder login check, upload endpoints) | +1 ACTIVE tutor, -1 SUSPENDED tutor, 0 otherwise (AVideo's own flag then decides; the Phase 0 test tutor keeps `canUpload=1`) | 0 |
| `onUserSignup` | creates the MEMBER role row; records a referral from the cookie `mh_ref` (a bad code never breaks registration) | logged only |
| `executeEveryMinute` (Scheduler, cron every minute) | `Maintenance::minute()`: matures commissions, expires old pending orders, purges rate-limit rows | each step isolated, failures logged |

Entitlement decision order (`EntitlementService`): administrator allowed; a video without a product is visible only to its uploader;
the product's owner allowed; anonymous denied; DRAFT denied; an ACTIVE entitlement (purchase or administrator grant; permanent beats
timed; expiry compared with an injected clock) allowed; for a PUBLISHED product: free videos and sufficient membership tier allowed;
otherwise denied (an ARCHIVED product keeps only the entitlements that already exist). AVideo's own `only_for_paid` flag and user
groups do not influence the answer (owner decision 3). The development probe (`PlaybackProbe`) is inert unless `MH_ENV=development` and `MH_DEV_PLAYBACK_PROBE=1`
and only overrides the videos it lists; `50` and `51` use it to prove that both hooks are really wired.

### 9.2 The Phase 0 gaps, now

| # | Gap in Phase 0 | Phase 1 status | Evidence |
|---|---|---|---|
| H1 / K3 | `?ignoreXsendfilePreVideoPlay=1` skips the file hook | **closed**: Apache rule refuses it and every way of hiding the parameter name (percent escapes, `+`, `.`, `;`, `[]`, NUL, case) with 403, also on `view/xsendfile.php` directly | `51` section C (all PASS; Phase 0: KNOWN) |
| H2 / K6 | client-controlled trust signals in `view/hls.php` (`User-Agent: AVideo*`, `CDN-Host`, `?download=1`) | **closed**: refused on media routes unless the request comes from the loopback address; `download`, `cacheDownload`, `forceIndex`, `playHLSasMP4` refused | `51` section B |
| H3 / K4 | `.ts` segments, audio playlists, files in sub-directories, `convertedMP4` are static files no hook sees | **closed by not serving them**: only `/videos/[dir/]name.(mp4|webm|m3u8|mp3|ogg)` and `.../index.m3u8` reach PHP; everything else under `/videos/` that looks like media answers 403. Consequence: HLS is not delivered in Phase 1 (progressive MP4, owner decision 1). Thumbnails stay public on purpose | `50` section Q3, `51` section D/E, `40` section 5 |
| H4 / K5 | verdict caches (600 s per session on the watch page and API; 60 s anonymous) | **remains a core limitation**: a session that already asked keeps the cached verdict (deterministic once the session is open; a brand-new session sees the change at once). Mitigation: direct media is decided by the uncached hook, and the portal's `watch` action purges the cached verdict | `51` section D (KNOWN or fresh, both reported) |
| H5 | core refusal in `view/hls.php` is HTTP 200 with a text body | not relevant any more: our hook refuses with a real 403 before core's code runs | `51` section A |
| (new) | without a sale policy (or with the plugin's database unreachable) | the Entitlement Service refuses: fail closed | `50` section Q1, PluginContractTest |

### 9.3 AVideo behaviours discovered in Phase 1 (all in core, none changeable by a plugin)

1. **Request parameter rewriting.** `objects/security.php` runs on every request before any plugin code: `page`, `isAdmin`, `priority`, `totalClips`,
   `rowCount` become integers; every parameter whose name ends in `_id` becomes an integer (0 when empty or not a number); about
   thirty names (`type`, `email`, `key`, `link`, `search`, `user`, `pass`, `videoName`, ...) lose quotes or characters; `APIName` and
   `APIPlugin` keep only `[A-Za-z0-9_]`. The portals therefore use `?section=` instead of `?page=`, read integer ids, and a test scans
   for names that core rewrites (`AvideoRequestFilterTest`).
2. **Sign-up rate limit.** `plugin/API/API.php::checkRateLimit`: 10 sign-ups per 600 s per IP, only 2 for clients that `isBot()` classes
   as crawlers (curl's default User-Agent). The acceptance scripts use a browser-like User-Agent, create few users and wait when
   the limit answers. The limit is never lowered and the CAPTCHA is never involved (the official `signUp` API with the API secret).
3. **Cache header.** AVideo's `.htaccess` runs `Header set Cache-Control "max-age=1, private, must-revalidate"` on every `.php`
   response and thereby replaces the `no-store` that PHP sends. Our own Apache rule restores `no-store` for the portal paths.
4. **The verdict cache needs an open session.** `ObjectYPT::setSessionCache` skips the cache when the session is not open at that moment, so
   whether a revocation stays invisible to a session that already asked depends on core's session handling of that request.
   After one request that opens the session the stale verdict was reproducible (3 of 3); without it the experiment flipped between
   stale and fresh. Assume stale: revocation is guaranteed only on the uncached file hook.
5. **Encoder and Streamer share a network namespace** (`network_mode: service:streamer`): restart both when the Streamer is restarted.
6. **Live plugin noise.** The stock `Live` plugin logs "RTMP Server ... OFFLINE" whenever AVideo's page layout renders a page, because
   the deployment has no RTMP server. Harmless; see 9.5.
7. **The aggregator order matters.** `AVideoPlugin::userCanWatchVideo()` returns true at the FIRST plugin that votes +1. Among the plugins that are
   active here none implements `userCanWatchVideo` or `xsendfilePreVideoPlay`; the free `BTCPayments` and `PayPalYPT` do implement
   `userCanWatchVideo` and must not be enabled next to MagicBusiness without review (they are not enabled).

### 9.4 Roles as built (supersedes section 4)

| MagicHand role | Source of truth | AVideo side |
|---|---|---|
| Member | `mh_user_roles` MEMBER row (created at sign-up) | any signed-in user |
| Tutor | `mh_tutor_profiles` status + `mh_user_roles` TUTOR (ACTIVE or SUSPENDED) | upload right through the `userCanUpload` hook; AVideo user groups are NOT synchronised (owner decision 3) |
| Admin | an active AVideo administrator (`users.isAdmin=1`, status active), OR a user with an ACTIVE ADMIN row in `mh_user_roles`, which only an AVideo administrator can grant or revoke (portal actions `grant_admin`, `revoke_admin`, audited) | AVideo administrators see the AVideo admin pages as before; a delegated MagicHand administrator sees only the MagicHand admin portal |

### 9.5 Stock plugins (owner decision 10: nothing was deactivated; recommendations only)

Active in the deployment: API, CookieAlert, CustomizeAdvanced, CustomizeUser, Gallery, Layout, Live, MagicBusiness, Meet, MobileManager,
NextButton, Permissions, PlayerSkins, PlayLists, ReportVideo, Scheduler, TheaterButton, User_Location, UserNotifications, YPTSocket.

| Plugin | Recommendation |
|---|---|
| Scheduler | **required**: it drives `executeEveryMinute()` (commission maturity, order expiry); the admin dashboard warns when the last run is older than five minutes |
| API | required (sign-up and sign-in API used by the acceptance scripts and by AVideo's own mobile clients) |
| Live, Meet, YPTSocket, User_Location | deactivate in production: they need services this deployment does not run (RTMP server, Jitsi, socket server, a 213 MB location database) and only add attack surface and log noise (finding S10; effect of deactivation still UNVERIFIED) |
| Permissions | keep, but never grant the upload permission to member groups: it also votes in `userCanUpload`; uploads must stay a tutor privilege |
| CustomizeUser | keep; check "users can upload" and registration settings (uploads must stay off for ordinary members; script 80 proves a new member cannot upload) |
| PlayLists, Gallery, PlayerSkins, others | keep; every playback still passes both hooks |
| BTCPayments, PayPalYPT, StripeYPT (installed, not enabled) | leave disabled: they vote in `userCanWatchVideo` or settle through YPTWallet; MagicBusiness has its own provider layer |

Risk: if the MagicBusiness plugin itself is deactivated, its hooks disappear and AVideo falls back to its native policy (only the
web-server rules still apply). Deactivation is an administrator action and is audited by AVideo; a guard that keeps `/videos/`
closed while the plugin is off is a documented follow-up.

### 9.6 Payments as built

YPTWallet is not used (floating point balances, no reversal on refunds). Providers sit behind one interface: the development
simulator (needs `MH_ENV=development`, `MH_DEV_PAYMENT_SIMULATOR=1` and `MH_PAYSIM_SECRET`), Stripe Checkout with our own signature verification
(UNVERIFIED against the live service: no keys were supplied and no account was created), and a documented PayPal stub (UNVERIFIED).
Only a verified webhook settles an order, exactly once (unique event id inside one transaction); see `docs/phase-1/API-SPECIFICATION.md`.

### 9.7 Phase 0 prerequisites list, status

1 done (K3 to K6 closed, script 51 PASS). 2 decided: progressive MP4; an own HLS key endpoint is a follow-up (the rewrite ordering against
the generated `videos/.htaccess` is still UNVERIFIED). 3 done (Entitlement Service behind both hooks; probe tests kept as wiring tests).
4 open (separate Encoder DB account). 5 recommendations in 9.5. 6 open (CI).
