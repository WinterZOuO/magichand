#!/usr/bin/env bash
# Frontend branding acceptance (docs/frontend/THEME.md). On the LIVE stack:
#   A  applying the branding is idempotent (a second run changes nothing and rewrites no file)
#   B  the files and AVideo settings the branding owns are in place and served
#   C  the MagicHand stylesheet and footer reach the pages through the plugin hooks only (one <link>, no type attribute)
#   D  the web app manifest is MagicHand's, not AVideo's
#   E  the portals keep their security properties after the restyle (no-store, CSRF token, role-dependent sidebar links, JSON mode)
#   F  the kill switch (plugin option themeEnabled) gives stock AVideo back, and turning it on again restores the look
# Visual evidence (screenshots) is tests/visual/run-capture.sh; the byte comparison with upstream AVideo is 15-no-core-modification.sh.
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

# AVideo treats clients without a browser User-Agent as bots and leaves the sidebar out.
BUA=(-A "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36")
BRAND=(bash deployment/scripts/apply-branding.sh)
PAGE="$RES/branding-page.html"
HDRS="$RES/branding-headers.txt"
ANON="$JARS/branding-anon"
MEMBER="$JARS/branding-member"; TUTOR="$JARS/branding-tutor"; ADMIN="$JARS/branding-admin"

# Whatever happens below, leave the look ON (the default state of the stack).
restore_theme() { docker compose exec -T -u www-data streamer php plugin/MagicBusiness/install/branding.php theme-on >/dev/null 2>&1 || true; }
trap restore_theme EXIT

fetch() { # fetch <jar> <url>  -> body in $PAGE, headers in $HDRS, prints the status code
  hc "${BUA[@]}" -L -c "$1" -b "$1" -D "$HDRS" -o "$PAGE" -w '%{http_code}' "$2" | tr -d '\r'
}
count_in_page() { grep -o -- "$1" "$PAGE" | wc -l | tr -d ' '; }

step "A. Applying the branding twice changes nothing the second time"
OUT1="$("${BRAND[@]}" apply 2>&1)" && R1=0 || R1=$?
say "  first apply (exit $R1): $(printf '%s\n' "$OUT1" | tail -1)"
expect "the apply command succeeds (exit 0, nothing skipped)" "0" "$R1"
LOGO_BEFORE="$(sx sha1sum /var/www/html/AVideo/videos/userPhoto/logo.png | cut -d' ' -f1)"
OUT2="$("${BRAND[@]}" apply 2>&1)" && R2=0 || R2=$?
say "  second apply (exit $R2): $(printf '%s\n' "$OUT2" | tail -1)"
expect "the second apply reports no change" "0 change(s), 0 skipped" "$OUT2"
LOGO_AFTER="$(sx sha1sum /var/www/html/AVideo/videos/userPhoto/logo.png | cut -d' ' -f1)"
expect "the logo file was not rewritten" "$LOGO_BEFORE" "$LOGO_AFTER"
OUT3="$("${BRAND[@]}" check 2>&1)" && R3=0 || R3=$?
expect "check mode: the stack is in the planned state (exit 0)" "in the planned state" "$OUT3"
[ "$R3" = 0 ] && ok "check exits 0" || bad "check exit code $R3"

step "B. Files and settings"
R="$(http "${BUA[@]}" "$BASE/videos/userPhoto/logo.png")"; expect "logo is served as a PNG" "HTTP 200 image/png" "$R"
SIG="$(head -c 8 "$RES/last.bin" | od -An -tx1 | tr -d ' \n')"; expect "logo has the PNG signature" "89504e470d0a1a0a" "$SIG"
R="$(http "${BUA[@]}" "$BASE/videos/favicon.png")"; expect "favicon.png is served" "HTTP 200 image/png" "$R"
R="$(http "${BUA[@]}" "$BASE/videos/favicon.ico")"; expect "favicon.ico is served" "HTTP 200" "$R"
SIG="$(head -c 4 "$RES/last.bin" | od -An -tx1 | tr -d ' \n')"; expect "favicon.ico is an ICO file" "00000100" "$SIG"
expect "site title is MagicHand" "MagicHand" "$(db "SELECT webSiteTitle FROM configurations WHERE id=1")"
expect "AVideo's logo setting points to the installed logo" "videos/userPhoto/logo.png" "$(db "SELECT logo FROM configurations WHERE id=1")"

