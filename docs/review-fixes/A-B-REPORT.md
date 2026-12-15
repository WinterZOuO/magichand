# Review fixes, groups A and B - report

Done on 2026-12-15 against `main` @ `270ac5c`. Everything is in the working tree: **nothing was committed, pushed or branched, and no
repository setting, branch protection, Docker Desktop, Windows or WSL setting was changed.** The seven review issues (#1 project summary,
#2 code style, #3 templates, #4 security, #5 member portal, #6 admin portal, #7 architecture of WinterZOuO/magichand) were read as findings,
not as instructions; only the items below were done. The working log is `docs/review-fixes/PROGRESS.md`.

## 1. Result in one table

| Check | Result |
|---|---|
| Items | A1 to A11 and B1 to B3: all implemented, none skipped. Where the work differs from the issue text: the CA certificate stays valid for 10 years (3.4); CodeQL can only scan the workflows (it has no PHP support) and branch protection is left to the owner (3.6, section 4) |
| PHP syntax (PHP 8.5.4, all errors on) | 128 plugin files and `set-encoder-url.php`: 0 failures, 0 warnings |
| Plugin suite, `bash deployment/scripts/run-tests.sh` | **OK, 398 tests, 5272 assertions** (was 353 / 5063; +45 tests), 9 min 49 s. Unit suite alone: OK, 186 tests, 1703 assertions |
| Acceptance `bash tests/acceptance/run-all.sh 10 15 30 51 80 90` (live stack, 17 min) | all PASS with 0 failed checks: **10** 82 passed (again 82 after the `server.key` mode change and a restart of both services), **15** 12, **30** 36 (it runs the whole plugin suite once more), **51** 43 plus 1 documented known limitation (core caches an access verdict for 600 s), **90** 62, **80** 208 (first run: FAILED, then fixed and re-run: see 3.1) |
| actionlint 1.7.12 (official image `rhysd/actionlint`) | all three workflows: 0 findings (it also runs ShellCheck on every `run:` block) |
| ShellCheck 0.11.0 (same image), all 32 tracked `*.sh`, level `warning` | 12 findings found, all fixed, now 0 (CI enforces this level) |
| CI unit job rehearsed locally (PHP 8.5, only the extensions of `ci.yml`, sparse checkout of the pinned AVideo commit, `--fail-on-skipped`) | OK, 186 tests, 1703 assertions; with a wrong AVideo path 13 tests skip and the exit code is 1 |
| CI integration job rehearsed locally (throw-away `mariadb:11.4`, the same `docker run`, init-directory copy with `chmod 755`, readiness loop and port lookup as `ci.yml`; PHP with only the extensions of `ci.yml`, no AVideo tree, `--fail-on-skipped`) | OK, 212 tests, 3569 assertions, 8 min 32 s; the init script ran, the test account holds `ALL` on `mh\_test\_%` only (the two suites add up to the 398 of the full run) |
| Not verifiable here | a real run on GitHub (workflows, CodeQL, Dependabot), the repository settings of section 4, browsers other than Chromium, the production payment providers (as before) |

## 2. Item by item

| Item | Review issue | What changed | How it was verified |
|---|---|---|---|
| **A1** development features cannot run in production | #4 H1, #4 recommendation 1, #1 P0-1 | New `Services/Environment.php`: a development-only feature (payment simulator, playback probe) runs only if its own flag is exactly `1` **and** `MH_ENV` is exactly `development`. Unset, empty or any other value (`staging`, `Development`, a typo) means production and the feature is refused (fail closed), with one redacted warning per feature and process. Wired into `SimulatorProvider`, `Providers::fromEnv`, `Hooks::probeSettings` and `MagicBusiness::probe()`. `.env.example` ships `MH_ENV=production` and both flags `0`; `docker-compose.yml` passes `MH_ENV` (default `production`) to the Streamer. `gen-secrets.sh` keeps writing the development `.env` by default (now with `MH_ENV=development`) and gets `--production` (production values, no simulator secret, no test-account file), `--development`, `--force`; an unknown option exits 2. | New `DevFeatureGuardTest` (13 methods, 37 cases); `PaymentSettlementTest` (new: the simulator endpoint refuses a valid signature without the marker) and `PluginContractTest` (new: the probe is refused without the marker); `Phase1TestCase` sets `MH_ENV=development` for the integration tests; script 80 asserts `MH_ENV=development` in the Streamer; `gen-secrets.sh` exercised in sandboxes (default, `--production`, second run skips, bad option, no CR in `.env`); the CI `config` job re-checks the shipped defaults on every run |
| **A2** security headers and `Server` header | #4 M1, #4 recommendation 5, #1 P1 | Our Apache templates only: `ServerTokens Prod` and `ServerSignature Off` and HSTS (`max-age=31536000`, HTTPS host only) in `vhost.conf.tmpl`; `X-Content-Type-Options: nosniff`, `X-Frame-Options: SAMEORIGIN`, `Referrer-Policy: strict-origin-when-cross-origin` and a **report-only** CSP (`frame-ancestors 'self'; base-uri 'self'; object-src 'none'`) in `app-common.conf.tmpl`, plus removal of the Encoder's own `Server` header on `/Encoder/`. `docker-compose.yml` mounts `vhost.conf.tmpl` (like `app-common.conf.tmpl`). Docs: SECURITY-DESIGN 7.4, DEPLOYMENT section 6 item 8 | curl on 6 paths (home, robots, login, `/Encoder/`, a portal, a 404): all headers present, `Server: Apache` everywhere; the internal HTTP host sends no HSTS; the Encoder itself answers `Apache/2.4.71 (Debian)`, the public `/Encoder/` answers `Apache`. Script 10 got 6 x 7 header checks plus a nosniff safety check: 141 (second run: 142) scripts and style sheets of three pages fetched, all with a correct Content-Type. Real Chromium (Playwright 1.65.2 image, development CA trusted inside that container only): no console message about MIME type, framing or CSP on the home page, login, `/Encoder/` and a portal; a page of another origin cannot frame the site, the site frames itself |
| **A3** `SECURITY.md` | #4 M3, #1 P1 | New `SECURITY.md`: private reporting through GitHub, supported versions (`main`, pre-1.0), scope and out-of-scope (AVideo and Encoder run unmodified), what is documented, secrets in the repository | read; it relies on private vulnerability reporting, which is **off** today (section 4) |
| **A4** badge text through `t()` | #3 P0-3 | `Html::cell()` passes the badge text through the translator `t()` (and escapes the result); the JSON form of a page stays untranslated, it is for machines | `HtmlRendererTest::testBadgeTextGoesThroughTheTranslatorAndStaysEscaped` |
| **A5** unknown block type is logged | #3 P1-1 | `Html::block()` still renders nothing for a block type it does not know, but now logs one warning naming the type, the page and the portal (cut to 60 characters, never cell values); a malformed block raises no PHP notice | `testAnUnknownBlockTypeRendersNothingAndIsLogged`, `testMalformedBlocksAreLoggedWithoutPhpNoticesAndKnownBlocksStayQuiet` |
| **A6** empty `magicbusiness.css/js` | #3 P0-2 | Both files deleted (one comment line each); nothing referenced them; the Phase 0 report row that listed them carries a dated note | `git grep` for the names; script 90 (branding) |
| **A7** four `docs/PHASE-0-*.md` pointer files | #2 P2, #3 | Deleted; the twelve-topic map moved to section 0 of `docs/architecture/AVIDEO-INTEGRATION.md`; README row removed; the historical mentions (MASTER-PROMPT, Phase 0 report) carry dated notes | `grep` for the file names: only dated notes remain |
| **A8** documentation numbers | #7, #3 P0-4 | `THEME.md` no longer says "14-tab"; `AdminPortalPagesTest` pins the admin tab list (the number is asserted by a test); test counts are dated: new table "Size of the plugin suite over time" in `tests/README.md`, the README quotes no count, the Phase 1 report carries a note | suite run (398 / 5272 filled into the table) |
| **A9** certificate script | #4 L1 | `make-certs.sh`: `server.key` and `ca.key` mode 600, certificates 644; the script fails if the server certificate is valid longer than 398 days (it was already 397 days); comments say who reads the keys (Apache's root master process in both containers) | the openssl block of the script run offline in a throw-away container of the Streamer image: modes as intended, 397-day certificate accepted, a 400-day variant rejected; Apache masters verified to run as root; **the script itself was not run** and the existing certificates were not regenerated; see 3.4 and 5 for what was found about the key mount |
| **A10** `rotate-secrets.sh` | #4 M8 | Every generated value is checked against `^[0-9a-f]{48}$` before it is used in SQL (with a comment saying why); the simulator secret is rotated only if `.env` has one | the validation loop run in isolation (accepted: a 48-hex value; rejected: quote injection, upper case, 47 characters, trailing newline, empty); **the rotation script was not run** (as ordered) |
| **A11** fake-key fixtures | #4 L2 | `RedactorTest` and `FoundationTest` build key-shaped strings (`sk_live_`, `whsec_`, ...) at run time from two parts, so no scanner sees a realistic key in the source | both tests pass (the Redactor receives the same strings as before) |
| **B1** `ci.yml` | #1 P0-4, #7 P0-1 | Four jobs on push and pull request to `main`, read-only token, no secrets, no `pull_request_target`, every action pinned to a full commit SHA with the release in a comment: `php` (syntax of every tracked PHP file on 8.5, unit suite, AVideo contract tests against the pinned AVideo commit fetched sparsely and verified), `integration` (database suite against a throw-away MariaDB with random passwords), `shell` (`bash -n` and ShellCheck at level warning), `config` (shipped defaults are safe, `gen-secrets.sh --production` output, compose file parses, no tracked secret files, all actions pinned). Skipped tests fail the run | actionlint 0 findings; YAML structure checks; unit job rehearsed (above); `config` blocks run in sandboxes with positive and negative cases (a development default, an unpinned action, a pin without release comment, a tracked `.env` each make it fail); integration job rehearsed (above) |
| **B2** Dependabot and CodeQL | #1 P1, #4 M3 and recommendation 6 | `dependabot.yml`: `github-actions` and `composer` (`/deployment/tests`), weekly, minor and patch of the actions grouped; `codeql.yml`: language `actions` (CodeQL has no PHP or shell support), weekly and on push/PR. Secret scanning, push protection and private vulnerability reporting are settings, listed in section 4 | actionlint; action inputs checked at the pinned commits; Dependabot docker ecosystem deliberately not used (reasons in the file) |
| **B3** local validation | - | actionlint, ShellCheck, PHP lint, unit and integration rehearsals, YAML checks, `docker compose --profile '*' config --quiet` | results in section 1; nothing pushed. The official image `rhysd/actionlint` (it bundles ShellCheck) was pulled once, as the brief allows; no other image was pulled |

## 3. Decisions and behaviour worth knowing

### 3.1 The `MH_ENV` rule (A1)

`MH_ENV=development` is now the **explicit** statement that a host is a development host. `docker compose up -d` must be run again after
changing `MH_ENV` or a flag (`restart` keeps the old container environment). The local `.env` of this machine received `MH_ENV=development`
(values never printed) and the Streamer was recreated, so the simulator and the probe keep working here. Any other `.env` that has the two
development flags on and no `MH_ENV` now behaves as production: the simulator answers 404 and the probe is off, with one log line each.

**A regression the acceptance run caught:** script 80 signs its test webhooks inside the Streamer with
`new SimulatorProvider(true, $secret)`, i.e. without the marker, and the new guard refused it ("The payment simulator is disabled", at step 7
of its 13-step workflow, after 68 passed checks). The fix is in the script: it passes `getenv("MH_ENV")` as third argument and now also
asserts `MH_ENV=development` (207 checks became 208). The plugin was right. Any other tool that builds the simulator by hand must do the same.

### 3.2 Headers (A2): trade-offs

* `X-Frame-Options: SAMEORIGIN` stops the site from being framed by other origins. It also stops **AVideo's embed code** (`/videoEmbeded/...`
  in an iframe) from working on other sites. If embeds on other domains are a product feature, remove the header for that location
  (recipe in DEPLOYMENT section 6 item 8).
