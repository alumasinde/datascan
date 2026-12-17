// Copies the browser builds of the front-end libraries into public/assets/vendor,
// so the site serves them itself (no CDN at runtime). Run with: npm run vendor
import { copyFileSync, mkdirSync } from 'node:fs';
import { dirname } from 'node:path';

const files = {
  'node_modules/htmx.org/dist/htmx.min.js': 'public/assets/vendor/htmx.min.js',
  'node_modules/chart.js/dist/chart.umd.min.js': 'public/assets/vendor/chart.umd.min.js',
  'node_modules/leaflet/dist/leaflet.js': 'public/assets/vendor/leaflet/leaflet.js',
  'node_modules/leaflet/dist/leaflet.css': 'public/assets/vendor/leaflet/leaflet.css',
  'node_modules/html-to-image/dist/html-to-image.js': 'public/assets/vendor/html-to-image.js',
};
for (const [from, to] of Object.entries(files)) {
  mkdirSync(dirname(to), { recursive: true });
  copyFileSync(from, to);
  console.log(`${from} -> ${to}`);
}
