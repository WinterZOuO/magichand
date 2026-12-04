# Phase 0 - Codebase reconnaissance (AVideo Streamer v29.10.0 / AVideo-Encoder v8.7.0)

Purpose: the facts Phase 1 needs about the unmodified upstream code, with the file and class/method
that proves each one. Everything here refers to the pinned releases only:

* Streamer `WWBN/AVideo` tag `v29.10.0`, commit `c9c724b87240d1c579add2bb0d478cdefb9cacf5`
* Encoder `WWBN/AVideo-Encoder` tag `v8.7.0`, commit `86c8f0d804ad1e0b2ab751eb6b0c39ec08c3cf2c`

Line numbers are valid for these commits only; `plugin/MagicBusiness/tests/Unit/AvideoContractTest.php`
re-checks the extension points MagicBusiness relies on after every upgrade. AVideo has no release
constant: `configurations.version` (`30.3` here) is the DB-schema marker, not the release tag.

Legend. **[C]** verified by reading the code at the cited place. **[E]** verified by experiment on the
running stack (script in `tests/acceptance/`, evidence in `docs/phase-0/ACCEPTANCE-REPORT.md`).
**UNVERIFIED** = could not be verified in this environment (reason given); do not build on it without a spike.

## 1. Plugin architecture

| Topic | Fact | Where |
|---|---|---|
| Contract | A plugin is `plugin/<Name>/<Name>.php` declaring a global class `<Name>` that extends `PluginAbstract`. Abstract methods: `getUUID()`, `getName()`, `getDescription()`. The folder name is sanitised to `[0-9a-z_]` and the class is created with `new <Name>()`. [C] | `plugin/Plugin.abstract.php:16-27`; `AVideoPlugin::loadPlugin()` `plugin/AVideoPlugin.php:387` |
| Registry | Table `plugins`: `id, uuid, status enum('active','inactive'), created, modified, object_data text, name, dirName, pluginversion varchar(6)`. Note `pluginversion` holds **at most 6 characters** (`0.1.0` fits, `10.12.3` would not). [C+E] | `objects/plugin.php` (class `Plugin`); live schema |
| Enabled set | `Plugin::getAllEnabled()` is the list every hook dispatcher iterates, in registry order. [C] | `objects/plugin.php:434` |
| Activate / deactivate | Admin-only `objects/pluginSwitch.json.php` (session admin + `globalToken`). Deactivation keeps the plugin's tables and data. [E: `30-plugin-lifecycle.sh`] | `objects/pluginSwitch.json.php` |
| Configuration | `getEmptyDataObject()` defines the defaults; the admin saves the JSON through `objects/pluginAddDataObject.json.php` into `plugins.object_data`; `PluginAbstract::getDataObject()` merges stored values over the defaults. A `{type:{...},value:...}` object renders a select box. [C+E] | `plugin/Plugin.abstract.php:205,331`; `AVideoPlugin::getObjectData()` `:513` |
| DB install | `install/install.sql` run by the admin "database script" button (`objects/pluginRunDatabaseScript.json.php`, a **line-based** SQL executor: one statement per line) and by `install/installPluginsTables.php`. [E] | `objects/pluginRunDatabaseScript.json.php` |
| Upgrade | `updateScript()` is called by `AVideoPlugin::updatePlugin()` (admin "update" button, `objects/pluginRunUpdateScript.json.php`); on `true` the version is stored with `Plugin::setCurrentVersionByUuid()`. [E] | `plugin/AVideoPlugin.php:1551`; `plugin/Plugin.abstract.php:36` |
| Admin menu | `getPluginMenu()` returns the HTML shown in the plugin list. | `plugin/Plugin.abstract.php:148` |
| Plugin API | `plugin/API/get.json.php` / `set.json.php` call `API::get()` / `API::set()`; for `APIName=x` core methods `get_api_x` win, otherwise the enabled plugin named by `APIPlugin` is asked for the static `API_get_x($parameters)` / `API_set_x`. Authentication per call: session, or `user`+`pass` parameters (rate limited to 10 per 300 s by `checkRateLimit('sign_in', 10, 300)`), or `APISecret` for admin-level calls (`isAPISecretValid()`). [C+E] | `plugin/API/API.php:148,191,213-228,6314` |
| Sign-up | `API::set_api_signUp()` includes `objects/userCreate.json.php` and skips the CAPTCHA only when a valid `APISecret` is sent; the hook `onUserSignup($users_id)` fires from `userCreate.json.php:107` for both paths. CAPTCHA is never bypassed by this project (the test accounts use the secret-authenticated API). [C+E] | `plugin/API/API.php:4389`; `objects/userCreate.json.php:32-45,107` |
| Default plugins | 20 plugins are active after the official install: API, CookieAlert, CustomizeAdvanced, CustomizeUser, Gallery, Layout, Live, MagicBusiness, Meet, MobileManager, NextButton, Permissions, PlayerSkins, PlayLists, ReportVideo, Scheduler, TheaterButton, User_Location, UserNotifications, YPTSocket. `Live`, `Meet` and `YPTSocket` need services this deployment does not run (RTMP, Jitsi, websocket server); their effect on the UI is **UNVERIFIED**; consider deactivating them in Phase 1. [E] | `plugins` table |

