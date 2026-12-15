# MagicHand look and feel (frontend branding, "approach A")

AVideo stays the only frontend. It is made to look like a MagicHand product, and the three portals (member, tutor, administrator) are
styled to feel like part of it, **without editing any AVideo core file or any third-party plugin**. Everything is delivered by
AVideo's own settings, by AVideo's own plugin hooks (from the MagicBusiness plugin) and by one stylesheet.

* Verified facts about AVideo v29.10.0 that this is built on: `docs/frontend/THEME-RECONNAISSANCE.md` (file and line references).
* Progress log and decisions as they were taken: `docs/frontend/PROGRESS.md`.
* Before/after pictures: `docs/frontend/screenshots/before/` and `.../after/` (1440 and 390 px wide, see section 9).

## 1. What changed, where, and why this mechanism

| Item | Mechanism | Where it lives | Why this mechanism |
|---|---|---|---|
| Site title "MagicHand" | AVideo setting `configurations.webSiteTitle` | database, written by `apply-branding.sh` | the row the admin form writes; page titles, the PWA name, the logo alt text and e-mails follow it |
| Logo | the file AVideo reads: `videos/userPhoto/logo.png` (+ `configurations.logo`) | volume `streamer_videos`, copied from `plugin/MagicBusiness/assets/brand/logo.png` | several core pages hard-code this path, so a theme override would miss them |
| Favicon and app icon | `videos/favicon.png`, `videos/favicon.ico`; the PWA icons are regenerated with AVideo's own function | same | what the admin "favicon" upload does; head, embed pages and the manifest read these files |
| Colours, typography, header, sidebar, buttons, forms, tables, cards, labels, video grid, player controls | ONE stylesheet, `plugin/MagicBusiness/assets/css/theme.css`, linked from the page head by the plugin hook `getHeadCode()` | the plugin (bind-mounted: an edit is live at once) | AVideo's supported extension point; survives upgrades; one switch turns it off |
| Footer | the plugin hook `getFooterCode()`; the stock footer is hidden by the stylesheet | the plugin | the stock footer prints "Powered by AVideo Platform vX.Y.Z" (the exact version) to every visitor |
| Tutorial-catalogue home page | AVideo's Gallery options (no autoplaying player and no "big video" card above the rows, 4 tutorials per row, no Shorts / private-content / most-watched / alphabetical rows, row order, no theme picker) | database, `apply-branding.sh` | "AVideo's own home options"; nothing to maintain |
| Menus | CustomizeAdvanced options hide the stock About and Help entries; the sidebar buttons are restyled flat | database + stylesheet | the About text is a quotation plus server information, Help links to AVideo's documentation |
| Web-app manifest | MobileManager options (background colour, no AVideo store-app links) | database, `apply-branding.sh` | `view/manifest.json.php` reads them |
| Member / tutor / admin portals | `Controllers/Portal/Html.php` (markup), `Runner.php` (page title, translator), `Services/NavLinks.php` (sidebar links), styled by the same stylesheet | the plugin | same HTML escaping, CSRF and role checks as before; only classes and structure changed |
| Language readiness | every new fixed string goes through AVideo's `__()` | the plugin | AVideo's own translation files can add zh-Hant without code changes; the site's default language is untouched (section 8) |

Nothing outside `plugin/MagicBusiness/`, `deployment/scripts/`, `tests/`, `docs/` and AVideo's own settings rows/uploaded files was changed.
`bash tests/acceptance/15-no-core-modification.sh` proves the byte-identity of every upstream file (section 9).

## 2. How the stylesheet reaches the page (and why it wins)

1. `MagicBusiness::getHeadCode()` returns exactly one element, `<link rel="stylesheet" href=".../theme.css?cache=..." id="mh-theme">`
   (`Services/Theme.php`). AVideo concatenates the head code of every enabled plugin (`plugin/AVideoPlugin.php`, printed by
   `view/include/head.php`). The URL comes from AVideo's `getURL()` (cache-busting query, CDN aware).