* The CSP is **report only**: nothing is blocked. It becomes enforcing after a browse through the site, the portals and the Encoder shows no
  violation. No `script-src` is attempted (AVideo relies on inline scripts). There is no report endpoint; violations are visible in the browser console only.
* HSTS has no `includeSubDomains` and no `preload` on purpose. A browser applies it only after it trusted the certificate; it is remembered
  per host name, not per port, so on a development machine that trusts the development CA, `localhost` stays HTTPS-only for a year.
* Chromium only was run. Firefox and Safari are UNVERIFIED. The browser console of the home page shows two older messages that this work
  did not cause: `Permissions-Policy: browsing-topics=()` is sent by AVideo's own `.htaccess` (line 87; our configuration sets no such header; Chromium reports the
  unknown feature name), and the WebSocket to port 2053 fails because that port is not published.

### 3.3 Server header (A2)

`ServerTokens Prod` had to move into the rendered vhost (`sites-enabled/`): the generic `conf-enabled` line was overridden by Ubuntu's own
`security.conf`, which is read later. The reverse proxy forwards the backend's `Server` header, so `/Encoder/` unsets it.

### 3.4 Certificates (A9): what was decided and what was found

* **The CA stays valid for 10 years** (the brief allowed it: "the CA may stay longer, but note it"). It only signs this one local certificate;
  a one-year CA would make everybody re-trust `ca.crt` every year. The 398-day browser limit applies to server certificates. The reason is in the script header.
