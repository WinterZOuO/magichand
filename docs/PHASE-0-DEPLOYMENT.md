# Phase 0 - Deployment (pointer)

Canonical document: `docs/phase-0/DEPLOYMENT.md` (install, start/stop, tests, plugin workflow, production design,
backup and recovery, resource budget, upgrade).

Quick start (development, Docker Desktop):

```bash
bash deployment/scripts/gen-secrets.sh && bash deployment/scripts/build-images.sh && bash deployment/scripts/make-certs.sh
docker compose up -d            # https://localhost:8443/  (Encoder at /Encoder/)
bash deployment/scripts/run-tests.sh            # plugin tests (the one documented test command)
bash tests/acceptance/run-all.sh                # black-box acceptance run against the live stack
```

Architecture and the reasons behind the choices: `docs/architecture/SYSTEM-ARCHITECTURE.md`.
