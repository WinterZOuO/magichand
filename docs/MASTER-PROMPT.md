# MagicHand — Phase 0 & Phase 1 Development Master Prompt

> Source: project owner's master specification (saved verbatim). This is the canonical requirements document for Phase 0 and Phase 1.

## 1. Project Overview

**Project Name:** MagicHand

**Project Type:** Multi-Tutor Magic Tutorial Video Platform

**Core Architecture:** AVideo Core + Independent Custom Business Plugin

MagicHand is a multi-creator online magic tutorial video platform. Tutors can upload and manage their own magic tutorial videos. Members can purchase individual videos or subscribe to membership plans to unlock premium content.

The platform consists of three user portals:

1. **Admin Portal** — Platform administration and business management.
2. **Tutor Portal** — Tutor profile, video management and earnings.
3. **Member Portal** — Registration, membership, purchases and video access.

The underlying video infrastructure must use AVideo Core.

All MagicHand-specific business logic must be implemented through an independent AVideo plugin named:

`MagicBusiness`

## 2. Architectural Principles

Follow these principles throughout development:

1. Use AVideo Core as the foundation for video management, encoding, streaming, user authentication and native video permissions.
2. Develop MagicBusiness as an independent plugin using AVideo Plugin Architecture.
3. Do not directly modify AVideo Core source code.
4. Do not modify encrypted third-party plugins.
5. Reuse existing AVideo functionality whenever possible.
6. Avoid duplicating user accounts, video records, payment records or permission systems.
7. Keep MagicHand-specific business logic independent of AVideo implementation details wherever practical.
8. All financial operations must be auditable.
9. All payment callbacks must be idempotent.
10. All privileged operations must enforce server-side authorization.
11. Build a modular, testable and maintainable architecture.
12. Do not assume undocumented APIs, hooks or database structures exist. Verify them against the actual installed AVideo source code.

### Architecture

```text
MagicHand Platform
│
├── Admin Portal
├── Tutor Portal
└── Member Portal
       │
       ▼
MagicBusiness Plugin
│
├── Identity & Roles
├── Commerce
├── Orders
├── Entitlements
├── Wallet Ledger
├── Commission
├── Payout
├── Referral
└── Dashboard & Reports
       │
       ▼
AVideo Core + Official Plugins
│
├── User Authentication
├── Video Management
├── Video Encoding
├── HLS Streaming
├── Video Permissions
├── YPTWallet
├── Payment Integrations
└── Membership Integrations
       │
       ▼
MySQL / MariaDB + Media Storage
```

---

# PHASE 0 — Infrastructure & Codebase Reconnaissance

## Objective

Establish a reliable AVideo development environment and understand the actual AVideo extension architecture before implementing MagicHand business functionality.

Do not start implementing Phase 1 business modules until the Phase 0 acceptance criteria have been satisfied.

## 0.1 AVideo Installation

Deploy AVideo Core using its official installation method.

Requirements:

- Linux server environment.
- PHP version compatible with the selected AVideo release.
- Apache Web Server.
- MySQL or MariaDB.
- FFmpeg and FFprobe.
- AVideo Streamer.
- AVideo Encoder.
- Persistent video storage.
- HTTPS configuration.
- Background processing.

Use Docker Compose where officially supported and practical.

Separate the following services:

- Streamer
- Encoder
- Database
- Cache, if required
- Media storage

Provide:

- Docker Compose configuration.
- Environment configuration template.
- Installation documentation.
- Backup and recovery instructions.
- Development and production deployment instructions.

Never commit secrets, passwords, payment credentials or private API keys.

## 0.2 AVideo Codebase Reconnaissance

Inspect the actual source code and document the following components:

### Plugin Architecture

Investigate:

- Plugin loading mechanism.
- Plugin base classes.
- Plugin initialization.
- Plugin activation and deactivation.
- Plugin version management.
- Plugin database migration mechanism.
- Plugin configuration.
- Plugin menus.
- Plugin hooks and event callbacks.
- Plugin API routing.

### User and Authentication System

Inspect:

- User model.
- User authentication.
- User roles and permissions.
- User groups.
- Session management.
- Password management.
- Existing user APIs.

### Video System

Inspect:

- Video model.
- Video ownership.
- Video upload process.
- Video encoding workflow.
- Video privacy settings.
- Video permission verification.
- Video playback authorization.
- HLS delivery.

### Existing Commercial Plugins

Inspect the installed versions and actual source availability of:

- YPTWallet
- PayPerView
- Subscription
- FansSubscriptions
- StripeYPT
- PayPalYPT

Determine:

1. Which plugins are available.
2. Which plugins are free or paid.
3. Which plugins have accessible source code.
4. Which APIs or hooks are available.
5. How payment callbacks are processed.
6. How wallet transactions are recorded.
7. How video purchase permissions are enforced.
8. Whether external plugins can be integrated without modifying their source.

Do not assume that purchasing a plugin provides access to its internal source code.

## 0.3 Integration Specification

Create a technical integration document:

`docs/PHASE-0-AVIDEO-INTEGRATION.md`

It must include:

- AVideo version and installation details.
- Plugin architecture findings.
- Available hooks.
- Available API endpoints.
- User model integration.
- Video model integration.
- Payment integration.
- Wallet integration.
- Permission integration.
- Known limitations.
- Required custom development.
- Third-party plugin dependencies.

Every important technical finding must reference an actual source file, class, method or documented API.

If something cannot be verified, explicitly mark it as UNVERIFIED.

## 0.4 MagicBusiness Plugin Skeleton

Create the initial independent plugin:

`plugin/MagicBusiness/`

Suggested structure:

```text
MagicBusiness/
├── MagicBusiness.php
├── version.json
├── index.php
├── pluginMenu.html
├── Objects/
├── Controllers/
├── Services/
├── Models/
├── API/
├── install/
├── view/
│   ├── admin/
│   ├── tutor/
│   └── member/
├── assets/
│   ├── css/
│   └── js/
└── tests/
```

Follow the actual AVideo plugin conventions discovered in Phase 0.

The plugin must:

- Install successfully.
- Activate and deactivate successfully.
- Register its own configuration.
- Create and upgrade its own database tables.
- Avoid modifying AVideo Core tables.
- Provide a basic administrative plugin page.
- Log errors without exposing sensitive information.

## 0.5 Phase 0 Deliverables

Produce:

```text
docs/
├── PHASE-0-AVIDEO-INTEGRATION.md
├── PHASE-0-DEPLOYMENT.md
├── PHASE-0-ARCHITECTURE.md
└── PHASE-0-ACCEPTANCE-REPORT.md

workspace/
├── docker-compose.yml
├── .env.example
└── plugin/MagicBusiness/
```

## Phase 0 Acceptance Criteria

- AVideo Core is running.
- Administrator can log in.
- A test member can register and log in.
- A test tutor can upload a video.
- Encoder successfully processes the video.
- The video can be played through AVideo.
- Plugin MagicBusiness can be activated.
- Plugin database installation works.
- Actual AVideo integration interfaces are documented.
- No direct modification of AVideo Core is required.

---

# PHASE 1 — MagicHand Member & Business Core

## Objective

Build the commercial and account management foundation of MagicHand.

Phase 1 must establish three operational portals and the core business workflows.

The primary focus is:

- User management.
- Tutor management.
- Membership management.
- Video purchase permissions.
- Orders and payments.
- Internal financial ledger.
- Revenue sharing.
- Payout management.
- Administrative control.

Do not implement advanced social features, live streaming, recommendation algorithms or AI video generation in this phase.

## 1.1 Identity & Role Management

Use AVideo's native user identity as the primary authentication source.

MagicBusiness must extend the existing identity system instead of creating a second independent account system.

Support three business roles:

### Admin

- Full platform administration.
- User management.
- Tutor approval.
- Membership management.
- Order management.
- Financial management.
- Revenue configuration.
- Payout approval.
- Platform reporting.

### Tutor

- Manage personal tutor profile.
- Upload and manage own videos through AVideo.
- View video sales.
- View earnings.
- View commission breakdown.
- View wallet balance.
- Submit payout requests.

### Member

- Register and log in.
- Manage personal profile.
- View membership status.
- Purchase videos.
- View purchased videos.
- View order history.
- Access entitled videos.

Important:

A user's AVideo account ID must be the canonical identity identifier.

MagicBusiness should maintain its own extension records and business roles.

Do not rely on frontend role checks alone.

All role permissions must be validated on the server.

## 1.2 Tutor Management

Create a tutor management module.

Admin functions:

- View all tutors.
- Approve or reject tutor applications.
- Suspend or reactivate tutors.
- Configure tutor commission rates.
- View tutor performance.
- View tutor financial records.

Tutor functions:

- Edit tutor profile.
- Upload videos through AVideo.
- Manage video descriptions and categories.
- View published videos.
- View sales and earnings.

Every tutor-owned video must be associated with the corresponding AVideo user ID.

Do not create duplicate video records unless a separate business metadata record is necessary.

## 1.3 Membership Management

Implement platform membership plans.

Initial example:

| Plan | Price | Access |
|---|---:|---|
| Basic | Free | Free videos |
| Silver | Configurable | Silver content |
| Gold | Configurable | Silver + Gold content |
| VIP | Configurable | All designated premium content |

Admin functions:

- Create membership plans.
- Edit membership plans.
- Set prices.
- Set billing intervals.
- Configure included access levels.
- Activate or deactivate plans.

Member functions:

- View available plans.
- Purchase membership.
- View current membership.
- View expiration date.
- View membership history.

Use AVideo User Groups and the official Subscription plugin where compatible.

MagicBusiness must maintain the business-side subscription records and synchronize access permissions reliably.

Do not assume membership purchase automatically grants every required permission without testing.

## 1.4 Video Commerce

Support two initial video access models.

### A. Individual Video Purchase

Members can purchase individual videos.

Each purchasable video must support:

- Video ID.
- Owner tutor ID.
- Product price.
- Currency.
- Purchase type.
- Access duration.
- Publication status.

Purchase types:

- Permanent access.
- Time-limited access.

Example:

| Video | Price | Access |
|---|---:|---|
| Coin Magic Basics | 28 HKD | Permanent |
| Card Vanish | 58 HKD | 7 days |
| Advanced Stage Magic | 128 HKD | 30 days |

Permanent access must not expire.

Time-limited access must expire according to the configured entitlement expiration timestamp.

### B. Membership-Based Access

Videos can be configured to require:

- Basic membership.
- Silver membership.
- Gold membership.
- VIP membership.

The backend must determine access rights.

Never trust a frontend flag indicating that a video has been purchased.

### Entitlement Service

Create a central Entitlement Service.

It must determine whether a member can watch a video based on:

1. Permanent purchase.
2. Active time-limited purchase.
3. Active membership.
4. Applicable access group.
5. Administrative override, if explicitly configured.

The service must return:

- Allowed or denied.
- Access reason.
- Expiration time, if applicable.

All video playback authorization must be enforced server-side.

Integrate with AVideo's actual permission mechanism.

If a secure integration cannot be achieved through documented hooks or APIs, document the limitation and implement an approved server-side adapter rather than bypassing AVideo security.

## 1.5 Orders & Payments

Create a unified business order module.

Supported initial order types:

- Individual video purchase.
- Membership subscription.

Order statuses:

- PENDING
- PAID
- FAILED
- CANCELLED
- REFUNDED

Required order fields:

- Order ID.
- Member ID.
- Product type.
- Product reference.
- Original price.
- Discount.
- Final price.
- Currency.
- Payment provider.
- Payment transaction ID.
- Payment status.
- Creation time.
- Payment time.

Requirements:

- Integrate with available AVideo payment plugins.
- Verify payment callbacks.
- Ensure callback idempotency.
- Prevent duplicate order settlement.
- Grant entitlements only after verified payment.
- Support refund status and permission revocation.
- Keep an auditable transaction history.

Do not store credit card information.

Do not assume that a browser redirect means payment succeeded.

## 1.6 Wallet & Revenue Sharing

Create a reliable financial ledger.

Example transaction:

Video sale price: HKD 100

- Tutor share: 70%
- Platform share: 30%

Expected allocation:

- Tutor: HKD 70.
- Platform: HKD 30.

Commission rates must be configurable by administrator.

Support:

- Default platform commission.
- Tutor-specific commission.
- Historical commission snapshots.
- Revenue records.
- Wallet balances.
- Pending earnings.
- Available earnings.
- Withdrawn earnings.

Important financial rules:

1. Never modify historical transaction amounts when commission settings change.
2. Every financial operation must create an immutable ledger entry.
3. Use database transactions for related financial operations.
4. Use integer minor currency units wherever practical.
5. Prevent duplicate commission allocation.
6. Refunds must create compensating ledger entries instead of deleting historical transactions.
7. Maintain reconciliation between paid orders and financial ledger entries.

The AVideo YPTWallet plugin may be reused where suitable, but do not create competing wallet balances without defining a clear source of truth.

The MagicBusiness financial ledger should be the authoritative record of tutor earnings and platform commission.

## 1.7 Payout Management

Tutor functions:

- View available balance.
- Submit withdrawal requests.
- View payout history.
- View payout status.

Admin functions:

- View pending requests.
- Approve requests.
- Reject requests.
- Record completed payments.
- Record payment references.
- Add administrative notes.

Payout statuses:

- REQUESTED
- APPROVED
- REJECTED
- PROCESSING
- COMPLETED
- FAILED

Use manual administrator-approved payout as the initial implementation.

Do not implement automatic bank transfers in Phase 1.

## 1.8 Referral System

Implement a basic referral system.

Requirements:

- Every member can have a unique referral code.
- New members can register using a referral code.
- Record referral relationships.
- Prevent self-referral.
- Prevent changing an established referral relationship.
- Provide administrator search and reporting.

Referral commissions are optional and should remain disabled until explicitly configured.

## 1.9 Three User Portals

### Admin Portal

Dashboard:

- Total members.
- Total tutors.
- Pending tutor applications.
- Total video sales.
- Total membership sales.
- Platform revenue.
- Tutor liabilities.
- Pending payouts.

Management pages:

- Members.
- Tutors.
- Videos.
- Membership plans.
- Orders.
- Transactions.
- Commissions.
- Payout requests.
- Referrals.
- System settings.

### Tutor Portal

Dashboard:

- Total published videos.
- Total video sales.
- Total earnings.
- Pending earnings.
- Available balance.
- Total subscribers, if supported.

Management pages:

- Tutor profile.
- My videos.
- Sales history.
- Earnings.
- Wallet.
- Payout requests.

Tutors must only access their own records.

### Member Portal

Dashboard:

- Current membership.
- Purchased videos.
- Recent orders.
- Membership expiration.

Management pages:

- Personal profile.
- Membership plans.
- My purchases.
- My subscriptions.
- Order history.
- Referral code.

## 1.10 Database Design

Use independent MagicBusiness tables.

Proposed tables:

```text
mh_tutor_profiles
mh_user_roles
mh_membership_plans
mh_memberships
mh_video_products
mh_orders
mh_order_items
mh_payments
mh_entitlements
mh_wallet_accounts
mh_wallet_ledger
mh_commission_rules
mh_commissions
mh_payout_requests
mh_referral_codes
mh_referrals
mh_audit_logs
```

Requirements:

- Use foreign keys where supported and appropriate.
- Add indexes for frequently queried fields.
- Add unique constraints for external payment references and idempotency keys.
- Use UTC timestamps internally.
- Store currency explicitly.
- Keep historical business records.
- Implement database migration and rollback procedures.

Do not duplicate AVideo user or video records unnecessarily.

---

# 3. Security Requirements

Security is mandatory.

Implement:

- Server-side authorization.
- CSRF protection.
- Input validation.
- SQL injection protection.
- XSS protection.
- Secure session handling.
- Payment webhook verification.
- Idempotent financial operations.
- Audit logging.
- Rate limiting for sensitive endpoints.
- Restricted access to tutor financial records.
- Restricted access to administrative functions.

Never expose:

- Payment secrets.
- Database credentials.
- Private API tokens.
- Internal financial information belonging to other tutors.

Video protection must include server-side access verification and short-lived playback authorization wherever supported.

Document the limitations of DRM and screen recording protection.

---

# 4. Testing Requirements

Create automated tests for:

### Identity

- Member registration.
- Tutor role assignment.
- Unauthorized access rejection.
- Cross-tutor data isolation.

