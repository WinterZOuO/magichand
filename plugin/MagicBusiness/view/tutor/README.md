# Tutor portal (Phase 1)

`index.php` is a thin front controller; the portal is `Controllers/Portal/TutorPortal.php` (pages and actions in
`docs/phase-1/API-SPECIFICATION.md` section 4.2). URL: `view/tutor/index.php?section=<page>` (add `&format=json` for JSON).

Access: users whose tutor status is ACTIVE (a SUSPENDED tutor sees the pages read-only; an administrator who is not a tutor, and
members, get 403). Every query is scoped by the signed-in user's id and every video action checks that the tutor owns the video;
no tutor id is ever accepted from the request. Buyers are never identified in sales lists.