### Hooks relevant to MagicHand

All `AVideoPlugin::<hook>()` dispatchers loop over the enabled plugins and call the same-named method of
`PluginAbstract`, which defaults to "no opinion".

| Hook (override in the plugin) | Called from | Contract | Status |
|---|---|---|---|
| `userCanWatchVideo($users_id, $videos_id)` | `AVideoPlugin::userCanWatchVideo()` `plugin/AVideoPlugin.php:1707`, itself used by `User::canWatchVideo()` `objects/user.php:1033`, the API `get_api_user_can_watch_video` `plugin/API/API.php:1111` | `0` no opinion, `> 0` approve (first approval wins and returns at once, even for `only_for_paid` videos), `< 0` deny (only decides when nobody approves). Verdict cached per PHP session for 600 s and per request in a global; for anonymous visitors also in a 60 s file cache (see section 5, point 3). | [C+E] `50`, `51` |
| `xsendfilePreVideoPlay()` | `view/xsendfile.php:167` (mp4/webm/m3u8/mp3/ogg under `/videos/`), `view/hls.php:69` (HLS playlists) | No arguments, return value ignored. A plugin denies by sending its own response and `exit`ing. The request must be inspected (`$_GET['file']`, `['folder']`, `['videoDirectory']`). Not cached. See section 5 for what it does **not** cover. | [C+E] `50`, `51` |
| `userCanUpload($users_id)` | `AVideoPlugin::userCanUpload()` `:1644` via `User::canUpload()` `objects/user.php:3032` | `+1` grants upload (Encoder and `view/mini-upload-form/upload.php`), `-1` denies even if `users.canUpload=1`. | [C] (not exercised by experiment) |
| `onUserSignup($users_id)` | `objects/userCreate.json.php:107` | after a new `users` row | [C] (hook invoked is logged at debug level by MagicBusiness; not asserted) |
| `onEncoderNotifyIsDone($videos_id)`, `onReceiveFile`, `afterNewVideo` | `objects/aVideoEncoderNotifyIsDone.json.php:82-83` after `setAutoStatus(Video::STATUS_ACTIVE)` (`:64`) | the Encoder finished and the files are on the Streamer | [C] (the status flip itself is [E] in `40`) |
| `onNewVideo`, `onUpdateVideo`, `beforeSaveVideo(Video $_this): array`, `onDeleteVideo`, `onVideoSetStatus(...)`, `onVideoSetOnly_for_paid(...)`, `onVideoSetUsers_id(...)` | `AVideoPlugin` `:984,1001,1024,1052,2576,3059`; `Video::save()` / setters in `objects/video.php` | change notifications; `beforeSaveVideo` may veto/alter fields | [C] |
| `executeEveryMinute()` | `AVideoPlugin::executeEveryMinute()` `:3300`, driven by the Scheduler plugin (`cron` -> `plugin/Scheduler/run.php`) | background tick | [C]; the cron job itself is [E] (`10`) |

