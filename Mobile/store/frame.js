// Puts a caption above each raw screen, at the sizes Play Console accepts.
// Run from Mobile/:  node store/frame.js
const fs = require('fs');
const path = require('path');
const sharp = require('../../frontend/node_modules/sharp');

const captions = {
  '1-dashboard': 'Your sales day at a glance',
  '2-invoices': 'Bill customers on the route',
  '3-products': 'Know the stock you carry',
  '4-customers': 'Every customer, by route',
  '5-collections': 'Record collections on the spot',
  '6-daily-summary': 'Daily sales and cash summary',
};
const sizes = { phone: [1080, 1920], tablet7: [1200, 1920], tablet10: [1600, 2560] };

async function main() {
  for (const [device, [w, h]] of Object.entries(sizes)) {
    const dir = path.join(__dirname, 'out', 'screenshots', device);
    fs.mkdirSync(dir, { recursive: true });
    for (const [name, caption] of Object.entries(captions)) {
      const top = Math.round(h * 0.14);
      const sh = h - top - Math.round(h * 0.03);
      const sw = Math.round((sh * w) / h);
      const x = Math.round((w - sw) / 2);
      const radius = Math.round(w * 0.04);
      const mask = Buffer.from(`<svg width="${sw}" height="${sh}"><rect width="${sw}" height="${sh}" rx="${radius}"/></svg>`);
      const screen = await sharp(path.join(__dirname, 'out', 'raw', `${device}-${name}.png`))
        .resize(sw, sh).composite([{ input: mask, blend: 'dest-in' }]).png().toBuffer();
      const back = Buffer.from(`<svg xmlns="http://www.w3.org/2000/svg" width="${w}" height="${h}">
        <defs><linearGradient id="b" x1="0" y1="0" x2="0" y2="1">
          <stop offset="0" stop-color="#1E3F9E"/><stop offset="1" stop-color="#0E1426"/>
        </linearGradient></defs>
        <rect width="${w}" height="${h}" fill="url(#b)"/>
        <text x="${w / 2}" y="${top * 0.6}" text-anchor="middle" font-family="Segoe UI" font-weight="700"
          font-size="${Math.round(w * 0.052)}" fill="#fff">${caption}</text>
      </svg>`);
      // Play rejects screenshots with transparency.
      const framed = await sharp(back).composite([{ input: screen, left: x, top }]).png().toBuffer();
      await sharp(framed).flatten().removeAlpha().png().toFile(path.join(dir, `${name}.png`));
    }
  }
}

main().catch((e) => { console.error(e); process.exit(1); });