2. The link has **no `type="text/css"`** on purpose: AVideo's Layout plugin rewrites every such link that is not on its critical list into
   a deferred `preload ... onload` link, which would show an unstyled page first (`plugin/Layout/Layout.php`, `getTagsLinkCSS`).
3. Layout moves all links to the end of the head, sorted: AVideo and Bootstrap sheets first, player sheets last; ours lands between them.
   Plugin sheets that Layout defers (cookie banner, playlists, live) can arrive after ours, so every selector starts with `body`
   (`html body` for the player) to win on specificity instead of `!important`. `!important` is used in three places only (five declarations), each with a comment:
   the stock footer (its inline style says `display:none` and a script fades it in), the page-loader ring, and the sidebar item radius
   (the markup sets `border-radius` inline).
4. No `@import`, no external URL, no web font: nothing is requested from a third party (a unit test enforces it).
5. **Kill switch:** admin > Plugins > MagicBusiness > "MagicHand look" off, or
   `docker compose exec -u www-data streamer php plugin/MagicBusiness/install/branding.php theme-off` (`theme-on` reverses it). With it off AVideo
   renders as stock again; settings and portals stay as they are.

## 3. Brand tokens

All colours, the radius, the shadow and the font are CSS custom properties at the top of `theme.css` (section 1). Change a token, not forty rules.

| Token | Value | Use |
|---|---|---|
| `--mh-navy` | `#1E1440` | text, footer, cookie banner |
| `--mh-purple` / `--mh-purple-dark` | `#6D28D9` / `#5B21B6` | links, primary buttons, active tab, play button |
| `--mh-violet` | `#8B5CF6` | focus ring, progress bar, accents |
| `--mh-lavender` | `#F4F2FA` | page background, table header, hover |
| `--mh-gold` | `#F5B83D` | accent only: footer rule, cookie button, warning button, player highlights (navy text on gold; gold text on white fails contrast and is not used) |
| status pairs | `--mh-ok`, `--mh-warn`, `--mh-bad`, `--mh-info`, `--mh-neutral` (+ `-bg`) | labels and alerts, each pair at least 4.5:1 |
| `--mh-font` | Poppins, Segoe UI, Helvetica Neue, Arial, then Traditional-Chinese families | see the typography note below |

**Typography.** Poppins is the brand face but it is **not shipped**: no web font file, no request to a font service. Visitors who have it installed get it;
everyone else gets their system sans-serif (Segoe UI, Helvetica/Arial). The logo lettering is Poppins because the logo is a pre-rendered image. The
Traditional-Chinese families (PingFang HK, Microsoft JhengHei, Noto Sans CJK TC) come after the Latin ones so that Chinese text uses Traditional letter forms.
Self-hosting Poppins (SIL Open Font License) is an owner decision (section 11).

## 4. Logo, favicon, app icon

