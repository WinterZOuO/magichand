# Frontend branding: reconnaissance of AVideo v29.10.0

Scope: how an unmodified AVideo v29.10.0 (the version in `vendor-src/AVideo`, running in the Streamer container) lets us
brand it as MagicHand, and which mechanism is the cleanest upgrade-safe one for each item. Rule for every decision:
**no AVideo core file and no third-party plugin file is edited.** Allowed: AVideo's own admin settings (rows in the
database, files AVideo itself writes under `videos/`), our plugin `plugin/MagicBusiness/`, our `deployment/` configuration.

Paths below are relative to the AVideo root (`vendor-src/AVideo` on the host, `/var/www/html/AVideo` in the container)
unless they start with `plugin/MagicBusiness`, `deployment/`, `tests/` or `docs/`. Line numbers are those of v29.10.0.

State of the live stack before any branding (read from the database and the container): `configurations` has
`webSiteTitle = MagicHand` (the installer set it from `WEBSITE_TITLE`), `logo = NULL`, `theme = default`,
`description = NULL`, `language = en_US`. There is **no** `videos/userPhoto/logo.png`, **no** `videos/favicon.png|ico`;
only `videos/faviconPWA*.png` generated from the stock AVideo icon. Every plugin option is at its default.

Enabled plugins (table `plugins`, status `active`): API, CookieAlert, CustomizeAdvanced, CustomizeUser, Gallery, Layout,
Live, MagicBusiness, Meet, MobileManager, NextButton, Permissions, PlayerSkins, PlayLists, ReportVideo, Scheduler,
TheaterButton, User_Location, UserNotifications, YPTSocket. Present but **not** enabled: YouPHPFlix2, TopMenu,
MaintenanceMode, VideoLogoOverlay, and the others in `plugin/`. There is no `plugin/Customize` in this version (the
`ExtraConfig` footer/about hooks in `view/include/footer.php`, `view/about.php` and `view/include/head.php`
are dead code here).

## 1. Logo

| Fact | Where |
|---|---|
| The logo setting is `configurations.logo` (a path relative to the AVideo root). Empty means the stock file `view/img/logo.png`. | `objects/configuration.php:200` (`getLogo`) |
| The admin screen uploads a cropped base64 PNG and writes `videos/userPhoto/logo.png`, then stores that path in `configurations.logo`. | `objects/configurationUpdate.json.php:44-60`, `admin/customize_settings_nativeUpdate.json.php:37-52` |
| The navbar renders it as `<img width="250" height="70" class="img-responsive">` inside `#mainNavbarLogo`. | `view/include/navbarMenuAndLogo.php:29-30` |
| The same logo is used in e-mails (on a **white** card), Open Graph tags, the login JSON, the mobile-app configuration. | `view/include/emailTemplate.php:17`, `objects/functionsMail.php:279`, `objects/functionsOpenGraph.php:73`, `objects/login.json.php:249`, `plugin/MobileManager/getConfiguration.json.php:23` |
| Several core pages hard-code `videos/userPhoto/logo.png` (error page, offline page, DDoS captcha, `logo.png.php`, the Meet plugin). With no such file they show a broken image today. | `view/error.php:499`, `view/include/offlinePage.php:77`, `view/ddosCaptcha.php:161`, `view/logo.png.php:3`, `plugin/Meet/api.js.php:161` |
| Player watermark uses the same logo but is off (`PlayerSkins.showLogo=false`, `showLogoOnEmbed=false`). | `plugin/PlayerSkins/PlayerSkins.php:343-345` |

Decision: **AVideo's own mechanism**. Generate the logo file once (from the brand SVGs in `docs/brand/`), place it at
`videos/userPhoto/logo.png` and set `configurations.logo = 'videos/userPhoto/logo.png'`, exactly what the admin screen does.
Because e-mails put the logo on white and the navbar is made light, the file is the **light-background** variant
(purple/navy lettering); the dark-background variant is used by our own footer on navy. Both are rendered as compact lockups (icon + wordmark, no tagline: at the
navbar height of 44 px the tagline would be 5 px high) at 2x resolution, as PNG so that the Poppins lettering is the brand's on every machine. Keep the player watermark off.

## 2. Favicon, app icon, PWA