step "C. The stylesheet and the footer arrive through the plugin hooks only"
CODE="$(fetch "$ANON" "$BASE/")"; expect "home page loads" "200" "$CODE"
expect "exactly one MagicHand stylesheet link" "1" "$(count_in_page 'id="mh-theme"')"
LINK="$(grep -o '<link[^>]*id="mh-theme"[^>]*>' "$PAGE" | head -1)"
say "  link: ${LINK:0:200}"
expect "it points to the plugin's stylesheet" "/plugin/MagicBusiness/assets/css/theme.css" "$LINK"
if [[ "$LINK" == *'type='* ]]; then bad "the link carries a type attribute (Layout would defer it and the page would flash unstyled)"; else ok "no type attribute: Layout leaves the link where it is"; fi
CSS_URL="$(printf '%s' "$LINK" | grep -oP 'href="\K[^"]+' | sed 's/&amp;/\&/g')"
R="$(http "${BUA[@]}" "$CSS_URL")"; expect "the stylesheet is served as CSS" "HTTP 200 text/css" "$R"
expect "it defines the brand tokens" "--mh-navy:" "$(cat "$RES/last.bin")"
if grep -qE '@import|url\(\s*["'\'']?(https?:)?//' "$RES/last.bin"; then bad "the stylesheet requests something from another host"; else ok "the stylesheet makes no external request"; fi
expect "the stock footer (it prints the AVideo version) is hidden by the stylesheet" "#mainFooter" "$(cat "$RES/last.bin")"
expect "the MagicHand footer is on the page" "1" "$(count_in_page 'id="mh-footer"')"
FOOT="$(sed -n 's/.*\(<div class="mh-footer".*\)/\1/p' "$PAGE" | head -c 3000)"
expect "the footer carries the AGPL credit" "AGPL-3.0" "$FOOT"
if grep -qE 'v?[0-9]+\.[0-9]+\.[0-9]+' <<<"${FOOT//https:\/\/localhost:8443/}"; then bad "the MagicHand footer prints a version number"; else ok "the MagicHand footer prints no version number"; fi
expect "the logo in the navbar is the installed one" "videos/userPhoto/logo.png" "$(grep -o '<img[^>]*MagicHand[^>]*>' "$PAGE" | head -3)"
expect "the favicon link is the installed one" "videos/favicon" "$(grep -o '<link rel="shortcut icon"[^>]*>' "$PAGE" | head -1)"
if grep -q 'themeSwitcher\|Switch theme' "$PAGE"; then bad "visitors still get the theme picker"; else ok "no visitor theme picker on the home page"; fi

step "D. Web app manifest"
# A browser fetches the manifest with same-origin headers (Referer/Origin); AVideo's own request guard (autoCSRFGuard in
# objects/include_config.php) sends a request without them to the sign-in page, so this one carries them like a browser's.
R="$(c "${H[@]}" "${BUA[@]}" -o "$RES/last.bin" -w 'HTTP %{http_code} %{content_type}' "$BASE/manifest.json")"; expect "manifest is served" "HTTP 200" "$R"
MAN="$(cat "$RES/last.bin")"
expect "manifest lists the regenerated app icons" "faviconPWA512.png" "$MAN"
expect "manifest name is MagicHand" '"name":"MagicHand"' "$MAN"
expect "manifest colours are the brand navy" '"theme_color":"#1E1440"' "$MAN"
if grep -qi 'youphptube\|play.google.com\|apps.apple.com' <<<"$MAN"; then bad "the manifest still advertises AVideo's store apps"; else ok "the manifest advertises no AVideo store app"; fi