## 2. Users, authentication, sessions, groups

* **Tables** (`install/install.sql` of the pinned tag, live DB): `users` (`id, user, name, email, password varchar(145), isAdmin, status enum('a','i'), canStream, canUpload, canCreateMeet, canViewChart, emailVerified, channelName, externalOptions, ...`), `users_groups`, `users_has_users_groups`, `videos_group_view`, `categories_has_users_groups`, `users_groups_permissions`. [E]
* **Roles.** There is no tutor/member concept. AVideo has: administrator (`users.isAdmin`), uploader (`users.canUpload`, checked by `User::canUpload()`, `objects/user.php:3032`), streamer (`canStream`), plus fine-grained plugin permissions from the `Permissions` plugin (`getPermissionsOptions()`). A MagicHand "tutor" is therefore *a user with upload rights*, a "member" is any other logged-in user. [C+E: `20-accounts.sh` proves member `canUpload=false`, tutor `true`, neither admin]
* **Passwords.** Stored as `md5(whirlpool(sha1(password)))`, optionally salted (`encryptPassword()` `objects/functions.php:2471`, `encryptPasswordVerify()` `:2492`). Upstream documents the weak scheme as accepted legacy and marks migrating it as "do not fix". MagicHand therefore never stores or handles AVideo passwords itself. [C]
* **Login.** `objects/login.json.php` (JSON; returns `isLogged`, `isAdmin`, `canUpload`, `id`, and a `pass` field that is an encrypted, time-limited, revocable `_user_hash_...` token from `User::getUserPass()` / `User::getUserHash()` `objects/user.php:2146` - valid 7 days by default and bound to the current password hash, so a password change revokes it). Wrong passwords are rate limited (`User::TOO_MANY_FAILED_ATTEMPTS`). [C+E]
* **Sessions.** PHP sessions, stored in memcached in this deployment (`session.save_handler = memcached` appended to `/etc/php/8.5/apache2/php.ini` by the official image), cookie `PHPSESSID` with `Secure; HttpOnly; SameSite=None`. [E: `20-accounts.sh`]
* **CSRF / request trust.** `autoCSRFGuard()` (`objects/functionsSecurity.php:1105`) and `forbidIfIsUntrustedRequest()` (`:223`) compare Origin/Referer with the site; they are bypassed for the Encoder callbacks, `ipn*.json.php`, `webhook*.json.php` and `plugin/API/*`. AVideo's `globalToken` (`getToken()` `objects/functions.php:3833`, `verifyToken()` `:3873`) is **not bound to the session**; MagicBusiness therefore uses its own session-bound token (`Services/Csrf.php`). [C+E]
* **Groups.** `UserGroups::getUserGroups($users_id)` (`objects/userGroups.php:371`), `UserGroups::updateUserGroups()` (`:324`), `UserGroups::getVideosAndCategoriesUserGroups($videos_id)` (`:585`). A video (or its category) that has groups is visible only to users in one of them; no group = visible to everyone. Enforced in `User::canWatchVideo()` and `Video::userGroupAndVideoGroupMatch()` (`objects/video.php:6722`). Groups are the *native* way to model memberships. [C]
* **Mandatory group rule (new in this release line).** `PlaybackAccess` (`objects/PlaybackAccess.php`, table `playback_access_rules(scope enum('category','video'), scope_id, mode enum('require','unrestricted'), groups_json)`) is checked **before** any cached or plugin grant by `User::canWatchVideo()` / `canWatchVideoWithAds()` (`objects/user.php:1044,1151`), the watch page (`view/modeYoutube.php:42-50`), the embed (`view/videoEmbeded.php:74`), `view/infoFromURL.php:50` and the API listings (`plugin/API/API.php:1124,2022,4680,4839`). It is **not** referenced by `view/xsendfile.php`; `view/hls.php` reaches it only through `User::canWatchVideo()` when none of its trust shortcuts matches. Admin UI: `view/playbackAccess.php`. The table exists and is empty here. [C+E (table)]

## 3. Video model, ownership, upload, encoding

