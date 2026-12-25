// Draws the logo, Play Store graphics and Android launcher icons.
// Run from Mobile/:  node store/generate.js   (uses sharp from ../frontend/node_modules)
const fs = require('fs');
const path = require('path');
const sharp = require('../../frontend/node_modules/sharp');

const out = path.join(__dirname, 'out');
const res = path.join(__dirname, '..', 'android', 'app', 'src', 'main', 'res');
fs.mkdirSync(out, { recursive: true });

// Delivery truck in a 100 x 70 box. Window and wheel gaps are real holes (a mask), so the
// background shows through whatever its colour.
const truck = (fill) => `
  <mask id="m" maskUnits="userSpaceOnUse" x="-10" y="-10" width="130" height="100">
    <rect x="-10" y="-10" width="130" height="100" fill="#fff"/>
    <path fill="#000" d="M75 25h7.500l8.500 11.500H75z"/>
    <circle cx="22" cy="56" r="13" fill="#000"/><circle cx="80" cy="56" r="13" fill="#000"/>
  </mask>
  <g mask="url(#m)" fill="${fill}">
    <path d="M8 4h50a7 7 0 0 1 7 7v45H8a7 7 0 0 1-7-7V11a7 7 0 0 1 7-7z"/>
    <path d="M69 18h13a7 7 0 0 1 5.600 2.800l10 13.300A7 7 0 0 1 99 38.300V49a7 7 0 0 1-7 7H69z"/>
  </g>
  <g fill="none" stroke="${fill}" stroke-width="5.500">
    <circle cx="22" cy="56" r="6.250"/><circle cx="80" cy="56" r="6.250"/>
  </g>`;

// The truck with its route line underneath, centred on (cx, cy), `w` wide.
const mark = (cx, cy, w, fill = '#fff') => `
  <g transform="translate(${cx - w / 2} ${cy - w * 0.43}) scale(${w / 100})">
    ${truck(fill)}
    <path d="M6 82C28 74 46 90 68 82S88 78 94 80" fill="none" stroke="${fill}" stroke-width="4.500"
      stroke-linecap="round" stroke-dasharray="0.100 10" opacity="0.800"/>
  </g>`;

const gradient = `<linearGradient id="g" x1="0" y1="0" x2="1" y2="1">
  <stop offset="0" stop-color="#4B7BFF"/><stop offset="0.500" stop-color="#2F5BD3"/><stop offset="1" stop-color="#1E3F9E"/>
</linearGradient>`;

const svg = (w, h, body) =>
  Buffer.from(`<svg xmlns="http://www.w3.org/2000/svg" width="${w}" height="${h}" viewBox="0 0 ${w} ${h}"><defs>${gradient}</defs>${body}</svg>`);

const png = (buf, file) => sharp(buf).png().toFile(file);

async function main() {
  // Play store icon: full square, Play rounds the corners itself.
  const icon = svg(512, 512, `<rect width="512" height="512" fill="url(#g)"/>${mark(256, 256, 330)}`);
  await png(icon, path.join(out, 'play-icon-512.png'));
  fs.writeFileSync(path.join(out, 'logo.svg'), svg(512, 512, `<rect width="512" height="512" rx="150" fill="url(#g)"/>${mark(256, 256, 330)}`));
  await png(svg(1024, 1024, `<rect width="1024" height="1024" rx="300" fill="url(#g)"/>${mark(512, 512, 660)}`), path.join(out, 'logo-1024.png'));

  // Feature graphic 1024 x 500, no transparency.
  const dots = [70, 420, 455].map((y, i) =>
    `<path d="M-10 ${y}C250 ${y - 60 + i * 30} 600 ${y + 60} 1040 ${y - 30}" fill="none" stroke="#fff" stroke-opacity="0.100" stroke-width="4" stroke-linecap="round" stroke-dasharray="0.100 16"/>`).join('');
  const feature = svg(1024, 500, `
    <rect width="1024" height="500" fill="#141B2E"/>
    <radialGradient id="glow"><stop offset="0" stop-color="#2F5BD3" stop-opacity="0.550"/><stop offset="1" stop-color="#2F5BD3" stop-opacity="0"/></radialGradient>
    <circle cx="900" cy="20" r="420" fill="url(#glow)"/>${dots}
    <rect x="84" y="140" width="220" height="220" rx="64" fill="url(#g)"/>${mark(194, 250, 142)}
    <g font-family="Segoe UI" fill="#fff">
      <text x="346" y="238" font-size="72" font-weight="800" letter-spacing="-1">Rasamuthu ERP</text>
      <text x="350" y="290" font-size="30" fill="#AFC0F0">Sales, stock and collections on the route</text>
    </g>`);
  await sharp(feature).flatten().png().toFile(path.join(out, 'feature-graphic-1024x500.png'));

  // Launcher icons: legacy square plus the adaptive layers (Android 8+).
  for (const [dpi, scale] of Object.entries({ mdpi: 1, hdpi: 1.5, xhdpi: 2, xxhdpi: 3, xxxhdpi: 4 })) {
    const dir = path.join(res, `mipmap-${dpi}`);
    const s = 48 * scale;
    await png(svg(s, s, `<rect width="${s}" height="${s}" rx="${s * 0.22}" fill="url(#g)"/>${mark(s / 2, s / 2, s * 0.68)}`), path.join(dir, 'ic_launcher.png'));
    const a = 108 * scale;
    await png(svg(a, a, mark(a / 2, a / 2, a * 0.5)), path.join(dir, 'ic_launcher_foreground.png'));
    await png(svg(a, a, `<rect width="${a}" height="${a}" fill="url(#g)"/>`), path.join(dir, 'ic_launcher_background.png'));
    await png(svg(a, a, mark(a / 2, a / 2, a * 0.5, '#000')), path.join(dir, 'ic_launcher_monochrome.png'));
  }
  const anydpi = path.join(res, 'mipmap-anydpi-v26');
  fs.mkdirSync(anydpi, { recursive: true });
  fs.writeFileSync(path.join(anydpi, 'ic_launcher.xml'), `<?xml version="1.0" encoding="utf-8"?>
<adaptive-icon xmlns:android="http://schemas.android.com/apk/res/android">
    <background android:drawable="@mipmap/ic_launcher_background" />
    <foreground android:drawable="@mipmap/ic_launcher_foreground" />
    <monochrome android:drawable="@mipmap/ic_launcher_monochrome" />
</adaptive-icon>
`);
}

main().catch((e) => { console.error(e); process.exit(1); });