Source artwork: `docs/brand/*.svg` (the owner's). Generated files, committed: `plugin/MagicBusiness/assets/brand/`

| File | What | Used by |
|---|---|---|
| `logo.png` | icon + wordmark, transparent, 2x resolution, for light backgrounds | copied to `videos/userPhoto/logo.png` (navbar, e-mails, error pages) |
| `logo-dark.png` | the same for dark backgrounds | the footer (served from the plugin directory) |
| `favicon.png` | the app icon, 512 px | copied to `videos/favicon.png`; AVideo derives the PWA icons from it |
| `favicon.ico` | 16, 32, 48 px | copied to `videos/favicon.ico` |

The artwork's tagline ("MAGIC TUTORIALS" and its Chinese line) is left out of the PNG lockups: at the height of the navbar (44 px) it would be about
5 px tall and unreadable. The artwork itself is not edited; the tagline appears as real text in the footer. Regenerate the files only when the SVGs change:
`bash deployment/scripts/build-brand-assets.sh` (renders in the official Playwright container with the OFL Poppins files, which are downloaded once from the
official `google/fonts` repository into the git-ignored `tests/.results/brand-fonts/` and never become part of the repository or the site).
`bash deployment/scripts/apply-branding.sh` then installs them.

## 5. The home page (tutorial catalogue)

AVideo's home page is its Gallery plugin. The stock page opens with two big items that fill the first 900 px at 1440 px wide, so no tutorial is visible without
scrolling: an **autoplaying player** (Gallery option `BigVideoLive`, stock "Show Live and VOD") and a **"big video" card** (`BigVideo`). `apply-branding.sh` turns both
off (`BigVideoLive` = Disable, `BigVideo` = off): the tutorial rows start at the top of the page and nothing streams on arrival. It also sets four tutorials per row on large
screens, no Shorts / user-group content / most-watched / alphabetical rows, row order Suggested, Date added, Trending, Most popular, Playlists, Categories, Subscribed, and no
visitor "Change theme" picker (19 stock themes would replace the brand). Rows only appear when they have videos. To feature a tutorial, mark it "suggested" in AVideo (it
appears in the first row). Once MagicHand runs live classes, `BigVideoLive` = "Show Live Only" would bring the player back only while a class is live; it is not used now because
it asks the Live plugin's stats service on every home-page view and, with no streaming server, that is a 4-second timeout (seen in the Streamer log). The values are enforced: a
later `apply-branding.sh` run puts them back; edit `Services/Branding.php` if the owner wants a different permanent value. Row titles are AVideo's translated texts; custom row
titles are not used (AVideo prints them unescaped).

## 6. The portals

Same pages, same view models, same security properties; the renderer (`Controllers/Portal/Html.php`) now draws them with brand structure:

* page header with a kicker (Member area / Tutor portal / Admin portal) and the page title (also the browser tab title: "Tutor dashboard - MagicHand");
* a pill navigation (`nav.mh-tabs`) with the current page marked (`aria-current="page"`) and the other portals as secondary links;
* each block is a card; dashboard figures are tiles; lists are tables with a soft header; forms and filters are aligned; status values are badges
  (`label label-<level> mh-badge`); buttons inside tables are one-button POST forms.
* Bootstrap classes stay on every element, so a page is still usable with the stylesheet switched off (kill switch).
* **Unchanged on purpose:** every value goes through `Html::e()` (`htmlspecialchars`, quotes included), URLs are built from page names and url-encoded parameters,
  every write is a POST carrying the `csrf` token and the `action`, the server decides the role, and the responses keep `Cache-Control: no-store`.
  The restyle added unit tests (`HtmlRendererTest`) and an acceptance script (`90-branding.sh`); no existing test was weakened.
* The sidebar links to the portals (`navBarButtons` hook, `Services/NavLinks.php`) keep their role-dependent visibility and now carry the class
  `mh-nav-link` instead of inline style.

## 7. Applying and reapplying the look

| Situation | What to do |
|---|---|
| Fresh stack (`docker compose up -d` finished, MagicBusiness enabled, migrations applied) | `bash deployment/scripts/apply-branding.sh`. The stylesheet, footer and portals need nothing. |
| After an AVideo upgrade | `bash deployment/scripts/run-tests.sh --testsuite unit` (the contract test names any hook or markup that moved), then `bash deployment/scripts/apply-branding.sh check`; run it without `check` if it reports a difference; look at the home page, a watch page and a portal page (`bash tests/visual/run-capture.sh after`). |
| After restoring a backup | the settings are database rows and the files live in the `streamer_videos` volume, so they come back; run `apply-branding.sh check` to be sure. |
| After editing a file in `assets/brand/` | `apply-branding.sh` (the files are copied into AVideo only when their content differs). |
| Check without writing | `bash deployment/scripts/apply-branding.sh check` (exit 1 when the stack differs from the plan or an item had to be skipped). |

The script is idempotent (a second run prints `0 change(s), 0 skipped`) and writes only what differs; one run is enough on a fresh stack (checked on the live stack by
putting all 23 plugin options back to non-brand values and applying once: 23 changes, then 0). One AVideo detail is handled in `AvideoBrandingStore`: AVideo caches a plugin's options per request and
`setDataObject()` does not refresh that cache, so a loop of writes would store the old values again each time and only the last option written would survive (the first version of the
script did exactly that: the second run still found 16 differences). The store now keeps its own copy of each plugin's options; `AvideoBrandingStoreTest` fails if that is undone.
Two kinds of item are in `Services/Branding.php` (the one list):
*enforce* (the look depends on it: always restored) and *seed* (owner-editable content: the site description, the meta keywords, the twitter handle are written only while
empty or still AVideo's stock text, so an edit made later in the admin screens is never overwritten).

## 8. Language (bilingual readiness, light touch)

* New interface strings (portal pages, footer, sidebar labels) use AVideo's `__()`. A translation can be added to AVideo's language files without touching code.
* **AVideo's default language is unchanged.** AVideo chooses the visitor's language from the browser, and a visitor can switch it with the flag menu.
* The stylesheet's font stack already prefers Traditional-Chinese families (section 3).
* Not translated: AVideo's own texts that have no translation in a language (the cookie banner is English), and the data that comes from the database.

## 9. Verification

Everything below was run on the development stack (Windows 11, Docker Desktop, AVideo v29.10.0 + MagicBusiness) on 2026-12-05. Counts are what the commands printed.

### 9.1 Automated tests

| What | Command | Result |
|---|---|---|
| Plugin suite: unit + integration (PHPUnit 12.5, PHP 8.5, scratch database) | `bash deployment/scripts/run-tests.sh` | `OK (353 tests, 5063 assertions)`, 7 min 52 s; before this work it was 319 tests, 4663 assertions (+34 tests) |
| Acceptance, the phases that touch the same pages and the branding | `bash tests/acceptance/run-all.sh 30 51 80 90` | final run, 18 min: `30-plugin-lifecycle.sh` PASS (36 passed, 0 failed; it runs the plugin suite a second time: `OK (353 tests, 5063 assertions)`), `51-playback-gaps.sh` PASS (43 passed, 0 failed, 1 known-limitation: the documented stale-verdict limitation, as before this work), `80-phase1-workflow.sh` PASS (207 passed, 0 failed; see the note below), `90-branding.sh` PASS (62 passed, 0 failed) |
| No AVideo core or third-party plugin file differs from upstream | `bash tests/acceptance/run-all.sh 15` | `12 passed, 0 failed` (66 s) |
| Branding applied twice on the live stack | `bash deployment/scripts/apply-branding.sh` (twice), then `apply-branding.sh check` | second run `branding apply: 0 change(s), 0 skipped`; `check`: `0 change(s), 0 skipped - in the planned state` |
| One run is enough on a fresh stack | all 23 plugin options put back to non-brand values (throw-away helper), then `check`, one `apply`, `check`, `apply` | `check`: 23 change(s), NOT in the planned state; `apply`: 23 change(s), 0 skipped; `check`: 0 change(s) in the planned state; `apply`: 0 change(s), 0 skipped |
| The tooling image can be built from `tests/visual/Dockerfile` | `docker build` under a throw-away tag, then `in-container.sh` on it with a trivial script | built (apt-get 13.5 min on this link, npm 24 s); the run imported the development CA, found the Playwright library 1.65.2 in `/opt/pw` and started Chromium 159; the throw-away image was removed |

New tests (all in `plugin/MagicBusiness/tests/Unit/` unless stated; counts are test methods):

* `ThemeTest` (11): the head hook emits exactly one `<link>` and nothing else, never with a `type` attribute (Layout would defer it), nothing when the kill switch is off or the URL is unsafe, the URL is
  escaped; the footer escapes every translation and drops unsafe links, shows no version number; the stylesheet has no `@import` and no external URL, balanced braces, LF line endings, the brand tokens;
  every `mh-*` class that the portal/footer/sidebar PHP emits has a rule in `theme.css` and every `.mh-*` rule has markup (a renamed class cannot silently lose its look).
* `BrandingTest` (11): the plan against an in-memory AVideo: a first run applies everything and a second run changes nothing and writes nothing; `check` writes nothing; enforced values are restored, owner edits of
  seed values are never overwritten and empty or stock seed values are written; a missing plugin, option or source file is reported as skipped, never invented; PWA icons and caches are refreshed only when needed;
  the plan touches only what it documents; every planned option exists in the real AVideo source; the shipped brand files are valid PNG/ICO.
* `AvideoBrandingStoreTest` (5): the real store against a plugin double that behaves like AVideo's per-request option cache: every option written in one run is stored, reads see the writes, select-style
  options keep their type, unknown plugins and options are refused. 3 of the 5 fail when the store goes back to reading AVideo's cached copy (checked by mutation).
* `HtmlRendererTest` (+6): the portal chrome carries the brand classes and accessible navigation; dashboard figures become tiles and other pages keep the table; tiles escape labels and values; the translator sees
  fixed text only and its output is still escaped; badges and row buttons keep their security markup; every state-changing form is a POST form with the token, filters are GET.
* `AvideoContractTest` (+1): the AVideo hooks and markup the look relies on (head and footer code printing, `navBarButtons`, the navbar logo) still exist in the AVideo source.
* `tests/acceptance/90-branding.sh` (62 checks): idempotency, files and settings served, one stylesheet link, footer, manifest, portals keep `Cache-Control: no-store` / CSRF field / JSON mode / role-dependent
  sidebar links / 403 for a member on the admin portal, kill switch off and on.

**A change to an existing test, and why.** The first combined run of `30 51 80 90` showed script 80 at `197 passed, 10 failed`; a rerun of 80 alone gave the same. All ten failures follow from one: after the upload
the test lists the video's folder at the first moment the video is "active" and found no MP4 yet. In stock AVideo `Video::setStatus('a')` writes the status and then calls `clearCache()`, which ends with
`Live::checkAllFromStats()`; the Encoder's MP4 is moved into place after that. With no streaming server the Live call waits for its 4-second timeout (Streamer log: `Live::getStatsObject RTMP Server (http://live:8080/stat) is OFFLINE
requestStatsTimout=4`, `clearCache end in 3.88 seconds`), so the status is visible about 4 seconds before the file. The call takes the whole timeout because, on this machine today, a name that does not exist needs 5 to 8 seconds
to fail inside the Streamer (`getent hosts live`; 2.4 s on the Windows host against 0.08 s for a real name), which is the network, not the product. The baseline run before this work passed (207/0); whether the gap was shorter then
is UNVERIFIED (that container's logs are gone). No branding code is on this path. The fix is in the test: `tests/acceptance/80-phase1-workflow.sh` now waits for the MP4 file (at most 60 s, printed in the log)
before it reads the file name; the check "a progressive MP4 file exists" is unchanged. Script 80 alone afterwards: `207 passed, 0 failed`, the same as the baseline, and `207 passed, 0 failed` again inside the final combined run above. Script 40 lists a new upload's files in the same way right after the status; it was not changed (it re-uses the fixtures that already exist, so it did not upload anything here) and is UNVERIFIED for a fresh upload on a host with slow DNS.

### 9.2 Pictures

`docs/frontend/screenshots/before/` (stock AVideo with the MagicHand data, taken before anything was changed) and `.../after/`, 22 PNG each: `<desktop|mobile>-<NN>-<page>.png`; desktop = 1440 x 900, mobile = 390 x 844
(tall pages are cut at 1,800-2,200 px). Taken by `bash tests/visual/run-capture.sh before|after` with the official Microsoft Playwright image (Chromium), signed in as the test member, tutor and administrator
(no password is on any picture; the accounts' names and e-mail addresses are test data). Reading notes: the "before" mobile pictures of portal pages show AVideo's menu open over the page because AVideo keeps
the menu open from page to page once it was opened; the "after" pictures close it first (`closeMenu` in `capture.mjs`) so the page is visible, and the sidebar pictures (03-05) show the open menu in both sets.
The watch page is a still frame of the player (paused at 2 s) so the control bar is visible. AVideo's admin-only "Socket Disconnected" debug widget is hidden in the pictures (the development stack has no websocket server).

| NN | Page | Before | After |
|---|---|---|---|
| 01 | Home, signed out | AVideo logo; an autoplaying player and a featured card fill the first screen, tutorials start below the fold; blue Bootstrap look | MagicHand logo; tutorial rows start at the top, four per row, rounded cards; navy and gold cookie banner; purple search |
| 02 | Watch page (tutor) | stock page, blue buttons | navy title, purple/lavender buttons and tabs, rounded panels, brand-coloured player controls and "Up next" list |
| 03 | Sidebar, member | stacked blue/red/green/grey buttons, "Change theme" entry | flat list with purple icons, MagicHand portal link highlighted, no theme picker |
| 04 | Sidebar, tutor | same, plus "My videos" button | same flat list, Member and Tutor portal links highlighted |
| 05 | Sidebar, administrator | same, plus the admin menu | same flat list, Member and Admin portal links highlighted, "Admin menu" heading |
| 06 | Member dashboard | plain table | header with kicker, pill navigation, figures as tiles, recent orders as a table card |
| 07 | Member orders (a list page) | plain table | table card with soft header and status badges |
| 08 | Tutor dashboard | plain table | balance and summary as tiles |
| 09 | Tutor videos (a list page) | plain table | notice, table card, badges |
| 10 | Administrator dashboard | plain table | tab navigation to every admin page (the list of tabs is pinned by `AdminPortalPagesTest`, so this table names no number), three tile groups, maintenance card |
| 11 | Administrator members (a list page) | plain table | filter card, table card with badges |

### 9.3 Not verified (UNVERIFIED) or known to differ

* The player while a video **plays**: the Chromium in the Playwright image has no H.264 decoder, so pictures show a paused still frame; whether every control state is legible during playback was not looked at.
* **Accessibility**: no audit tool or screen-reader pass was run; only the design choices listed in section 10 item 10.
* **Browsers other than Chromium** (Safari, Firefox, Edge) were not looked at. The stylesheet uses features all current versions support; `:has()` is not used.
* **Which tooling image took the pictures.** The local image `magichand/playwright-tools:1.65.2` that took the pictures was made by committing a container that had installed the same two things; the Dockerfile route was
  built and exercised afterwards under another tag (section 9.1) but the pictures were not retaken with that image.
* **Pages outside the normal AVideo head** (embedded players, AVideo's own admin screens beyond colours and buttons): see section 10 items 5 and 8.
* **The Streamer's `view/` stock pages** other than those listed above (sign-in, sign-up, channel pages, search results, playlists) get the global look from the same stylesheet but were not photographed.

## 10. Limitations (what this approach does not cover)

Stated plainly so that nobody is surprised later. "UNVERIFIED" marks what could not be checked here.

1. **Light theme only.** AVideo's dark/light switch is off in this installation (`Layout.canToogleDarkAndLightMode=false`) and the hook that would add a body class is never
   called in v29.10.0 (reconnaissance section 4). The brand has a dark logo, but no dark interface is delivered.
2. **The stock footer is hidden, not removed.** Its markup (including the text "Powered by AVideo Platform vX.Y.Z") is still in the page source, with `display:none`.
   Removing it from the markup would need an edit of AVideo's `view/include/footer.php`, which is not allowed. What a visitor sees carries no version number; someone
   who reads the HTML source can still find it (AVideo prints its own platform version there, which differs from the release tag this repository pins).
3. **Poppins is not shipped** (no web font, no third-party request). Most visitors see Segoe UI, Helvetica or Arial; the logo image carries the brand lettering. A self-hosted
   font would add one file per weight (tens of KB as WOFF2, about 150 KB as TTF) and a licence file (SIL OFL) to the repository: an owner decision (section 11).
4. **Site description.** AVideo v29.10.0 stores `configurations.description` but prints no site-wide meta description; the stored text is only visible in the admin form and the API.
   The meta keywords come from `CustomizeAdvanced.keywords` (set). The `twitter:site` tag was AVideo's `@localhost`; it is now empty until the owner has a handle.
5. **Only pages that load AVideo's normal head get the stylesheet.** Embedded players (`/videoEmbeded/...` in an iframe), the live-stream embed and AVideo's mobile/TV apps have
   their own head: they get the favicon and logo, not the colours. (The player skin itself is themed on watch pages.)
6. **The player in the screenshots.** The Chromium of the official Playwright image has no H.264 decoder, so a player may show its error state in a picture; the control-bar colours
   are checked on the pages where the player draws its chrome. UNVERIFIED: how the bar looks while a video plays (needs a browser with H.264, e.g. the owner's).
7. **Texts that are AVideo's, not ours:** the cookie banner and many stock labels are translated only as far as AVideo's language files go. The sidebar keeps AVideo's entries
   "Install", "Play a Link" and "Browse Channels"; the playlist feature is labelled "Program" by the PlayLists plugin option `name`. They can be switched off or renamed in the
   admin screens; they were left alone because they are product decisions (section 11).
8. **AVideo's own admin screens** (Users, Plugins, Site configuration) load the same head, so they get the colours, buttons and tables, but they were not redesigned.
9. **Browsers.** The stylesheet uses CSS custom properties, flexbox, grid and `:focus-visible` (all current browsers; Internet Explorer is not supported, nor is it by AVideo 29).
10. **No automated accessibility audit was run.** Choices that help: every status colour pair is at least 4.5:1, gold is used as an accent only (never as text on white), a visible
    focus ring on links, buttons and fields, `aria-current` on the active portal tab, `prefers-reduced-motion` honoured. A screen-reader pass and an audit tool run are UNVERIFIED.
11. **Print styles** are not provided. **Right-to-left languages** are not styled specially (AVideo ships Arabic and Hebrew locales; the portals are not tested in them).
12. **Language choice.** AVideo takes the language from the first entry of the browser's `Accept-Language` header and falls back to the base language: a Hong Kong visitor
    (`zh-HK`) or a Taiwan visitor (`zh-TW`) is served `zh` (Simplified, flag CN) by default; Traditional Chinese (`zh_Hant_TW`) is reachable from the flag menu. Observed on this
    installation with `curl -H "Accept-Language: zh-HK"` (`<html lang="zh">`). Changing this needs an owner decision and either an upstream change or a language switch of
    our own: not done here (section 11).

## 11. Questions for the owner

1. **Default language.** The installation's default language is `en_US` and was not changed. For a Hong Kong audience should Traditional Chinese (AVideo's `zh_Hant_TW`,
   the only Traditional locale it ships) be the default, and should visitors with a `zh-HK` browser get it automatically? Today they get Simplified Chinese (limitation 12).
   Which portal texts must be translated before launch (the new strings use `__()`, so a locale file can supply them)?
2. **Home page.** (a) The autoplaying player at the top (`BigVideoLive`) and the "big video" card are OFF; keep them off, or choose one free promotional tutorial to feature (then
   the Gallery options go back on and a free video is picked)? Do you plan live classes (then "Show Live Only")? (b) Which
   rows should the home page show, in which order (now: Suggested, Date added, Trending, Most popular, Playlists, Categories)? (c) Which tutorials are "suggested" (the admin marks them)?
   (d) Do you want a short welcome headline and tagline above the rows? AVideo's own options offer none; it would be a MagicBusiness home block (a decision for a later step).
3. **Wording.** The footer says "Learn magic from professional magicians." and the site description says "Magic tutorials from professional magicians." Are these the words you want (English and Chinese)?
   The artwork's tagline "MAGIC TUTORIALS" is not used in the PNG logos (section 4).
4. **Legal links.** The footer shows "Terms" and "Privacy" only when you set their addresses (admin > Plugins > MagicBusiness > footer options). Where are the pages? An "About" page does not exist
   (AVideo's stock About entry is hidden because it shows a quotation and server information).
5. **Credits.** AVideo is AGPL-3.0; the footer keeps a small "Powered by AVideo (AGPL-3.0)" link to the project. This is a courtesy credit that the stock footer also gave; whether the licence
   requires more or allows less is a legal question for someone qualified: have it reviewed before removing the link.
6. **Typography.** Self-host Poppins (OFL; one file per weight) for exact brand lettering, or stay with system fonts?
7. **Sidebar and labels.** Keep or remove "Install", "Play a Link", "Browse Channels"; call playlists "Playlist" or "Course" instead of "Program" (PlayLists option `name`)?
8. **Social sharing.** The twitter/X handle for `twitter:site` and a social image (the logo is used today) for links shared on messaging apps.
9. **Dark mode.** Wanted? It is a larger piece of work (AVideo's own switch plus a dark token set) and not part of this step.
10. **Installed web app.** AVideo's manifest uses `display: fullscreen` (its MobileManager option `pwa_display`, default left as it was); `standalone` is the usual choice for an installed web app because it keeps the phone's status bar. Keep or change? The manifest now carries the brand name, icons and navy colours; it also lists two `related_applications` entries with empty addresses, which is how AVideo's template prints an empty store link.

## 12. Files

| Path | What |
|---|---|
| `plugin/MagicBusiness/assets/css/theme.css` | the stylesheet (tokens, base, navbar, sidebar, buttons, forms, components, tables, home catalogue, watch page, player, footer, banners, portals, small screens) |
| `plugin/MagicBusiness/assets/brand/{logo.png,logo-dark.png,favicon.png,favicon.ico}` | generated brand files (sources: `docs/brand/*.svg`) |
| `plugin/MagicBusiness/Services/Theme.php` | head link and footer markup (pure functions, escaped) |
| `plugin/MagicBusiness/Services/Branding.php`, `BrandingStore.php`, `AvideoBrandingStore.php` | the plan (the one list of managed settings), the storage interface, the AVideo implementation |
| `plugin/MagicBusiness/install/branding.php` | CLI: `apply`, `check`, `theme-on`, `theme-off` |
| `plugin/MagicBusiness/MagicBusiness.php` | `getHeadCode()`, `getFooterCode()`, three options (`themeEnabled`, `footerTermsUrl`, `footerPrivacyUrl`), translator for the sidebar links |
| `plugin/MagicBusiness/Controllers/Portal/{Html,Runner}.php`, `Services/NavLinks.php` | portal markup, page title and translator, sidebar links |
| `deployment/scripts/apply-branding.sh`, `build-brand-assets.sh` | apply/check the settings; regenerate the brand files |
| `tests/visual/` | `run-capture.sh`, `capture.mjs`, `export-brand.mjs`, `Dockerfile`, `ensure-image.sh`, `in-container.sh` |
| `tests/acceptance/90-branding.sh`; `plugin/MagicBusiness/tests/Unit/{BrandingTest,AvideoBrandingStoreTest,ThemeTest,HtmlRendererTest,AvideoContractTest}.php`; `plugin/MagicBusiness/tests/stubs/avideo/plugin/Plugin.abstract.php` (two empty hook methods) | tests |
| `tests/acceptance/80-phase1-workflow.sh` | one added wait for the MP4 file (section 9.1, "A change to an existing test"); nothing else in the script changed |
| `docs/frontend/{THEME.md,THEME-RECONNAISSANCE.md,PROGRESS.md,screenshots/}` | documentation and pictures |
