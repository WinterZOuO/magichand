# Phase 0 - AVideo integration specification (pointer)

The content lives in two canonical documents; this file only maps the required topics to them.

* `docs/architecture/AVIDEO-INTEGRATION.md` - the integration contract (hooks, endpoints, roles, playback authorization, payments, Phase 1 prerequisites)
* `docs/phase-0/CODEBASE-RECONNAISSANCE.md` - the evidence: file / class / method / line references into AVideo v29.10.0 and Encoder v8.7.0, and the UNVERIFIED register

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