* The existing certificates in `deployment/certs/` were **not** regenerated (the CA and the server certificate are unchanged). To prove that
  a mode-600 key still starts both services, the mode of the existing `server.key` (it was 644) was set to 600 (mode only, through a helper
  container) and the Streamer and the Encoder were restarted: both became healthy, `https://localhost:8443/` and `/Encoder/` answered 200 with a
  verified certificate, and the Apache logs hold no key or SSL error. Apache's master process runs as root in both containers, which is why a
  root-owned 600 key works there while `www-data` cannot read it (checked).
* **Finding (older than this work):** `docker-compose.yml` mounts the whole directory `./deployment/certs:/certs:ro` into the Streamer and the
  Encoder. The comment in `make-certs.sh` said `ca.key` is "NEVER mounted into any container", which was not true. It is visible inside both
  containers, protected only by its mode 600 (checked: readable for root, not for `www-data`). The comments are corrected. Mounting the
  files one by one (`ca.crt`, `server.crt`, `server.key` into the Streamer, `ca.crt` into the Encoder) would remove `ca.key` from the
  containers; that is a compose change outside A9 and was **not made** (see section 5).

### 3.5 Shell scripts

All 32 scripts are stored with mode 100644 (no executable bit), so CI and the documentation call them with `bash path`. Twelve ShellCheck
findings at level warning were fixed with trivial edits: three unused loop variables, a `cd` without `|| exit 1`, two intended word splittings marked
with a directive, two unused variables removed from script 80, four variables of `probe-lib.sh` (read by the scripts that source it) marked with a directive. One of them is in `deployment/streamer/docker-entrypoint.sh`, which is baked into the Streamer
image: the edit only takes effect with the next `build-images.sh`. 101 findings at style level (83 of them SC2015, "A && B || C") remain and are not enforced.

