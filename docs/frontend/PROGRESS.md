# Frontend branding ("approach A") - progress log (resume point)

Updated after every step. If a session is interrupted, resume from "Next step". Nothing is committed (the owner reviews and
commits). No core or third-party plugin file is touched; deliverables live in `plugin/MagicBusiness/`, `deployment/`,
`tests/`, `docs/frontend/` and AVideo's own settings (DB + uploaded logo/favicon under `videos/`).

## Steps

| # | Step | State |
|---|---|---|
| 0 | Read the required documents, brand assets, plugin code | done |
| 1 | Reconnaissance of AVideo v29.10.0 -> `docs/frontend/THEME-RECONNAISSANCE.md` | done |
| 2 | Playwright image pulled, "before" screenshots (1440 and 390 wide) | done (22 PNG in `docs/frontend/screenshots/before/`, taken before anything live was changed) |
| 3 | Design tokens + `assets/css/theme.css` + `getHeadCode()` | done (wired live; about 1,100 lines, one `<link>` in the head) |
| 4 | Brand assets (logo/favicon PNG/ICO generated in a container) + branding CLI + `deployment/scripts/apply-branding.sh` | done (23 plugin options, 3 files, 3 config columns; second run `0 change(s), 0 skipped`) |
| 5 | Portal restyle (`Html.php`, `Runner.php`, `NavLinks.php`), `__()` for new strings | done (escaping, CSRF, POST-only writes and role checks unchanged) |
| 6 | Tests (unit for head code / escaping / branding idempotency; acceptance script) | done (`ThemeTest`, `BrandingTest`, `AvideoBrandingStoreTest`, `HtmlRendererTest` +6, `AvideoContractTest` +1, `tests/acceptance/90-branding.sh`) |
| 7 | "After" screenshots | done (22 PNG in `docs/frontend/screenshots/after/`) |
| 8 | Full test runs: plugin suite, acceptance `30 51 80 90`, script `15` | done: plugin suite `OK (353 tests, 5063 assertions)`; final acceptance run 30 / 51 / 80 / 90 all PASS (36, 43 + 1 known, 207, 62 checks); script 15 `12 passed, 0 failed` |
| 9 | Docs: THEME-RECONNAISSANCE.md, THEME.md, README.md, DEPLOYMENT.md, tests/README.md | done (THEME.md section 9 holds the final numbers) |

## Next step

Nothing is left to do in this step. For the owner: look at the pictures in `docs/frontend/screenshots/after/`, answer the questions in `docs/frontend/THEME.md` section 11
(default language for Hong Kong first), then review and commit (nothing is committed; `git status` lists only the intended files).

## Log

- 2026-12-05 start: stack healthy (`docker compose ps`), working tree clean at `fbb8e03`. Playwright image chosen:
  `mcr.microsoft.com/playwright:v1.65.2-noble` (latest tag of the official MCR repository on 2026-12-05).
- 2026-12-05 step 1 done: reconnaissance written. Key findings: no `plugin/Customize` in v29.10.0; dark-mode switch is off
  (`Layout.canToogleDarkAndLightMode=false`) and `getBodyClass()` is never called, so branding is light-only; stock footer
  prints the exact AVideo version (hidden by theme.css, replaced via `getFooterCode()`); `configurations.description` is not
  rendered publicly in this version; `Layout::organizeHTML` defers links that carry `type="text/css"` so our link has none.
- 2026-12-05 inert files written (not wired, live site unchanged): `Services/Theme.php`, `Branding.php`, `BrandingStore.php`,
  `AvideoBrandingStore.php`, `install/branding.php`, `assets/css/theme.css` (v1), `assets/brand/*.svg`,
  `deployment/scripts/apply-branding.sh`, `build-brand-assets.sh`, `tests/visual/export-brand.mjs`, unit tests
  `BrandingTest.php`, `ThemeTest.php`, contract test additions, stub `getHeadCode/getFooterCode`.
  Draft of the restyled `Html.php` is OUTSIDE the repo (scratchpad `Html.php.draft`, lints clean) because
  `plugin/MagicBusiness` is bind-mounted: copy it over only after the "before" screenshots. (An accidental edit of the live
  `Html.php` was reverted from `git show HEAD:` within a minute; no screenshot was taken in between.)
- Still waiting for the Playwright image (pull ~0.4 MB/s on this connection). Poppins Bold/SemiBold + OFL cached in
  `tests/.results/brand-fonts` (git-ignored) for the logo export only.
- 2026-12-05 01:00 more inert work: `tests/acceptance/90-branding.sh` (idempotency, settings, stylesheet/footer via hooks, manifest,
  portals, kill switch), `tests/visual/export-brand.mjs` + `deployment/scripts/build-brand-assets.sh` (logo/favicon rendering in the
  Playwright container), HtmlRendererTest additions, `Theme::isSafeUrl` tightened. Staged unit run (live plugin + drafts copied to
  the scratchpad, test image): 64 tests, 440 assertions, 1 expected failure (brand PNG/ICO not generated yet).
