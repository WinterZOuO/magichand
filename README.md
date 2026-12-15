# MagicHand

Multi-tutor magic-tutorial video platform built on **unmodified AVideo (WWBN)** plus one independent AVideo plugin,
`MagicBusiness`, that owns everything MagicHand-specific: tutors, memberships, video purchases, entitlements, orders and
payments, the revenue-sharing ledger, payouts and referrals, with three portals (member, tutor, administrator).

**Status: Phase 1 (member and business core) implemented and accepted against the live stack** - see
`docs/phase-1/ACCEPTANCE-REPORT.md` for the 13-step workflow, the test list and what is PASS, UNVERIFIED or not delivered, and
`docs/phase-1/PROGRESS.md` for the module log. Phase 0 (infrastructure, reconnaissance, skeleton) is recorded in
`docs/phase-0/ACCEPTANCE-REPORT.md`. **Payments:** a development simulator is the only provider that was exercised end to end;
Stripe (own signature verification, fixtures) and PayPal (stub) are UNVERIFIED against the real services until the owner supplies
test keys.

**Frontend:** AVideo stays the only frontend. It is branded as MagicHand (logo, favicon, colours, tutorial-catalogue home page, footer, and the
three portals styled to match) with AVideo's own settings, the plugin's hooks and ONE stylesheet - no AVideo or third-party plugin file is
edited. What, where, how to reapply it and what is not covered: `docs/frontend/THEME.md`; before/after screenshots: `docs/frontend/screenshots/`.

| Component | Version (pinned) | Source |
|---|---|---|
| AVideo Streamer | `v29.10.0` (`c9c724b87240d1c579add2bb0d478cdefb9cacf5`) | github.com/WWBN/AVideo |
| AVideo Encoder | `v8.7.0` (`86c8f0d804ad1e0b2ab751eb6b0c39ec08c3cf2c`) | github.com/WWBN/AVideo-Encoder |
| MariaDB / memcached | `11.4` / `1.6-alpine` | Docker official images |
| MagicBusiness plugin | see `plugin/MagicBusiness/version.json` (schema version 6) | `plugin/MagicBusiness` (this repo) |

## Quick start (development)

Requires Docker (Compose v2), `git`, `bash`, `curl`. Disk: the images of the stack occupy roughly 3.7 GB (measured), plus a
build cache of several GB while building (reclaimable) and the two source checkouts in `vendor-src/`. The Docker VM needs
at least 2.5 GiB RAM (the container limits add up to 2.1 GiB); 4 GiB is recommended.

```bash
bash deployment/scripts/gen-secrets.sh        # random secrets -> .env and deployment/local-credentials.env (both gitignored)
bash deployment/scripts/build-images.sh       # fetch the pinned official sources, build the images (10-20 min, once)
bash deployment/scripts/make-certs.sh         # local dev CA + certificate in deployment/certs/ (gitignored)
docker compose up -d                          # first start runs AVideo's own installer (2-4 min)
docker compose exec streamer php plugin/MagicBusiness/install/migrate.php up   # Phase 1 schema (idempotent)
bash deployment/scripts/apply-branding.sh     # MagicHand look in AVideo's own settings (idempotent; `check` only reports)
```

* Site: <https://localhost:8443/> (browsers warn until you trust `deployment/certs/ca.crt`; dev only). Encoder UI: <https://localhost:8443/Encoder/>.
* Administrator: user `admin`, password = `SYSTEM_ADMIN_PASSWORD` in `.env`. Test member/tutor logins: `deployment/local-credentials.env`
  (accounts are created by `bash tests/acceptance/20-accounts.sh`). No secret is stored in this repository's tracked files.
* Portals (sign in at `/user` first): `/plugin/MagicBusiness/view/member/index.php`, `.../view/tutor/index.php`,
  `.../view/admin/index.php` (page selector `?section=<page>`, `&format=json` for JSON). Pages and actions:
  `docs/phase-1/API-SPECIFICATION.md`. Signed-in users also find the links to their portals in AVideo's sidebar.
* Payment simulator and playback probe (development only): `bash deployment/scripts/gen-secrets.sh` writes a development `.env` with
  `MH_ENV=development`, `MH_DEV_PAYMENT_SIMULATOR=1`, `MH_DEV_PLAYBACK_PROBE=1` and a random `MH_PAYSIM_SECRET` (`.env.example` itself keeps
  `MH_ENV=production` and both flags 0); a member's checkout then opens the page `section=simulator`. Both features run only when
  `MH_ENV=development` AND their own flag is `1`: with `MH_ENV` unset, `production` or anything else the plugin refuses them (one warning
  in the log), so a production host cannot run them even with a copied development `.env`. A production `.env` is
  `bash deployment/scripts/gen-secrets.sh --production`. After changing `MH_ENV` or a flag run `docker compose up -d` (a plain `restart`
  keeps the old environment of the container).