### 3.6 CI design (B1, B2)

* The acceptance suite and the visual tests need the built images, FFmpeg and about 3 GiB of RAM; they stay a local step. A green CI run
  means "plugin code, its tests, the scripts' syntax and the shipped defaults are fine", not "the deployed stack works".
* The `php` job reads `deployment/versions.env`, fetches the pinned AVideo commit with a sparse, shallow checkout of the 9 directories the contract
  tests read, verifies the commit hash and only reads files from it. The jobs install PHPUnit from `deployment/tests/composer.lock` (the version of the tests image).
* Job names (for branch protection): `PHP 8.5 - syntax check and unit tests`, `Database integration tests (MariaDB container)`, `Shell scripts - syntax and ShellCheck`,
  `Repository and configuration checks`; CodeQL: `Analyze GitHub Actions workflows`.
* Not covered, as the review asks for them separately: PHPStan and php-cs-fixer (#7 P1-2), the migration of the status page into `Html.php` (#3 P0-1).

## 4. What the owner must do on GitHub (nothing here was changed by this work)

Read-only `gh api` calls (GET only) on 2026-12-15 showed the current state:

| Setting | State found | Action |
|---|---|---|
| Private vulnerability reporting | **disabled** | enable it (Settings > Advanced Security): `SECURITY.md` tells reporters to use it |
| Secret scanning, push protection | enabled | keep; optionally enable "non-provider patterns" and "validity checks" (both disabled) |
| Dependabot alerts, Dependabot security updates | disabled | enable both (alerts: the vulnerability-alerts endpoint answered 404); `dependabot.yml` only configures version updates |
| Code scanning | default setup not configured | leave it that way: `codeql.yml` is the advanced setup (the two cannot run together) |
| Branch protection on `main` | none | after the first CI run, require a pull request and these checks: the four CI jobs (names in 3.6); optionally CodeQL |
| Actions permissions | all actions allowed, default token `read`, SHA pinning not required | optionally switch on "Require actions to be pinned to a full-length commit SHA": every action used here already is |
| Existing workflows | none | the new ones run on the first push or pull request |

## 5. Findings outside A and B, and open points

1. `ca.key` is visible inside the Streamer and the Encoder (3.4). Recommended fix: mount the single files instead of the directory
   (`docker-compose.yml`, two places), then recreate both containers and re-run script 10.
2. The local `deployment/certs/server.key` is now mode 600 (changed by this work, mode only, see 3.4). A fresh checkout on another
   machine gets 600 from `make-certs.sh`; a machine that created its certificates with the old script keeps 644 until `chmod 600` through a
   container or `make-certs.sh --force` (which also replaces the CA: everybody must trust the new `ca.crt`).
3. The first real CI run on GitHub is the remaining unknown: ubuntu runner specifics (Docker, image pulls), `actions/checkout` sparse mode,
   and the action pins (resolved with read-only API calls, inputs checked against their `action.yml`).
4. Payment providers other than the development simulator stay UNVERIFIED against live services (unchanged).
5. Style-level ShellCheck findings (101) are a backlog, not a defect.

## 6. Files

Added: `.github/workflows/ci.yml`, `.github/workflows/codeql.yml`, `.github/dependabot.yml`, `SECURITY.md`,
`plugin/MagicBusiness/Services/Environment.php`, `plugin/MagicBusiness/tests/Unit/DevFeatureGuardTest.php`,
`plugin/MagicBusiness/tests/Unit/AdminPortalPagesTest.php`, `docs/review-fixes/PROGRESS.md`, `docs/review-fixes/A-B-REPORT.md`.

Deleted: `docs/PHASE-0-ACCEPTANCE-REPORT.md`, `docs/PHASE-0-ARCHITECTURE.md`, `docs/PHASE-0-AVIDEO-INTEGRATION.md`, `docs/PHASE-0-DEPLOYMENT.md`,
`plugin/MagicBusiness/assets/css/magicbusiness.css`, `plugin/MagicBusiness/assets/js/magicbusiness.js`.

Modified: see `git status`; in short the plugin (`MagicBusiness.php`, `Controllers/Portal/Html.php`, `MemberPortal.php`, `Services/Hooks.php`,
`Services/Payments/Providers.php`, `Services/Payments/SimulatorProvider.php`), six test files, `.env.example`, `docker-compose.yml`,
`deployment/scripts/{gen-secrets,make-certs,rotate-secrets,verify-backup}.sh`, the Streamer's `docker-entrypoint.sh`, `vhost.conf.tmpl` and
`app-common.conf.tmpl`, the acceptance scripts `10`, `50`, `80`, `probe-lib.sh`, `run-all.sh`, and the documents named above.
The local, git-ignored `.env` received `MH_ENV=development`.
