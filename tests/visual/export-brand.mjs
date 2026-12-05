// Rasterise the MagicHand brand SVGs (docs/brand) into the PNG/ICO files AVideo and the MagicHand footer need.
//
// Not run directly: `bash deployment/scripts/build-brand-assets.sh` starts the official Playwright container, mounts
// docs/brand at /brand (read-only) and plugin/MagicBusiness/assets/brand at /out, and runs this file there. The result is
// committed, so this only has to run again when the artwork in docs/brand changes.
//
// Outputs (in OUT_DIR):
//   logo.png       transparent, compact lockup (icon + wordmark) for LIGHT backgrounds: AVideo's navbar, e-mails, error pages
//   logo-dark.png  the same for DARK backgrounds: the MagicHand footer
//   favicon.png    512x512, the app icon (AVideo derives the PWA icons 72..512 from it)
//   favicon.ico    16, 32 and 48 px images in one ICO file (PNG-compressed entries, supported by every current browser)
//
// Compact lockup: the artwork in docs/brand carries the tagline "MAGIC TUTORIALS" under the wordmark. At the height of
// AVideo's navbar (44 px) that line would be about 5 px high and unreadable, so the raster leaves it out and crops the canvas
// to what is drawn (icon and wordmark); the artwork itself is not edited. The raster is at 2x the artwork's scale so that
// it stays sharp on high-density screens when the navbar scales it down.
//
// The SVG text is live (font-family Poppins, then system fonts). Chromium needs Poppins 600/700 installed for the lettering to
// match the artwork: build-brand-assets.sh mounts the OFL font files at /fonts and in-container.sh installs them for this run
// only. The fonts are not part of the repository and are never sent to a visitor.
import { chromium } from 'playwright';
import fs from 'node:fs';
import path from 'node:path';

const SRC = process.env.BRAND_SRC || '/brand';
const OUT = process.env.OUT_DIR || '/out';

async function openSvg(browser, svgFile, width, height) {
  const svg = fs.readFileSync(path.join(SRC, svgFile), 'utf8');
  const page = await browser.newPage({ viewport: { width, height }, deviceScaleFactor: 1 });
  await page.setContent(
    `<!doctype html><meta charset="utf-8"><style>html,body{margin:0;padding:0;background:transparent}` +
    `svg{display:block}</style>${svg}`,
  );
  await page.evaluate(() => document.fonts.ready);
  return page;
}

async function rasterise(browser, svgFile, width, height) {
  const page = await openSvg(browser, svgFile, width, height);
  await page.evaluate(([w, h]) => {
    const svg = document.querySelector('svg');
    svg.setAttribute('width', String(w));
    svg.setAttribute('height', String(h));
  }, [width, height]);
  const png = await page.screenshot({ omitBackground: true, type: 'png', clip: { x: 0, y: 0, width, height } });
  await page.close();
  return png;
}

// Smallest rectangle (in pixels of the PNG) that holds every pixel that is not (almost) transparent.
async function inkBox(page, png) {
  return page.evaluate(async (url) => {
    const img = new Image();
    img.src = url;
    await img.decode();
    const c = document.createElement('canvas');
    c.width = img.width; c.height = img.height;
    const g = c.getContext('2d');
    g.drawImage(img, 0, 0);
    const d = g.getImageData(0, 0, c.width, c.height).data;
    let x0 = c.width, y0 = c.height, x1 = -1, y1 = -1;
    for (let y = 0; y < c.height; y++) {
      for (let x = 0; x < c.width; x++) {
        if (d[(y * c.width + x) * 4 + 3] > 10) {
          if (x < x0) x0 = x; if (x > x1) x1 = x; if (y < y0) y0 = y; if (y > y1) y1 = y;
        }
      }
    }
    return { x0, y0, x1, y1 };
  }, 'data:image/png;base64,' + png.toString('base64'));
}

