# Phase 0 - Architecture (pointer)

Canonical documents:

* `docs/architecture/SYSTEM-ARCHITECTURE.md` - services, the single-origin URL design, background processing, MagicBusiness layering, resource budget, deviations from the official AVideo Docker setup, platform limitations
* `docs/architecture/AVIDEO-INTEGRATION.md` - how MagicBusiness plugs into AVideo and what Phase 1 must build around the verified gaps
* `docs/architecture/SECURITY-DESIGN.md` - threat model, implemented controls, upstream findings, Phase 1 security requirements

In one line: AVideo v29.10.0 (Streamer) + AVideo-Encoder v8.7.0 + MariaDB 11.4 + memcached run as four containers behind one
HTTPS origin; business logic belongs to the independent plugin `plugin/MagicBusiness` (tables `mh_*`), and no AVideo core
file is modified.
