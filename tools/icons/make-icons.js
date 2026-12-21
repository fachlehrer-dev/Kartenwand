// Erzeugt alle Icons aus dem Logo: zwei Karten mit gelber Pinnnadel auf grünem Grund.
// public/favicon.svg ist zugleich das Logo in Kopfzeile und Login (.logo in app.css).
// Aufruf im Projektordner: node tools/icons/make-icons.js   (braucht Playwright + Python mit Pillow)
const { chromium } = require('playwright');
const fs = require('fs');
const path = require('path');
const { execFileSync } = require('child_process');

const GREEN = '#2f6f5e';
const out = path.join(__dirname, '../../public');
const PIN = '#f2b84b';
const motif = `<rect x="4.5" y="9" width="11" height="10" rx="2" fill="#fff" fill-opacity=".55" transform="rotate(-10 10 14)"/>` +
              `<rect x="8.5" y="5" width="11" height="10" rx="2" fill="#fff"/>` +
              `<circle cx="14" cy="5.4" r="1.9" fill="${PIN}" stroke="${GREEN}" stroke-width=".7"/>`;
// rund (Favicon) bzw. randlos mit verkleinertem Motiv (Homescreen: das System rundet selbst ab)
const svgRound = `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><rect width="24" height="24" rx="6" fill="${GREEN}"/>${motif}</svg>`;
const svgFull = (scale) => `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><rect width="24" height="24" fill="${GREEN}"/>` +
  `<g transform="translate(12 12) scale(${scale}) translate(-12 -12)">${motif}</g></svg>`;

fs.writeFileSync(path.join(out, 'favicon.svg'), svgRound + '\n');

const pngs = [
  ['assets/icons/favicon-16.png', svgRound, 16], ['assets/icons/favicon-32.png', svgRound, 32],
  ['assets/icons/favicon-48.png', svgRound, 48],
  ['apple-touch-icon.png', svgFull(1.05), 180],          // iOS/iPadOS
  ['assets/icons/icon-192.png', svgRound, 192], ['assets/icons/icon-512.png', svgRound, 512],
  ['assets/icons/maskable-512.png', svgFull(0.85), 512],  // Android: Motiv in der sicheren Zone
];
(async () => {
  const br = await chromium.launch();
  const page = await br.newPage();
  for (const [file, svg, size] of pngs) {
    await page.setViewportSize({ width: size, height: size });
    await page.setContent(`<style>html,body{margin:0;background:transparent}svg{display:block;width:${size}px;height:${size}px}</style>${svg}`);
    await page.screenshot({ path: path.join(out, file), omitBackground: true });
  }
  await br.close();
  // favicon.ico (16/32/48) für ältere Browser und den automatischen Abruf von /favicon.ico
  execFileSync('python3', ['-c', `
from PIL import Image
ims = [Image.open('${out}/assets/icons/favicon-%d.png' % s) for s in (16, 32, 48)]
ims[2].save('${out}/favicon.ico', sizes=[(16,16),(32,32),(48,48)], append_images=ims[:2])`]);
  console.log('Icons erzeugt.');
})();
