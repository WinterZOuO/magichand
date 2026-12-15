# Security policy

MagicHand is an open-source platform: an unmodified AVideo v29.10.0 + AVideo-Encoder v8.7.0 stack, run with Docker Compose, plus our own
AVideo plugin `plugin/MagicBusiness` (memberships, paid videos, tutors, payments, payouts). Thank you for helping to keep it safe.

## Reporting a vulnerability

**Please report privately. Do not open a public issue, pull request or discussion for a vulnerability.**

1. Open the repository on GitHub: <https://github.com/WinterZOuO/magichand>.
2. Go to the **Security** tab and choose **Report a vulnerability** (GitHub private vulnerability reporting, also called a Security Advisory draft).
3. Describe the problem: what you found, where (file, URL or script), how to reproduce it, what an attacker gains, and the commit or version you tested.

Only the maintainers of the repository can read the report. No e-mail address is needed or published. If the **Report a vulnerability** button
is not shown, the feature is not switched on yet: please open a public issue that says only "I would like to report a security problem
privately" (no details at all) and a maintainer will open a private channel.

Please do not include real credentials, real personal data or payment data in a report. Test only against your own installation, never against
someone else's server.

This is a small project run on a best-effort basis: there is no service-level agreement, but every report is read, and a confirmed problem is
fixed and credited (if you wish) in the advisory.

## Supported versions

Only the current state of the `main` branch is supported. There are no releases or maintenance branches yet; the plugin is pre-1.0
(`plugin/MagicBusiness/version.json`). Fixes land on `main`.

## Scope

In scope (this repository):

* the plugin `plugin/MagicBusiness` (portals, services, payment handling, entitlement and media guard, migrations);
* the deployment files: `docker-compose.yml`, `deployment/` (Dockerfiles, entrypoints, Apache templates, scripts), `.env.example`;
* the test and acceptance tooling in `tests/`.

Out of scope here (please report to the owner of the component):

* AVideo itself and the AVideo-Encoder: they run **unmodified**, so a flaw that exists without MagicHand belongs to the upstream projects
  (<https://github.com/WWBN/AVideo>, <https://github.com/WWBN/AVideo-Encoder>). A flaw in how MagicHand configures or exposes them is in scope.
* third-party plugins shipped inside AVideo, base Docker images, MariaDB, memcached, PHP.
* the **development-only** features: the payment simulator, the playback probe and the local development certificate authority. They are
  disabled unless `MH_ENV=development` is set explicitly (see `docs/architecture/SECURITY-DESIGN.md`). A report that needs those features switched on is
  only in scope if it shows a way to enable them on a production configuration.

## What is already documented

The threat model, the implemented controls and the known residual risks are in `docs/architecture/SECURITY-DESIGN.md`; the production
checklist is in `docs/phase-0/DEPLOYMENT.md` (section 6). Payment providers other than the development simulator are **UNVERIFIED** against
the live services (no provider account was used); that is stated in the documents and is not a vulnerability by itself.

## Secrets in the repository

`.env`, `deployment/local-credentials.env` and `deployment/certs/` are git-ignored and must never be committed. If you find a real secret in the
repository or its history, report it privately as above so it can be rotated before it is discussed in public.
