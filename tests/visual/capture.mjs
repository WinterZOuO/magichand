// MagicHand visual evidence: screenshots of the live stack with the official Playwright image.
//
// Not run directly: `bash tests/visual/run-capture.sh before|after` starts the container, trusts the development CA
// inside that container only, installs the Playwright library of the SAME version as the image, and runs this file there.
//
// Environment (names only; the values are handed over by run-capture.sh and are never printed or written anywhere):
//   BASE_URL                 https://localhost:8443
//   PHASE                    folder name below OUT_DIR ("before" or "after")
//   OUT_DIR                  where the PNG files go (mounted from docs/frontend/screenshots)
//   SYSTEM_ADMIN_PASSWORD    password of the AVideo "admin" account (.env)
//   MH_TEST_TUTOR_USER/PASS, MH_TEST_MEMBER_USER/PASS   the test accounts (deployment/local-credentials.env)
//   ONLY                     optional: comma-separated shot ids to (re)capture
//   VIEWPORTS                optional: "desktop", "mobile" or "desktop,mobile" (default both)
//
// A real browser User-Agent is used on purpose: AVideo classes non-browser clients as bots and then leaves the sidebar out.
import { chromium } from 'playwright';
import fs from 'node:fs';
import path from 'node:path';

const BASE = (process.env.BASE_URL || 'https://localhost:8443').replace(/\/$/, '');
const PHASE = process.env.PHASE || 'after';
const OUT = path.join(process.env.OUT_DIR || '/out', PHASE);
const ONLY = (process.env.ONLY || '').split(',').map((s) => s.trim()).filter(Boolean);
const WANT_VIEWPORTS = (process.env.VIEWPORTS || 'desktop,mobile').split(',').map((s) => s.trim());

const UA_DESKTOP = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36';
const UA_MOBILE = 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Mobile Safari/537.36';

const VIEWPORTS = [
  { key: 'desktop', width: 1440, height: 900, mobile: false, ua: UA_DESKTOP },
  { key: 'mobile', width: 390, height: 844, mobile: true, ua: UA_MOBILE },
].filter((v) => WANT_VIEWPORTS.includes(v.key));

const ACCOUNTS = {
  admin: { user: 'admin', pass: process.env.SYSTEM_ADMIN_PASSWORD },
  tutor: { user: process.env.MH_TEST_TUTOR_USER, pass: process.env.MH_TEST_TUTOR_PASS },
  member: { user: process.env.MH_TEST_MEMBER_USER, pass: process.env.MH_TEST_MEMBER_PASS },
};

const portal = (name, section, extra = '') => `/plugin/MagicBusiness/view/${name}/index.php?section=${section}${extra}`;

// id, account (null = signed out), path, how much of the page to keep, optional action before the picture.
const SHOTS = [
  { id: '01-home-signed-out', as: null, path: '/', full: true, maxHeight: 2200, keepBanner: true },
  { id: '02-watch-page', as: 'tutor', path: '/video/2/coin-vanish-basics-1', full: true, maxHeight: 1800, still: true },
  { id: '03-sidebar-member', as: 'member', path: '/', sidebar: true },
  { id: '04-sidebar-tutor', as: 'tutor', path: '/', sidebar: true },
  { id: '05-sidebar-admin', as: 'admin', path: '/', sidebar: true },
  { id: '06-member-dashboard', as: 'member', path: portal('member', 'dashboard'), full: true, maxHeight: 2000 },
  { id: '07-member-orders', as: 'member', path: portal('member', 'orders'), full: true, maxHeight: 2000 },
  { id: '08-tutor-dashboard', as: 'tutor', path: portal('tutor', 'dashboard'), full: true, maxHeight: 2000 },
  { id: '09-tutor-videos', as: 'tutor', path: portal('tutor', 'videos'), full: true, maxHeight: 2000 },
  { id: '10-admin-dashboard', as: 'admin', path: portal('admin', 'dashboard'), full: true, maxHeight: 2400 },
  { id: '11-admin-members', as: 'admin', path: portal('admin', 'members'), full: true, maxHeight: 2000 },
];

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

// Watch page: pause the player on a fixed early frame so the control bar and the big play button are on the picture, the same way
// before and after. Silent when the page has no player or the browser cannot decode the video (Playwright's Chromium has no H.264).
async function stillFrame(page) {
  await page.evaluate(async () => {
    const v = document.querySelector('video#mainVideo, video.vjs-tech');
    if (!v) return;
    const until = Date.now() + 8000;
    while (v.readyState < 2 && Date.now() < until) await new Promise((r) => setTimeout(r, 250));
    try { v.pause(); v.currentTime = Math.min(2, v.duration || 2); } catch (e) { /* no decoder: leave the player as it is */ }
    await new Promise((r) => setTimeout(r, 600));
  }).catch(() => {});
  await page.mouse.move(300, 300).catch(() => {});
  await sleep(700);
}

async function login(page, role) {
  const acct = ACCOUNTS[role];
  if (!acct || !acct.user || !acct.pass) throw new Error(`no credentials supplied for the "${role}" account`);
  await page.goto(`${BASE}/`, { waitUntil: 'domcontentloaded', timeout: 90000 });
  // Same origin, so the Origin/Referer headers are the browser's own, as in AVideo's login form. Only booleans come back.
  const res = await page.evaluate(async ({ u, p }) => {
    const r = await fetch('/objects/login.json.php', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: new URLSearchParams({ user: u, pass: p }),
    });
    const j = await r.json().catch(() => ({}));
    return { ok: r.ok, isLogged: !!j.isLogged };
  }, { u: acct.user, p: acct.pass });
  if (!res.ok || !res.isLogged) throw new Error(`login of the "${role}" account failed`);
}