* **Table `videos`**: `id, title, clean_title, description, status varchar(16), users_id, users_id_company, categories_id, filename, type enum(...), duration, only_for_paid tinyint, video_password, can_download, can_share, encoderURL, filepath, filesize, publish_datetime, ...` [E: live schema]. The `filename` is the random directory/file base name under `videos/` (`video_<yymmddHHMMSS>_v<rand>`).
* **Status codes** (`Video::STATUS_*`, `objects/video.php:139-156`): `a` active, `k` active-and-encoding, `i` inactive, `e` encoding, `x` encoding error, `d` downloading, `t` transferring, `u` unlisted, `s` unlisted-but-searchable, `f` fans only, `h` scheduled, `p` unpublished, `c` draft, `b` broken (missing files), `r` recording.
* **Ownership.** `videos.users_id` (and `users_id_company`, treated as owner-equivalent). `Video::canEdit($videos_id, $users_id)` (`objects/video.php:4072`) = administrator, or `Permissions::canAdminVideos()`, or owner; `Video::userCanManageVideo()` (`:3757`). A tutor can therefore edit **title, groups, privacy and the `only_for_paid` flag of their own videos** through `objects/videoAddNew.json.php` [E: `50` does exactly this as the tutor]. Phase 1 must treat every AVideo field a tutor can change as untrusted input and keep prices and entitlements in `mh_*` tables.
* **Upload -> encode -> publish** [E: `40-upload-encode-play.sh`]
  1. The tutor logs in on the Encoder (`/Encoder/`, same origin) with Streamer credentials; the Encoder stores the credential for that Streamer user in `avideo_encoder.streamers` (for `mh_tutor` it holds a `_user_hash_` token, 131 characters).
  2. Upload to the Encoder (`API/submit_video.php` / `view/upload.php`). The Encoder asks the Streamer to create the `videos` row (`objects/aVideoEncoder.json.php`, requires `User::canUpload()` at `:176`, saves it with `Video::STATUS_ENCODING` at `:392`) and queues the job in `encoder_queue`.
  3. A worker (cron-started, concurrency 1 here) runs FFmpeg per `formats` row; `Encoder::sendFile()` (`objects/Encoder.php:2695`) posts the result and the Streamer **pulls** the files from the Encoder URL (`downloadVideoFromDownloadURL()` in `objects/aVideoEncoder.json.php:480`, guarded by `isSSRFSafeURL()`, which accepts only same-origin or public-IP URLs - the reason for the single-origin design in `SYSTEM-ARCHITECTURE.md`).
  4. `objects/aVideoEncoderNotifyIsDone.json.php` (needs `User::canUpload()` and `Video::canEdit()`) sets the video active (`setAutoStatus(Video::STATUS_ACTIVE)`) and fires `onEncoderNotifyIsDone` / `afterNewVideo`.
  Measured here (4 s 640x360 clip, 4-vCPU VM, Encoder concurrency 1): the Dynamic HLS video was `active` about 85 s after the upload call returned (223 s for the whole upload step of the script, including the Encoder login).
* **Encoder formats** (`avideo_encoder.formats`, 35 rows): MP4 Low/SD/HD (ids 15-21, codes in `formats.code`), WebM, MP3/OGG, and the HLS entries **29 "Multi Bitrate HLS VOD encrypted"** (option `inputHLS`) and **30 "Dynamic HLS"** (option `inputAutoHLS`, `objects/functions.php:616-632`).
* **Storage layout** (`Video::getVideosPaths()` `objects/video.php:5478`): `videos/<filename>/` holds the renditions; MP4 = `<filename>_Low.mp4`, `<filename>_SD.mp4`; HLS = `index.m3u8`, `res240/` `res360/` (`index.m3u8`, `index0.ts`), `audio_tracks/Default/audio.m3u8`, `enc_<id>.key`; thumbnails `.jpg/.gif/.webp`. All files are written by `www-data` into the persistent volume [E].

### Encoder findings that change the plan