* After `docker compose restart streamer` also run `docker compose restart encoder` (they share a network namespace).
* Stop: `docker compose stop` (keeps data) / `docker compose down` (removes containers, keeps the named volumes) / `docker compose down -v` (**destroys** data).

## Tests

```bash
bash deployment/scripts/run-tests.sh          # THE plugin test command (PHPUnit); expected counts: newest row of the table in tests/README.md
bash tests/acceptance/run-all.sh              # black-box acceptance against the live stack, about 20 minutes (FULL=1 adds the heavy scripts)
bash tests/acceptance/80-phase1-workflow.sh   # only the Phase 1 workflow (13 steps + refund, hardening, referrals, membership), about 10 minutes
```

The acceptance run leaves its own `mhp1...` users, videos, orders and ledger entries in the live development database (the ledger is
append-only); it never edits Phase 0 data and restores the settings it changes.

## Repository layout

```text
docker-compose.yml, .env.example      stack definition (secrets only in the gitignored .env)
deployment/                           versions.env (pins), image build files, Apache rules (streamer/apache), certs (gitignored), backup/restore/verify scripts, test image
plugin/MagicBusiness/                 the independent AVideo plugin (bind-mounted read-only into the Streamer; tables prefixed mh_)
  Services/ Controllers/Portal/ view/  business services, portal controllers, front controllers view/{member,tutor,admin}/index.php
  install/migrations/                  numbered SQL migrations with rollback files (0001-0006)
  install/branding.php, Services/Theme.php, Services/Branding.php, assets/{css,brand}/   the MagicHand look (docs/frontend/THEME.md)
tests/                                phpunit.xml.dist + tests/acceptance/ (black-box scripts) + tests/visual/ (screenshots with the official Playwright image); plugin tests live in plugin/MagicBusiness/tests/
.github/                              CI (workflows/ci.yml: PHP 8.5 syntax + unit + database tests, shell checks, configuration checks; see tests/README.md), CodeQL for the workflows, Dependabot
docs/                                 see below
vendor-src/                           pinned clones of the official repos (gitignored, never edited)
```

## Documentation

| Document | Content |
|---|---|
| `docs/MASTER-PROMPT.md` | the project specification |
| `docs/phase-1/PRD.md`, `TDD.md`, `API-SPECIFICATION.md`, `DATABASE-DESIGN.md`, `TEST-SPECIFICATION.md` | Phase 1 specification (owner decisions, design, interface, schema, tests) |
| `docs/phase-1/ACCEPTANCE-REPORT.md` | Phase 1 acceptance: 13-step workflow, test list, PASS / FAIL / BLOCKED / UNVERIFIED with evidence |
| `docs/phase-1/PROGRESS.md` | module log, lessons, exact state for resuming |
| `docs/architecture/SYSTEM-ARCHITECTURE.md` | services, single-origin design, deviations from the official setup, platform limitations, Phase 1 additions |
| `docs/architecture/AVIDEO-INTEGRATION.md` | the integration contract: hooks, endpoints, playback authorization, payments, Phase 1 result, stock plugin recommendations |
| `docs/architecture/SECURITY-DESIGN.md` | threat model, implemented controls, upstream findings, Phase 1 security review |
| `docs/database/DATABASE-SCHEMA.md` | `mh_*` conventions and the 23 tables |
| `docs/phase-0/DEPLOYMENT.md` | install, operate, back up, restore, upgrade, production design |
| `docs/frontend/THEME.md` | the MagicHand look: what changed and where, reapply on a fresh stack or after an AVideo upgrade, change colours or logo, limitations, owner questions |
| `docs/frontend/THEME-RECONNAISSANCE.md` | verified facts about AVideo v29.10.0 theming (hooks, CSS load order, settings, stock markup) with file references |
| `docs/frontend/PROGRESS.md`, `docs/frontend/screenshots/` | branding progress log; before/after screenshots at 1440 and 390 px |
| `docs/phase-0/CODEBASE-RECONNAISSANCE.md` | verified facts about AVideo/Encoder with file/class/method references; UNVERIFIED register |
| `docs/phase-0/ACCEPTANCE-REPORT.md` | Phase 0 acceptance checklist with evidence |
| `SECURITY.md` | how to report a vulnerability privately, supported version, scope |
| `docs/review-fixes/` | the review-fix log (`PROGRESS.md`) and the report that maps each fix to the review issues (`A-B-REPORT.md`) |

## Ground rules

No AVideo core or third-party plugin file is modified (proved by byte comparison, `tests/acceptance/15-no-core-modification.sh`);
MagicBusiness owns only `mh_*` tables; secrets never enter git or the docs; paid AVideo plugins are neither bought nor worked around -
what depends on them is documented as UNVERIFIED. No payment-provider account was created and no credential was entered into any
provider.

## License

MagicHand (the MagicBusiness plugin, deployment files, tests and docs in this repository) is licensed under the
GNU Affero General Public License v3.0; see [LICENSE](LICENSE). AVideo and AVideo-Encoder, which this project runs
unmodified, are separate projects under their own AGPL-3.0 licences.