async function settle(page) {
  await page.waitForLoadState('load', { timeout: 90000 }).catch(() => {});
  await page.waitForLoadState('networkidle', { timeout: 12000 }).catch(() => {});
  await page.evaluate(() => document.fonts && document.fonts.ready).catch(() => {});
  await sleep(1800);
}

// On a phone AVideo keeps the left menu open from one page to the next once it was opened, and it then covers the page. The
// pictures of portal pages are about the page, so the menu is closed first; the sidebar pictures are the ones that show it open.
async function closeMenu(page) {
  const menu = page.locator('#sideBarContainer');
  if (await menu.count() && await menu.first().isVisible()) {
    await page.locator('#buttonMenu, button.hamburger').first().click({ timeout: 5000 }).catch(() => {});
    await sleep(900);
  }
}

async function capture(page, shot, vp, file) {
  if (shot.sidebar) {
    // Desktop: AVideo opens the menu from the cookie it keeps; mobile: click the hamburger (it exists on both).
    const burger = page.locator('#buttonMenu, button.hamburger').first();
    if (await burger.count()) {
      await burger.click({ timeout: 8000 }).catch(() => {});
      await sleep(1200);
    }
  }
  const height = shot.full
    ? Math.min(shot.maxHeight || 2000, await page.evaluate(() => Math.max(document.documentElement.scrollHeight, document.body.scrollHeight)))
    : vp.height;
  if (shot.full) {
    await page.screenshot({ path: file, fullPage: true, clip: { x: 0, y: 0, width: vp.width, height }, animations: 'disabled' });
  } else {
    await page.screenshot({ path: file, animations: 'disabled' });
  }
  return height;
}

// HOST_RULES (optional) maps the public name to the Streamer's service name when the container sits on the compose network:
// e.g. "MAP localhost:8443 streamer:8443". The certificate check still uses the name "localhost".
// --autoplay-policy: a person's browser usually lets a video start; headless Chromium would mute it and AVideo would then open
// its "Your Media is Muted" dialog over the page.
const launchArgs = ['--disable-dev-shm-usage', '--autoplay-policy=no-user-gesture-required'];
if (process.env.HOST_RULES) launchArgs.push(`--host-resolver-rules=${process.env.HOST_RULES}`);
const browser = await chromium.launch({ args: launchArgs });
fs.mkdirSync(OUT, { recursive: true });
const report = [];
try {
  for (const vp of VIEWPORTS) {
    const contexts = new Map();
    const contextFor = async (role) => {
      const key = role || 'anon';
      if (contexts.has(key)) return contexts.get(key);
      const context = await browser.newContext({
        viewport: { width: vp.width, height: vp.height }, userAgent: vp.ua, isMobile: vp.mobile, hasTouch: vp.mobile,
        deviceScaleFactor: 1, locale: 'en-US', timezoneId: 'Asia/Hong_Kong', reducedMotion: 'reduce',
      });
      // Same cookie as a visitor's "Don't show again" on the unmute dialog (view/js/script.js showUnmutePopup): no dialog in the pictures.
      await context.addCookies([{ name: 'donotShowUnmuteAgain', value: 'true', url: BASE }]);
      const page = await context.newPage();
      if (role) await login(page, role);
      const entry = { context, page };
      contexts.set(key, entry);
      return entry;
    };
    for (const shot of SHOTS) {
      if (ONLY.length && !ONLY.includes(shot.id)) continue;
      const file = path.join(OUT, `${vp.key}-${shot.id}.png`);
      let line = '';
      // Two attempts: a page that is still polling in the background (the home page's live iframe) can keep the browser's connections
      // busy, and the next navigation then waits for nothing. The second attempt starts on a fresh page; the sign-in lives in the context.
      for (let attempt = 1; attempt <= 2 && !line; attempt++) {
        try {
          const entry = await contextFor(shot.as);
          const page = entry.page;
          await page.goto('about:blank').catch(() => {});
          const resp = await page.goto(BASE + shot.path, { waitUntil: 'domcontentloaded', timeout: 45000 });
          await settle(page);
          // AVideo's socket inspector (an administrator-only debug widget) says "Socket Disconnected" when the stack runs without its
          // websocket server, as this development stack does; it is not part of the design and stays out of the pictures.
          await page.addStyleTag({ content: '#socket_info_container{display:none !important}' }).catch(() => {});
          if (!shot.keepBanner) {
            // The cookie banner is part of a first visit (kept on the first picture); it only hides the page bottom elsewhere.
            await page.addStyleTag({ content: '.cookiealert{display:none !important}' }).catch(() => {});
          }
          if (shot.still) await stillFrame(page);
          if (vp.mobile && !shot.sidebar) await closeMenu(page);
          const h = await capture(page, shot, vp, file);
          line = `${vp.key} ${shot.id} http=${resp ? resp.status() : '?'} ${vp.width}x${h} ${(fs.statSync(file).size / 1024).toFixed(0)} KB${attempt > 1 ? ' (second attempt)' : ''}`;
        } catch (e) {
          const entry = contexts.get(shot.as || 'anon');
          if (attempt === 2 || !entry) {
            line = `${vp.key} ${shot.id} FAILED ${String(e.message || e).split('\n')[0]}`;
          } else {
            const fresh = await entry.context.newPage();
            await entry.page.close().catch(() => {});
            entry.page = fresh;
          }
        }
      }
      report.push(line);
    }
    for (const { context } of contexts.values()) await context.close();
  }
} finally {
  await browser.close();
}
console.log(report.join('\n'));
if (report.some((l) => l.includes(' FAILED '))) process.exit(1);