- 2026-12-05 01:05 markup study from saved live HTML (scratchpad `html/`, signed in as the three test roles): the stock sidebar
  uses blue/green/red/grey `btn-block` buttons with inline radii and a "Change theme" Bootswatch submenu (Gallery option
  `allowSwitchTheme`, already planned false); the watch page is already styled by `view/css/videoDetails.css` (theme.css
  section 10 reduced to colours). theme.css sections 4 and 10 rewritten accordingly (still unreferenced by anything live).
- 2026-12-05 01:10 Playwright image arrived (2.58 GB). Edge headless (host, throw-away profile, scratchpad only, NOT a deliverable) was used
  for interim CSS previews against the real DOM while waiting. Findings that changed the plan: (1) the stock home page opens with a big
  autoplaying hero video + featured card that fill the first 900 px at 1440 wide, so no tutorial is visible without scrolling: Gallery `BigVideo`
  is now planned OFF (owner question); (2) the navbar logo shows at 44 px, where the tagline of the artwork would be 5 px high: `logo.png` and the
  footer's `logo-dark.png` are now compact lockups (icon + wordmark) at 2x, rendered as PNG (so the lettering is Poppins on every machine); the SVG
  copies in `assets/brand/` were removed (the sources stay in `docs/brand/`); (3) font stack gained Traditional-Chinese families.
- 2026-12-05 01:12 `run-capture.sh before` started (apt-get update inside the container is slow: about 28 KB/s from azure.archive.ubuntu.com).
  Prepared (not yet applied while the run is in progress): `tests/visual/Dockerfile` + `ensure-image.sh` (local tooling image = official image
  + libnss3-tools + Playwright library, built once), a new `in-container.sh`, `build-brand-assets.sh` already uses it.
- 2026-12-05 01:39 "before" screenshots done: 22 PNG (11 pictures at 1440x900 and at 390x844; tall pages are cut at 1764-2200 px) taken from the
  untouched stack with the local tooling image. Three problems found and fixed in the capture tooling, not in the product:
  (1) the watch page opened with AVideo's "Your Media is Muted" dialog over the player: the context now carries the cookie AVideo sets itself when a
  visitor presses "Don't show again" (`donotShowUnmuteAgain`, view/js/script.js showUnmutePopup), Chromium gets `--autoplay-policy=no-user-gesture-required`,
  and the watch-page shot pauses the player on a fixed early frame so the control bar is on the picture before and after;
  (2) two navigations as the tutor hung for 90 s (the previous page, the home page, keeps polling `Live/stats.json.php` from its live iframe): every shot now
  starts from `about:blank`, waits at most 45 s and has a second attempt on a fresh page (none was needed in the final run);
  (3) `certutil -N` on the already existing NSS database of the committed tooling image never returns: `in-container.sh` creates the database only when
  it is absent, re-imports the CA under one nickname, and wraps certutil in `timeout 60`. A run now takes about 2 min 40 s.
- Interpretation of the pictures (stock AVideo, en-US): AVideo logo, blue/red/green/grey sidebar buttons with a "Change theme" entry, an autoplaying
  hero video that fills the home page above the fold, plain Bootstrap tables in the portals, "Powered by AVideo" with a version number in the footer.
- 2026-12-05 later: brand assets built (`bash deployment/scripts/build-brand-assets.sh`, Playwright container): `logo.png` / `logo-dark.png` (890 x 200,
  ink-based crop so no empty band), `favicon.png` (512 x 512), `favicon.ico` (16/32/48 PNG-in-ICO); looked at all four.
- 2026-12-05 later: drafts wired into the live plugin (`MagicBusiness.php`, `Services/NavLinks.php`, `Controllers/Portal/Runner.php`, `Controllers/Portal/Html.php`),
  `bash deployment/scripts/apply-branding.sh` run: first run changed the settings, second run `0 change(s), 0 skipped`.