// Icon + wordmark only, canvas cropped to what is drawn (plus a 2-unit margin): no empty band where the tagline was, so the lettering
// is as large as possible at the navbar's height.
async function compactLockup(browser, svgFile, scale) {
  const page = await openSvg(browser, svgFile, 1600, 600);
  const first = await page.evaluate((k) => {
    const svg = document.querySelector('svg');
    const texts = svg.querySelectorAll('text');
    if (texts.length < 2) throw new Error('expected the wordmark and the tagline as two <text> elements');
    texts[texts.length - 1].remove();
    const box = texts[0].getBBox();
    const units = Math.ceil(box.x + box.width + 5);
    svg.setAttribute('viewBox', `0 0 ${units} 130`);
    svg.setAttribute('width', String(units * k));
    svg.setAttribute('height', String(130 * k));
    return { width: units * k, height: 130 * k };
  }, scale);
  await page.setViewportSize(first);
  const wide = await page.screenshot({ omitBackground: true, type: 'png', clip: { x: 0, y: 0, width: first.width, height: first.height } });
  const ink = await inkBox(page, wide);
  const pad = 2;
  const size = await page.evaluate(([k, b, m]) => {
    const svg = document.querySelector('svg');
    const x = Math.max(0, Math.floor(b.x0 / k) - m), y = Math.max(0, Math.floor(b.y0 / k) - m);
    const w = Math.ceil((b.x1 + 1) / k) + m - x, h = Math.ceil((b.y1 + 1) / k) + m - y;
    svg.setAttribute('viewBox', `${x} ${y} ${w} ${h}`);
    svg.setAttribute('width', String(w * k));
    svg.setAttribute('height', String(h * k));
    return { width: w * k, height: h * k };
  }, [scale, ink, pad]);
  await page.setViewportSize(size);
  const png = await page.screenshot({ omitBackground: true, type: 'png', clip: { x: 0, y: 0, width: size.width, height: size.height } });
  await page.close();
  return { png, ...size };
}

// ICONDIR (6 bytes) + one ICONDIRENTRY (16 bytes) per image + the PNG data.
function packIco(images) {
  const head = Buffer.alloc(6);
  head.writeUInt16LE(0, 0); head.writeUInt16LE(1, 2); head.writeUInt16LE(images.length, 4);
  let offset = 6 + 16 * images.length;
  const entries = [];
  for (const { size, data } of images) {
    const e = Buffer.alloc(16);
    e.writeUInt8(size >= 256 ? 0 : size, 0); e.writeUInt8(size >= 256 ? 0 : size, 1);
    e.writeUInt16LE(1, 4); e.writeUInt16LE(32, 6);
    e.writeUInt32LE(data.length, 8); e.writeUInt32LE(offset, 12);
    offset += data.length;
    entries.push(e);
  }
  return Buffer.concat([head, ...entries, ...images.map((i) => i.data)]);
}

fs.mkdirSync(OUT, { recursive: true });
const browser = await chromium.launch({ args: ['--disable-dev-shm-usage'] });
try {
  const light = await compactLockup(browser, 'magichand-logo-light.svg', 2);
  fs.writeFileSync(path.join(OUT, 'logo.png'), light.png);
  console.log(`logo.png raster ${light.width}x${light.height}`);

  const dark = await compactLockup(browser, 'magichand-logo-dark.svg', 2);
  fs.writeFileSync(path.join(OUT, 'logo-dark.png'), dark.png);
  console.log(`logo-dark.png raster ${dark.width}x${dark.height}`);

  const favicon = await rasterise(browser, 'magichand-app-icon.svg', 512, 512);
  fs.writeFileSync(path.join(OUT, 'favicon.png'), favicon);

  const sizes = [16, 32, 48];
  const images = [];
  for (const size of sizes) images.push({ size, data: await rasterise(browser, 'magichand-app-icon.svg', size, size) });
  fs.writeFileSync(path.join(OUT, 'favicon.ico'), packIco(images));
} finally {
  await browser.close();
}
for (const f of ['logo.png', 'logo-dark.png', 'favicon.png', 'favicon.ico']) {
  console.log(`${f} ${(fs.statSync(path.join(OUT, f)).size / 1024).toFixed(1)} KB`);
}