| Fact | Where |
|---|---|
| `favicon.ico` is read from `videos/favicon.ico`, falling back to the stock `view/img/favicon.ico`; the PNG likewise (`videos/favicon.png`). | `objects/configuration.php:214-236` |
| The admin screen writes `videos/favicon.png` and generates `favicon.ico` with ImageMagick. | `objects/configurationUpdate.json.php:63-95` |
| PWA icons (`videos/faviconPWA{72..512}.png`) are generated from the favicon PNG on demand. The manifest name and short name are the site title. | `objects/functionsImages.php:1215` (`pwaIconsArray`), `view/manifest.json.php:17-47` |
| The manifest `background_color` and `theme_color` come from `MobileManager.pwa_background_color` (default `#000000`); `related_applications` come from `MobileManager.playStoreApp` and `appleStoreApp`, which default to AVideo's own store apps. | `plugin/MobileManager/MobileManager.php:87-90`, `view/manifest.json.php:29-38` |
| The page `<head>` prints apple-touch-icon, `icon`, `shortcut icon` and the MS tile image from `Configuration::getFavicon()`; the embed page does the same. | `view/include/head.php:87-90`, `view/videoEmbeded.php:225`, `plugin/PlayerSkins/seo.php:52-54` |
| Only the PlayerSkins demo page `plugin/PlayerSkins/playerSample.php:24` hard-codes the stock `view/img/favicon.ico`. | not user-facing |

Decision: **AVideo's own mechanism** for the files (`videos/favicon.png`, `videos/favicon.ico`, delete stale
`videos/faviconPWA*.png` so they regenerate from the new favicon), **MobileManager options** for the manifest colour and
to blank the two AVideo store-app URLs.

## 3. Site title, description, keywords

`configurations.webSiteTitle` (already `MagicHand`) and `configurations.description` (empty) via
`objects/configuration.php:102-107`. The title is used for the `<title>`, the navbar logo `alt`, the PWA manifest names
and e-mails. In v29.10.0 the description is **only** shown in the admin form (`view/configurations_body.php:177`; the
use in `view/include/head.php:109` is commented out), so it has no public effect. The public meta tags come from
`CustomizeAdvanced.keywords` (`head.php:66,85`, default "AVideo, videos, live, movies") and from the page itself
(`<meta name="description">` is built from the video or category being shown). `CustomizeAdvanced.twitter_site` defaults
to "@localhost".

Decision: set title, a short description (stored for admin screens and API clients) and the keywords through the same
fields the admin screens use (`configurations` row, `CustomizeAdvanced` plugin options) from the apply script.

## 4. Themes and skins

* AVideo themes are Bootstrap 3 skins: `view/css/custom/<name>.css` (cerulean, cosmo, cyborg, darkly, default, flatly,
  journal, lumen, netflix, paper, readable, simplex, slate, solar, spacelab, standstone, superhero, united, yeti). The
  active one is `configurations.theme` (a name, or JSON `{light, dark, defaultTheme}`), read by
  `objects/configuration.php:418-480` and `objects/functions.php:6630` (`getCurrentTheme`), printed as
  `<link id="customCSS">` in `view/include/head.php:132-134`. A visitor can override it with the `customCSS` cookie
  or request parameter (whitelisted names only).
* The Gallery plugin shows a theme picker to every visitor (`Gallery.allowSwitchTheme=true`, 19 themes). For a branded
  product it must be off, otherwise a visitor can replace the MagicHand look with "Cyborg".
* Dark mode: the Layout plugin has a light/dark switch in the sidebar, **off by default**
  (`Layout.canToogleDarkAndLightMode=false`, `view/include/navbarSidebar.php:85`). The `getBodyClass()` helper that would
  add `lightTheme`/`darkTheme` to `<body>` is defined (`objects/functions.php:6621`) but never called in v29.10.0, so there
  is no stable hook to style dark mode.
* The "custom CSS" file `videos/cache/custom.css` is linked only when `$customizePlugin->showCustomCSS` is set, but
  `$customizePlugin` is never defined in this version (`view/include/head.php:143-160` prints an empty
  `<link id="pluginCustomCss">`). The mechanism belongs to the removed Customize plugin and is not usable.
* The **PlayerSkins** plugin controls the Video.js skin (`skin=avideo`); its CSS is loaded **last** (see section 5), so
  player overrides need higher selector specificity.

Decision: keep AVideo's `default` theme as the base (no theme change) and layer our stylesheet on top (section 5).
Switch the theme picker off. Leave dark mode off and document it as a limitation.

## 5. Custom CSS / JS / head injection (the key mechanism)

* Every plugin may implement `getHeadCode()` (`plugin/Plugin.abstract.php:124`). `AVideoPlugin::getHeadCode()`
  concatenates the result of all **enabled** plugins (`plugin/AVideoPlugin.php:57-90`) and `view/include/head.php:5,208`
  prints it inside `<head>` on every page that uses the standard head (home, watch page, channels, `Page`-based pages
  such as our portals). `getFooterCode()` (`plugin/Plugin.abstract.php:120`, `plugin/AVideoPlugin.php:232`) does the same
  at the end of the body inside `<div id="pluginFooterCode">` (`view/include/footer.php:82-87`).