1. **Encoder format 29 (`inputHLS`, the only *encrypted* multi-bitrate HLS) is broken in v8.7.0.** `Format::preProcessHLS()` (`objects/Format.php:417-426`) calls `make_path($destinationDir . "low")`; `make_path()` (`objects/functions.php:1178`) treats a path without trailing slash as a file and creates only its parent, so `low/`, `sd/`, `hd/` are never created, FFmpeg cannot write `low/index0.ts`, and the job ends with "Output validation failed: index.m3u8: output file is missing". Reproduced [E]; excerpt kept in `tests/.results/evidence-encoder-format29-failure.txt`. **Workaround that works [E]: format 30 "Dynamic HLS" (`inputAutoHLS=true`)**, which produces `res240/`, `res360/`, `audio_tracks/`.
2. **The HLS produced is AES-128 encrypted and the key cannot be fetched.** Playlists carry `#EXT-X-KEY:METHOD=AES-128,URI="../enc_<id>.key"`; the key is stored next to the segments. The vhost/`videos/.htaccess` rewrite `^([^/]+)/(.*).key$` sends key requests to `plugin/VideoHLS/downloadProtection.php`, which is part of the paid **VideoHLS** plugin and absent from the tree, so the request ends in **404** [E: `40` step 5, `50`]. Decrypting the first segment with the key read from the volume yields valid MPEG-TS (sync byte `0x47`), proving the encryption is sound and only the key route is missing. Consequence: **HLS as produced cannot be played by any player in this deployment; MP4 progressive (`_Low.mp4`, `_SD.mp4`) is the working delivery.** Options for Phase 1 are listed in `AVIDEO-INTEGRATION.md` section 6.
3. **The Encoder container needs the PHP `pcntl` extension.** Without it `Encoder::exec()` (`objects/Encoder.php:1583-1640`) falls back to `exec(replaceFFMPEG($cmd))`; `replaceFFMPEG()` (`objects/functions.php:47`) inserts `-user_agent "AVideoEncoder localhost FFMPEG"` before `-i`, and FFmpeg 7.1 rejects that option for local inputs ("Option user_agent not found", exit 8) [E: both links reproduced inside the container in this session: the generated command, and FFmpeg's exit 8]. `deployment/encoder/Dockerfile` adds `pcntl` on top of the unmodified official image. (An end-to-end encode on an image *without* `pcntl` was observed by the earlier Phase 0 agent but not repeated by the final session.)
4. The official Encoder image has no `php.ini`, so PHP development defaults leak "Deprecated" notices into JSON responses and break session cookies on PHP 8.2; `deployment/encoder/99-magichand.ini` turns `display_errors` off. [C]
5. Ubuntu's `mime.types` maps `.ts` to `text/vnd.trolltech.linguist`; `AddType video/mp2t .ts` in the vhost fixes it [E: segments now `video/mp2t`].

## 4. Where permissions are enforced (matrix)

`+` = enforced by AVideo core, `plugin` = enforced only through a plugin hook, `-` = not enforced. Verified by `tests/acceptance/50` and `51` unless noted.

| Access path | status / owner-inactive | groups + `PlaybackAccess` | `only_for_paid` | plugin `userCanWatchVideo` | plugin `xsendfilePreVideoPlay` |
|---|---|---|---|---|---|
| Watch page `view/modeYoutube.php`, embed, API `user_can_watch_video` | + | + | + (denied unless a plugin approves) | + | n/a |
| Playlist `/videos/<dir>/index.m3u8` (`view/hls.php`) | via `User::canWatchVideo()` unless a trust shortcut matches (see section 5) | same | same | same | plugin (hook runs before the core check; observed on every request here) |
| Direct `/videos/<dir>/<file>.mp4/.webm/.mp3/.ogg` (`view/xsendfile.php`) | **-** | **-** | **-** | **-** | plugin - but skipped by `?ignoreXsendfilePreVideoPlay=1` |
| HLS segments `*.ts`, `audio_tracks/*/audio*.m3u8`, thumbnails | **-** (static files) | - | - | - | - |
| AES key `enc_*.key` | n/a (route to absent paid plugin: 404) | | | | |

Upstream documents the unprotected static media as deliberate ("sites that need file-layer ACLs use
SecureVideosDirectory", a paid plugin that is absent) in comments in `view/xsendfile.php:159-165`,
`view/hls.php:86-104` and `objects/htaccess_for_videos.conf`.

## 5. Playback authorization - the key question

**Which hook allows or denies playback of a given video for a given user?**
`PluginAbstract::userCanWatchVideo($users_id, $videos_id)` (returns 0 / +1 / -1), aggregated by
`AVideoPlugin::userCanWatchVideo()` (`plugin/AVideoPlugin.php:1707-1778`) and consumed by
`User::canWatchVideo()` (`objects/user.php:1033`). Aggregation, verified by experiment `50`/`51`:

1. `PlaybackAccess::isAllowed()` (mandatory groups) is evaluated first and cannot be overridden by plugins.
2. Per plugin in registry order: **+1 approves immediately and wins** (also over `only_for_paid`); a **-1 only matters if nobody approves**; the core default for `only_for_paid=1` is "deny unless approved".
3. The answer is cached: in a request-global, in the PHP session for **600 s** (`ObjectYPT::getSessionCache("userCanWatchVideo(u, v)", 600)`), and for anonymous visitors `User::canWatchVideo()` keeps a **60 s** file-cache verdict per video (`canWatchVideoNOTLOGGED<id>`, `objects/user.php:1049-1056`). Revocation is therefore **not immediate** on this path: observed `userCanWatchVideo=true` in an old session after the grant was removed, `false` in a new session [E: `51` section D]. **Crawler caveat [C]:** AVideo's `isBot()` (`objects/functionsSecurity.php:422`) classes an empty User-Agent and any UA containing words such as `curl`, `bot`, `fetch`, `google` as a crawler; for those clients `ObjectYPT::getCache()` (`objects/Object.php:714`) forces `lifetime = 0`, which means the file cache's maximum age (`objectCacheMaxAge`, 3 days), and `setCache()` writes nothing. A curl-based client can therefore keep reading an anonymous verdict that a browser wrote long ago (observed once in the first consolidated run: curl still received the real playlist 90 s after a video was flagged paid-only; this is consistent with the code path above but the stale entry was not isolated experimentally). The acceptance script `51` therefore measures the 60 s window with a browser-like User-Agent; do not use curl-class clients to judge cache behaviour.

**Does it cover direct HLS / MP4 URLs?** Not by itself - `userCanWatchVideo` is only consulted by the watch
page, embed, API and (conditionally) `view/hls.php`. The file-layer hook is `xsendfilePreVideoPlay()`.
Observed on the running stack (probe plugin = MagicBusiness `Services/PlaybackProbe.php`):

| Case | Result |
|---|---|
| Paid-only video, no plugin: watch API | denied [E] |
| Same video, direct `/videos/<dir>/<file>_Low.mp4`, anonymous, no plugin | **200 `video/mp4`** (core serves it) [E] |
| Hook active (grant for one member): direct MP4 for anonymous / non-granted user / ranged request | **403 `text/plain`**; granted member 200 `video/mp4`; admin 200 [E] |
| Hook active (deny): `index.m3u8`, `res360/index.m3u8` | 403 [E] |
| Hook active: `res360/index0.ts` segment, `audio_tracks/Default/audio.m3u8` | **200** - not protected [E] |
| Key `enc_*.key` | 404 (route to absent plugin) [E] |
| Hook active (deny) + `?ignoreXsendfilePreVideoPlay=1` on the direct MP4 URL | **200 `video/mp4` - the hook is skipped** [E: `51` C]. `view/xsendfile.php:166` runs the hook only if `isAVideoEncoderOnSameDomain() || empty($_GET['ignoreXsendfilePreVideoPlay'])`, and `isAVideoEncoderOnSameDomain()` is decided from the request's User-Agent, so any client can skip it. The only in-tree user of the parameter is `plugin/CloneSite/cloneClient.json.php:231`. |
| Core refusal in `view/hls.php` (no plugin) | **HTTP 200** with body `HLS.php Can not see video [id] ...` and content type `application/vnd.apple.mpegurl` (players just fail to parse it); the hook's refusal is a real **403** [E: `51` A] |
| Spoofed `User-Agent: AVideoMobileApp` on the playlist | does not beat the hook (403); `view/hls.php:105` would let it past the **core** check (`isAVideoUserAgent() || isAVideoEncoderOnSameDomain() || isCDN() ...`, all client-controlled), upstream marks this "do not fix" [C] |
| `?download=1` / `?playHLSasMP4=1` | `?download=1` skips the hook (`hls.php:68`) but `downloadHLS()` (`objects/functions.php:6139`) needs `CustomizeUser::canDownloadVideos()`, which is off here (`configurations.allow_download=0`): 0 bytes delivered [E]. If an operator enables site downloads this path becomes a bypass **[C]**. `playHLSasMP4` does not skip the hook [E]. |

Conclusion: **there is one real server-side decision point for a specific video and user - the pair
`userCanWatchVideo` (page/API) + `xsendfilePreVideoPlay` (files) - and it does not by itself protect
segments, audio playlists, thumbnails or requests carrying `?ignoreXsendfilePreVideoPlay=1`.** The
mitigations Phase 1 must put in place at the web-server layer (no core edit) are in
`AVIDEO-INTEGRATION.md` section 5.

## 6. Commercial and payment plugins

Source of the "free or paid" column: the `PluginTags::$FREE` tag in the plugin's own class, and the vendor
marketplace JSON that AVideo's own admin page consumes (`view/managerPlugins_body.php:873`,
`https://streamphp.com/marketplace/plugins.json`, read-only, no purchase). The marketplace lists prices
(field `price`, currency not stated): PayPerView 59.99, Subscription 59.99, FansSubscriptions 59.99,
VideoHLS 59.99, YPTStorage 59.99, SecureVideosDirectory 29.99. YPTWallet, StripeYPT and PayPalYPT are not
listed there (they ship in the open-source tree).

| Plugin | In the pinned tree | Free / paid | Source readable | Enabled here | Notes |
|---|---|---|---|---|---|
| **YPTWallet** | yes (`plugin/YPTWallet`, 1437-line main class) | free (`$FREE`) | plain PHP (`php -l` ok, no encoder markers) | no (not installed in `plugins`) | wallet + `wallet_log`, `addBalance`, `transferBalance`, `processPaymentOnce` |
| **StripeYPT** | yes | free | plain PHP | no | webhook `plugin/StripeYPT/ipn.php`, signature verified with `\Stripe\Webhook::constructEvent` (`:23-53`), handles `payment_intent.succeeded`, `invoice.payment_succeeded`, `charge.succeeded` |
| **PayPalYPT** | yes | free | plain PHP | no | webhook `plugin/PayPalYPT/webhook.php` (`PAYMENT.SALE.COMPLETED/PENDING/DENIED/REFUNDED/REVERSED`), also `ipn.php`, `ipnV2.php` |
| **PayPerView** | **no** | **paid** (marketplace) | not obtained | - | referenced by `PlaybackAccess::purchaseOfTitleSatisfiesRule()`, `Video::allowFreePlayWithAdsIsEnabled()`, `plugin/YPTWallet/buy.php:51-79`; everything about its tables, hooks and purchase flow is **UNVERIFIED** |
| **Subscription** | **no** | **paid** | not obtained | - | **UNVERIFIED** |
| **FansSubscriptions** | **no** | **paid** | not obtained | - | **UNVERIFIED** |
| VideoHLS | no | paid | not obtained | - | owns the HLS key route (`videos/.htaccess` -> `plugin/VideoHLS/downloadProtection.php`) |
| SecureVideosDirectory | no | paid | not obtained | - | upstream's answer to unprotected media (tokens via `xsendfilePreVideoPlay`) |
| YPTStorage | no | paid | not obtained | - | cloud storage |
| AuthorizeNet, RazorPayYPT, BTCPayments (`UNDERDEVELOPMENT`), BlockonomicsYPT (`DEPRECATED`), MonetizeUsers | yes | `AuthorizeNet` has no `$FREE` tag (not investigated further); the others free | plain PHP | no | not used by MagicHand |

No paid plugin was bought, installed or worked around. Phase 1 therefore has to implement its own
entitlement checks (via the two hooks above) and its own order/ledger logic; it must **not** assume
PayPerView/Subscription/FansSubscriptions behaviour.

### Payment callback flow and wallet recording (free plugins, read from source) [C]

1. Browser pays at the provider (Stripe PaymentIntent / PayPal checkout). The provider calls the plugin's
   webhook with no session and no Origin header (hence `autoCSRFGuard()` exempts `ipn*`/`webhook*`).
2. Stripe: `ipn.php` verifies `HTTP_STRIPE_SIGNATURE` against the configured signing secret(s) and only
   processes whitelisted event types. PayPal: `webhook.php` verifies the webhook signature before using the payload.
3. The credit is applied by `YPTWallet::processPaymentOnce($provider, $paymentIds, $users_id, callable $process, $options)`
   (`plugin/YPTWallet/YPTWallet.php:414`): takes a named MariaDB lock (`GET_LOCK`), opens a transaction,
   returns early when `WalletLog::hasProcessedPayment()` already knows one of the payment ids (**idempotent
   re-delivery**), runs the callback (`addBalance()` `:553` locks the wallet row `FOR UPDATE` while the transaction is active), records
   `WalletLog::addProcessedPayment()` per id and commits; any exception rolls everything back so the provider
   retries. `runPaymentStep()` (`:511`) wraps optional follow-ups in a savepoint.
4. `wallet(id, users_id, balance DOUBLE(20,10), ...)` and `wallet_log(id, wallet_id, value DOUBLE(20,10), description, status enum('pending','success','canceled'), json_data, ...)`
   (`plugin/YPTWallet/install/install.sql`) record every movement; transfers between users go through `transferBalance()` (`:654`) and the
   site-owner split helper `transferAndSplitBalanceWithSiteOwner()` (`:762`).
5. **Refunds/chargebacks never take credit back**: PayPal's `webhook.php:63-69` only marks the checkout `refunded` ("refunds and reversals never add credit or access, and AVideo does not take back a credit"). Phase 1 owns refund and chargeback handling.
6. **Money is floating point** (`DOUBLE(20,10)`); MagicBusiness must keep its own ledger in integer minor units and use the wallet, if at all, only as an adapter. Purchase *enforcement* for videos is in the absent PayPerView/Subscription plugins and is **UNVERIFIED**; the only enforcement code available for review is the core `only_for_paid` flag, the `userCanWatchVideo` aggregator and `PlaybackAccess`.

## 7. UNVERIFIED register

| # | Item | Why unverified |
|---|---|---|
| U1 | PayPerView / Subscription / FansSubscriptions / VideoHLS / SecureVideosDirectory behaviour, tables, hooks | paid; not in the tree; not purchased |
| U2 | Production Let's Encrypt/certbot behind this compose file | dev run only (documented approach in `DEPLOYMENT.md`) |
| U3 | A remote Encoder host with a public IP | not built |
| U4 | Playback in a real browser | the built-in browser rejects the local-CA certificate (`ERR_CERT_AUTHORITY_INVALID`); trusting a CA is a system-trust change that was not made without approval. Protocol-level playback (manifest/segments/ranges) and FFmpeg full decode over HTTPS were verified instead |
| U5 | Effect of the default-enabled `Live`, `Meet`, `YPTSocket` plugins without their services | not exercised |
| U6 | `userCanUpload` hook (`+1/-1`) end to end | code-read only |
| U7 | Encoder DB schema upgrades on container start (Encoder `update/` scripts) | not exercised; check the Encoder admin page after an upgrade |
| U8 | `restore.sh` end to end | destructive; the restore of the SQL dump and of one media file was drilled non-destructively by `verify-backup.sh` |
| U9 | Behaviour of the once-per-session hook marker in `view/hls.php:66-71` | the hook ran on every playlist request in these experiments (the marker did not persist), but the code intends once per session; design for either |