step "E. Portals after the restyle"
[ "$(login "$MEMBER" "$MH_TEST_MEMBER_USER" "$MH_TEST_MEMBER_PASS")" = true ] && ok "member signs in" || bad "member could not sign in"
[ "$(login "$TUTOR" "$MH_TEST_TUTOR_USER" "$MH_TEST_TUTOR_PASS")" = true ] && ok "tutor signs in" || bad "tutor could not sign in"
[ "$(login "$ADMIN" admin "$SYSTEM_ADMIN_PASSWORD")" = true ] && ok "admin signs in" || bad "admin could not sign in"
for portal in member tutor admin; do
  case "$portal" in member) JAR="$MEMBER";; tutor) JAR="$TUTOR";; admin) JAR="$ADMIN";; esac
  CODE="$(fetch "$JAR" "$BASE/plugin/MagicBusiness/view/$portal/index.php?section=dashboard")"
  expect "$portal dashboard loads" "200" "$CODE"
  expect "$portal dashboard uses the portal layout" "mh-portal-$portal" "$(grep -o 'class="container-fluid mh-portal[^"]*"' "$PAGE" | head -1)"
  expect "$portal dashboard shows its figures as tiles" "mh-stat" "$(grep -o 'class="mh-stat"' "$PAGE" | head -1)"
  expect "$portal dashboard is never cached" "no-store" "$(grep -i '^cache-control' "$HDRS" | tail -1)"
done
CODE="$(fetch "$MEMBER" "$BASE/plugin/MagicBusiness/view/member/index.php?section=profile")"
expect "the member profile form posts" 'method="post"' "$(grep -o '<form[^>]*mh-form[^>]*>' "$PAGE" | head -1)"
expect "the form carries a CSRF token field" 'name="csrf"' "$(grep -o '<input type="hidden" name="csrf"' "$PAGE" | head -1)"
R="$(http "${BUA[@]}" -b "$MEMBER" "$BASE/plugin/MagicBusiness/view/member/index.php?section=dashboard&format=json")"
expect "JSON mode still answers" "HTTP 200 application/json" "$R"
expect "JSON mode reports no error" '"error":false' "$(cat "$RES/last.bin")"

for who in member tutor admin; do
  case "$who" in member) JAR="$MEMBER";; tutor) JAR="$TUTOR";; admin) JAR="$ADMIN";; esac
  CODE="$(fetch "$JAR" "$BASE/")"
  LINKS="$(grep -o 'view/[a-z]*/index.php"[^>]*mh-nav-link' "$PAGE" | grep -o 'view/[a-z]*/' | sort -u | tr '\n' ' ')"
  say "  sidebar portal links for $who: ${LINKS:-none}"
  case "$who" in
    member) expect "member sees the member link" "view/member/" "$LINKS"; [[ "$LINKS" == *tutor* || "$LINKS" == *admin* ]] && bad "member sees a link to a portal that is not theirs" || ok "member sees no tutor/admin link" ;;
    tutor)  expect "tutor sees the tutor link" "view/tutor/" "$LINKS"; [[ "$LINKS" == *admin* ]] && bad "tutor sees the admin link" || ok "tutor sees no admin link" ;;
    admin)  expect "admin sees the admin link" "view/admin/" "$LINKS" ;;
  esac
done
CODE="$(code_of "${BUA[@]}" -b "$MEMBER" "$BASE/plugin/MagicBusiness/view/admin/index.php?section=dashboard")"
[[ "$CODE" == 403 || "$CODE" == 302 || "$CODE" == 401 ]] && ok "a member cannot open the admin portal (HTTP $CODE)" || bad "a member got HTTP $CODE from the admin portal"

step "F. Kill switch: themeEnabled off gives stock AVideo, on gives the look back"
OFF="$(docker compose exec -T -u www-data streamer php plugin/MagicBusiness/install/branding.php theme-off 2>&1 | tr -d '\r')"; say "  $OFF"
CODE="$(fetch "$ANON" "$BASE/")"
expect "home loads with the look off" "200" "$CODE"
expect "no MagicHand stylesheet with the look off" "0" "$(count_in_page 'id="mh-theme"')"
expect "no MagicHand footer with the look off" "0" "$(count_in_page 'id="mh-footer"')"
expect "the stock footer element is still there" '<footer' "$(grep -o '<footer[^>]*id="mainFooter"' "$PAGE" | head -1)"
ON="$(docker compose exec -T -u www-data streamer php plugin/MagicBusiness/install/branding.php theme-on 2>&1 | tr -d '\r')"; say "  $ON"
CODE="$(fetch "$ANON" "$BASE/")"
expect "the stylesheet is back with the look on" "1" "$(count_in_page 'id="mh-theme"')"
expect "the footer is back with the look on" "1" "$(count_in_page 'id="mh-footer"')"

summary