* The **Layout** plugin post-processes the final HTML (`plugin/Layout/Layout.php:611` `organizeHTML`): every
  `<link href>` is moved to the end of `<head>` and sorted (`_sortCSS`, `Layout.php:1216`): bootstrap, `view/css/custom`,
  `navbar.css`, Gallery `style.css`, animate, `main.css` come first; `video-js`, `videojs`, `PlayerSkins/*` come last;
  everything else keeps its relative position **between** those two groups. A `<link ... type="text/css">` that is not on
  the critical list is turned into a deferred `rel="preload" media="print" onload` link (`Layout.php:730-748`), which
  shows an unstyled page first (flash). **A link without `type="text/css"` is left alone**, so our link must not carry
  that attribute.
* `getURL()` (`objects/functions.php:7577`) returns a cache-busted URL (`?cache=<mtime>_<ctime>`) and honours a CDN.
* Static files under `plugin/MagicBusiness/assets/` are served by Apache; the plugin's `.htaccess` only denies
  sql/md/json/html/env/log/lock/tmpl files and the plugin class itself, so `.css`, `.svg`, `.png`, `.woff2` pass.

Decision: **`plugin/MagicBusiness/assets/css/theme.css` linked from `MagicBusiness::getHeadCode()`** with a plain
`<link rel="stylesheet" href="getURL(...)" id="mh-theme">` (no `type`). One file, tokens as CSS variables, no JS, no
inline style. It lands after AVideo's own CSS and before the player CSS; player overrides therefore use more specific
selectors. A plugin option (`themeEnabled`, default on) is the kill switch. This is upgrade-safe: it uses a public
plugin hook and our own file only.

Rejected: `CustomizeAdvanced.beforeNavbar` / `footerHTMLCode` / `menuBarHTMLCode` textareas (raw HTML stored in the
database, easy to lose, and `beforeNavbar` is printed through the same hook anyway); editing `view/css/custom/default.css`
(core); Layout "accessibility" CSS (different purpose).

## 6. Navbar, sidebar and navigation links

* The navbar is `view/include/navbar.php` + `navbarMenuAndLogo.php`; the left drawer (hamburger) is
  `view/include/navbarSidebar.php`. Plugin entries come from `AVideoPlugin::navBarButtons()`
  (`navbarSidebar.php:217`): MagicBusiness already uses it (`Services/NavLinks.php`) for the member, tutor and admin
  portal links, which render as `<li><div><a class="btn btn-default btn-block">`.
* The stock **Help**, **About** and **Contact** entries (`navbarSidebar.php:704-741`) open `/help`, `/about`, `/contact` in
  a modal. The stock About page is unsuitable for a product (a religious quote plus server information:
  `view/about.php:19-44`). They are switched off with `CustomizeAdvanced.disableHelpLeftMenu` and
  `disableAboutLeftMenu`; Contact stays (it is the only working contact form). The other sidebar entries (Home,
  Trending, categories, upload/encoder buttons) are permission-driven and stay as they are.

Decision: sidebar styled by `theme.css` (selectors on `#sideBarContainer`, `.nav.navbar-nav`, `.btn-default` inside the
drawer); our portal links keep their markup (`NavLinks`) and gain a `mh-nav-link` class so they can be styled and tested.

## 7. Home page (tutorial catalogue)

* The home page is the **Gallery** plugin (`Gallery::getFirstPage()` returns `plugin/Gallery/view/modeGallery.php` when
  YouPHPFlix2 is off, `plugin/Gallery/Gallery.php:232`; sections in `plugin/Gallery/view/mainArea.php`). YouPHPFlix2 is
  present but disabled; enabling it would swap the whole home page, which is not wanted.
* Gallery options (all stored in `plugins.object_data`, listed with `AVideoPlugin::getObjectData('Gallery')`):
  `BigVideo` (a featured card) and `BigVideoLive` (a select: 0 Disable, 1 Live and VOD = stock, 2 Live only; the autoplaying hero player, `plugin/Gallery/view/BigVideoLive.php`, an iframe of `/liveNow`), `Shorts`, `Suggested`, `PlayLists`, `Trending`, `DateAdded`, `PrivateContent`, `MostWatched`,
  `MostPopular`, `SortByName`, `SubscribedChannels`, `SubscribedTags`, `Categories`, each with `<Section>CustomTitle`,
  `<Section>RowCount`, `<Section>Order`; plus `screenColsLarge/Medium/Small/XSmall` (6/3/2/1 by default) and
  `allowSwitchTheme`.
