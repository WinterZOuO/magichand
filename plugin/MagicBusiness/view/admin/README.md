# Admin portal (Phase 1)

`index.php` is a thin front controller; the portal is `Controllers/Portal/AdminPortal.php` (pages and actions listed in
`docs/phase-1/API-SPECIFICATION.md` section 4.3). URL: `view/admin/index.php?section=<page>` (add `&format=json` for JSON).

Access: signed-in AVideo administrators only, resolved from the database on every request (`Roles::actor()`); everyone else
gets 403 (anonymous visitors are sent to the AVideo sign-in page). Every POST needs the same-origin `Origin` header and the
session-bound `csrf` token, is rate limited and audit-logged. The Phase 0 status page is `../../index.php`.
