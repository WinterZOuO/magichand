# Member portal (Phase 1)

`index.php` is a thin front controller; the portal is `Controllers/Portal/MemberPortal.php` (pages and actions in
`docs/phase-1/API-SPECIFICATION.md` section 4.1). URL: `view/member/index.php?section=<page>` (add `&format=json` for JSON).

Access: any signed-in AVideo user; a member only ever sees their own orders, memberships and purchases (other members' orders
answer 404). Payment is never settled by this portal: the checkout hands the buyer to the provider, and only a verified webhook
(`Controllers/webhook.json.php`) can mark an order paid. The development payment simulator is the page `simulator`; it exists
only when `MH_ENV=development` and `MH_DEV_PAYMENT_SIMULATOR=1`.