* Custom section titles are printed **raw** (not through `__()`), so they would stay English; the built-in titles are
  translated by AVideo's locale files. Keep all `CustomTitle` values empty.

Decision: use these options only. Make the home page a tutorial catalogue: the big autoplaying hero player OFF (`BigVideoLive` = Disable; and the `BigVideo`
card off. The first version of the plan turned off `BigVideo` only and the hero player stayed: it comes from `BigVideoLive`; seen in the
first screenshots, it fills the first 900 px at 1440 wide so that no tutorial is visible without scrolling, it starts streaming on arrival, and
with paid tutorials it would show a player the visitor may not use), suggested tutorials first (`Suggested`: the admin marks a tutorial as
suggested), then `DateAdded`, `Trending`, `MostPopular`, playlists, `Categories`; switch off `Shorts`, `PrivateContent`, `MostWatched`
(duplicates MostPopular), `SortByName`; 4 columns on large screens (6 makes tiles too small); theme picker off. Defaults of the other
sections stay. No replacement of the page. (The hero back on is an owner choice, see THEME.md.)

## 8. Footer, about and legal pages

* The footer is `<footer id="mainFooter">` with the fixed text "Powered by AVideo ® Platform v29.10.0"
  (`view/include/footer.php:19-37`); it shows the exact software version to every visitor. Its inline style comes from
  `CustomizeAdvanced.footerStyle` plus `display: none`; the script `checkFooter()` at the end of `footer.php` fades it in
  and toggles `position: fixed/relative`.
* `CustomizeAdvanced.footerHTMLCode` is echoed after the footer (`footer.php:93-95`), and `getFooterCode()` output is
  printed in `#pluginFooterCode` (`footer.php:82-87`).

Decision: our own footer through **`MagicBusiness::getFooterCode()`** (brand mark, "Contact", the AGPL credit
"Powered by AVideo" without the version number), and the stock footer hidden with an `!important` rule in `theme.css`
(the inline `display:none` plus `fadeIn()` makes `!important` necessary). Legal pages (terms, privacy) need owner-supplied
text and are **not** invented; see "Owner questions" in `THEME.md`.

## 9. Typography

AVideo's CSS uses the Bootstrap 3 stack (Helvetica Neue, Arial). The brand SVGs name `Poppins` first with a system
fallback. Decision: system font stack with Poppins first (`font-family: Poppins, 'Segoe UI', 'Helvetica Neue', Arial,
sans-serif`), **no web font downloaded or shipped** for the UI; browsers that have Poppins installed use it, everyone else
gets the system font. (The logo PNG/ICO export needs Poppins only to rasterise the lettering once; that happens in a
throw-away container and the font is not part of the repository.)

## 10. Items where AVideo offers nothing and what we do instead

| Item | Result |
|---|---|
| `view/error.php` / offline page / DDoS captcha use the stock look | they pick up our logo via `videos/userPhoto/logo.png`; nothing else |
| Login dialog / modals | styled through the same stylesheet (Bootstrap classes) |
| The loader overlay (`Layout.pageLoader=avideo`) is a blue spinner (`plugin/Layout/loaders/avideo.html`) | recoloured by an attribute selector in `theme.css` |
| Video.js player skin | colours of the progress bar, big play button and control bar through higher-specificity selectors |

## Summary: mechanism per item

| Item | Mechanism | Reproducible by |
|---|---|---|
| Logo | file `videos/userPhoto/logo.png` + `configurations.logo` (AVideo's own storage) | `deployment/scripts/apply-branding.sh` |
| Favicon / app icons | `videos/favicon.png`, `videos/favicon.ico`, PWA icons regenerated | same |
| Site title / description / keywords | `configurations` row, `CustomizeAdvanced.keywords` | same |
| PWA colour, store-app URLs | MobileManager options | same |
| Colours, typography, sidebar, buttons, cards, grid, player | `plugin/MagicBusiness/assets/css/theme.css` via `getHeadCode()` | in the repository (nothing to apply) |
| Footer | `getFooterCode()` + hide the stock footer in `theme.css` | in the repository |
| Home page | Gallery options | `apply-branding.sh` |
| Hide AVideo About/Help, theme picker | CustomizeAdvanced and Gallery options | `apply-branding.sh` |
| Portals (member, tutor, admin) | `Controllers/Portal/Html.php`, `Runner.php`, `Services/NavLinks.php` + `theme.css` | in the repository |
| Bilingual readiness | all new strings through `__()`; default language untouched | in the repository |