- 2026-12-05 later: bug found by the second apply (it still changed 16 options, then `check` found 13 differences): AVideo caches each plugin's option object per
  request and `setDataObject()` does not refresh the cache, so several writes in one process overwrote each other. Fix in `Services/AvideoBrandingStore.php` (the
  store keeps its own working copy of each plugin's options), new `tests/Unit/AvideoBrandingStoreTest.php` with a double that behaves like the AVideo cache
  (3 of its 5 tests fail when the old behaviour is put back). Verified live (22 options at that time, 23 after `BigVideoLive` was added, rechecked at the end): all options set to non-brand values, one `apply` (23 changes), `check` clean, second `apply` 0 changes.
- 2026-12-05 later: home page: the Gallery option `BigVideo=false` did not remove the autoplaying hero player (a different option, `BigVideoLive`, draws it from the Live
  stats); `BigVideoLive=0` added to the plan, `docs/frontend/THEME-RECONNAISSANCE.md` corrected. 2 (live only) is not used because it calls the Live stats service on every
  home page view (4-second timeout without a streaming server).
- 2026-12-05 later: `tests/acceptance/90-branding.sh` against the live stack: 3 failures, all on `/manifest.json` (HTTP 302 to the sign-in page). Cause: AVideo's
  `autoCSRFGuard` redirects requests without a same-origin Referer/Origin, which every browser sends; the test now sends them like a browser.
- 2026-12-05 later: "after" screenshots (22 PNG) taken and refined over several rounds; CSS fixes from what the pictures showed: logo size on a phone (AVideo caps
  `#mainNavbarLogo` at 95 px and 60 px below 400 px wide), tab pill radius, the footer band under short pages (a `box-shadow` extends the navy; `html:has()` was tried and
  dropped), the "Socket Disconnected" admin debug widget hidden in the capture (not in the product). Two problems of the capture tool fixed (not of the product): the
  mobile portal pictures showed AVideo's menu open from the previous page (the tool now closes it, the sidebar pictures keep it open), the logo lockup had empty space.
- 2026-12-05 later: plugin suite: `bash deployment/scripts/run-tests.sh` -> `OK (353 tests, 5063 assertions)` (7 min 52 s); counts updated in README.md,
  tests/README.md and docs/phase-0/DEPLOYMENT.md. Secrets check: the 7 secret values of `.env` and `deployment/local-credentials.env` were searched in the 79 changed or
  new files: no match.
- 2026-12-05 later: acceptance, first combined run `bash tests/acceptance/run-all.sh 30 51 80 90` (18 min): 30 `36 passed, 0 failed`; 51 `43 passed, 0 failed, 1 known-limitation` (the documented
  stale-verdict limitation, same as before this work); 90 `62 passed, 0 failed`; **80 `197 passed, 10 failed`** (baseline before this work: 207/0). A rerun of 80 alone gave the same 197/10.
  All ten failures follow from the check "a progressive MP4 file exists": the test lists the video folder at the first moment `videos.status` is `a`, and the MP4 was not there yet. Streamer log
  of that upload: `Video::setStatus(a)` at 17:26:10.4, then `clearCache()` took 3.88 s because its last step `Live::checkAllFromStats()` waits for the Live stats service (`http://live:8080/stat`,
  4 s timeout, no streaming server on this stack), and the MP4 was moved into place at 17:26:14.4. The call takes the whole timeout because names without an address fail slowly here today
  (`getent hosts live` 7.7 s and a made-up name 5.0 s inside the Streamer; 2.4 s on the Windows host against 0.08 s for a real name). Nothing of the branding is on this path (stock
  AVideo: `Video::setStatus` -> `clearCache` -> `Live::checkAllFromStats`). Whether the baseline had a shorter gap is UNVERIFIED (its container logs are gone). A background `docker build` of mine was
  running during the first combined run but the rerun (build finished) failed the same way, so it is not the cause.
- 2026-12-05 later: fix in the TEST, not in the product: `tests/acceptance/80-phase1-workflow.sh` waits (at most 60 s, shown in the log) for the MP4 file before reading its name; the check
  "a progressive MP4 file exists" itself is unchanged. Script 80 alone afterwards: `207 passed, 0 failed` (the first poll found the file "after ~5s").
- 2026-12-05 later: `bash tests/acceptance/run-all.sh 15` -> `12 passed, 0 failed` (no AVideo core or third-party plugin file differs from upstream).
- 2026-12-05 later: convergence rechecked with the final plan (23 options, after `BigVideoLive` was added): all 23 options put back to non-brand values with a throw-away helper, `check` = 23 changes,
  `apply` = 23 changes, `check` = 0 (planned state), `apply` = 0 changes, 0 skipped.
- 2026-12-05 later: the Dockerfile route verified: `docker build -f tests/visual/Dockerfile` under a throw-away tag (apt-get 13.5 min, npm 24 s), `in-container.sh` on it (CA import, Playwright library 1.65.2
  in /opt/pw, Chromium 159 started), image removed afterwards. The pictures were taken with the earlier local image (made by `docker commit`).
- 2026-12-05 later: housekeeping: scratchpad Edge profiles deleted; no CR bytes in the 32 changed or new text files; secrets check (the 7 secret values of `.env` and
  `deployment/local-credentials.env`) over the 32 text files and the 44 + 4 binary files: no match; `git status` shows only intended files; no leftover container; nothing committed.
- 2026-12-05 later: final combined run after the test fix, `bash tests/acceptance/run-all.sh 30 51 80 90` (18 min): 30 PASS (36 passed, 0 failed; includes a second plugin-suite run `OK (353 tests, 5063 assertions)`), 51 PASS (43 passed, 0 failed, 1 known-limitation), 80 PASS (207 passed, 0 failed), 90 PASS (62 passed, 0 failed). Docs finished (THEME.md section 9, tests/README.md timing note).