### Video Access

- Free video access.
- Purchased video access.
- Permanent entitlement.
- Expired entitlement.
- Membership-based access.
- Revoked access.
- Direct playback URL authorization.

### Payments

- Successful payment.
- Failed payment.
- Duplicate callback.
- Invalid callback signature.
- Refund.
- Duplicate settlement prevention.

### Financial Operations

- Correct commission calculation.
- Tutor wallet credit.
- Platform commission credit.
- Duplicate commission prevention.
- Refund ledger entries.
- Payout approval.
- Payout rejection.
- Payout completion.

### Referral

- Valid referral.
- Invalid referral.
- Self-referral prevention.
- Duplicate relationship prevention.

All tests must run without modifying production financial records.

---

# 5. Development Workflow

Follow a structured development workflow.

Before implementation:

1. Inspect the repository.
2. Read existing documentation.
3. Verify AVideo source compatibility.
4. Identify available hooks and APIs.
5. Write technical specifications.
6. Define database schema.
7. Define acceptance criteria.

During implementation:

1. Work in small modules.
2. Write tests alongside functionality.
3. Avoid unnecessary changes to existing code.
4. Keep business logic in MagicBusiness.
5. Document third-party dependencies.
6. Run relevant tests after each module.

After implementation:

1. Run the complete test suite.
2. Review security.
3. Review database migrations.
4. Review financial calculations.
5. Verify permissions.
6. Produce implementation documentation.

Do not claim a feature is complete until its tests pass.

If an integration is blocked by unavailable APIs or encrypted plugin code, document the blocker and propose an alternative without silently modifying third-party code.

---

# 6. Documentation & Project Deliverables

Maintain the following project structure:

```text
workspace/
├── docs/
│   ├── architecture/
│   │   ├── SYSTEM-ARCHITECTURE.md
│   │   ├── AVIDEO-INTEGRATION.md
│   │   └── SECURITY-DESIGN.md
│   │
│   ├── database/
│   │   └── DATABASE-SCHEMA.md
│   │
│   ├── phase-0/
│   │   ├── DEPLOYMENT.md
│   │   ├── CODEBASE-RECONNAISSANCE.md
│   │   └── ACCEPTANCE-REPORT.md
│   │
│   └── phase-1/
│       ├── PRD.md
│       ├── TDD.md
│       ├── API-SPECIFICATION.md
│       ├── DATABASE-DESIGN.md
│       ├── TEST-SPECIFICATION.md
│       └── ACCEPTANCE-REPORT.md
│
├── plugin/
│   └── MagicBusiness/
│
├── tests/
│
├── deployment/
│
└── README.md
```

---

# 7. Final Acceptance Criteria

## Phase 0

AVideo must be deployed and functional.

MagicBusiness must install and activate successfully.

All required AVideo integration interfaces must be documented and verified.

## Phase 1

A complete end-to-end workflow must work:

1. Administrator creates or approves a tutor.
2. Tutor logs in.
3. Tutor uploads a magic tutorial video.
4. Administrator or tutor configures the video sales policy.
5. Member registers.
6. Member purchases a video or membership.
7. Payment is verified.
8. MagicBusiness creates the corresponding entitlement.
9. Member can watch the authorized video.
10. Tutor receives the correct earnings allocation.
11. Administrator can inspect the financial records.
12. Tutor can request a withdrawal.
13. Administrator can approve and record the payout.

All financial records must be auditable.

All video access must be authorized server-side.

All three portals must enforce role-based access control.

---

# 8. Initial Agent Instruction

Start with **Phase 0 only**.

Do not immediately generate the entire platform.

First inspect the actual AVideo repository and deployment environment.

Produce:

1. Codebase reconnaissance report.
2. Plugin integration report.
3. Deployment plan.
4. Architecture proposal.
5. Verified API and Hook inventory.
6. Phase 0 acceptance checklist.

Then implement the MagicBusiness plugin skeleton.

Stop and report the Phase 0 results before proceeding to Phase 1.

Do not invent AVideo functionality.

Do not silently substitute unsupported integrations.

**The primary objective is to build MagicHand as a maintainable commercial platform on top of AVideo, without creating unnecessary forks of the underlying video system.**
