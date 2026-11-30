import { chromium } from '@playwright/test';
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdtempSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

// 3D models in a browser: "Make 3D" on a picture, the four models side by side, the request on the GPU, the model in the
// library's 3D filter, and the viewer (three.js for the GLB cube, Spark for the SPZ ball of the worker's test shapes):
// its first cover drawn by itself, a view saved as a picture with a transparent background, a quarter turn kept, a
// cover chosen, the way back from a saved view, and the tools on a phone. The GPU is the worker of colab/ with its test
// shapes, started as the notebook would start it. Runs on the instance tests/http_checks.py left, with TEST_PASSWORD.
const base = 'http://127.0.0.1:8099';
const shots = process.env.SCREENSHOTS || '';
const browser = await chromium.launch({ headless: true, args: ['--use-angle=swiftshader', '--enable-unsafe-swiftshader'] });
const context = await browser.newContext({ locale: 'pt-BR', viewport: { width: 1440, height: 900 }, deviceScaleFactor: shots ? 2 : 1 });
await context.route('**/index.php?action=models', route => route.continue({ postData: JSON.stringify({ refresh: false, force: false }) }));
const page = await context.newPage();
const errors = [];
page.on('pageerror', e => { errors.push(e.message); console.error('pageerror:', e.message); });
page.on('console', m => { if (m.type() === 'error') console.error('console:', m.text()); });
const shot = async (name, locator = page) => { if (shots) await locator.screenshot({ path: join(shots, `${name}.png`) }); };

await page.goto(base);
await page.locator('#auth-name').waitFor();
await page.locator('#auth-name').fill('dono');
await page.locator('#auth-password').fill(process.env.TEST_PASSWORD || 'new-test-password-long-enough');
await page.locator('#auth-submit').click();
await page.locator('#application').waitFor();
const call = (action, data) => page.evaluate(async ([action, data]) => {
  const state = await (await fetch('index.php?action=state')).json();
  const response = await fetch(`index.php?action=${action}`, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': state.csrf }, body: JSON.stringify(data) });
  return response.json();
}, [action, data]);
const get = query => page.evaluate(async query => (await fetch(`index.php?action=${query}`)).json(), query);
const jobOf = async id => (await get('jobs&scope=history')).jobs.find(j => j.id === id);
async function until(test, message, seconds = 60) {
  const end = Date.now() + seconds * 1000;
  for (;;) { const value = await test(); if (value) return value; if (Date.now() > end) throw new Error('timed out: ' + message); await page.waitForTimeout(400); }
}
/** The colour and opacity of a picture of the library at a point (0 to 1 across and down). */
const pixel = (url, x, y) => page.evaluate(async ([url, x, y]) => {
  const bitmap = await createImageBitmap(await (await fetch(url)).blob());
  const canvas = new OffscreenCanvas(bitmap.width, bitmap.height), g = canvas.getContext('2d');
  g.drawImage(bitmap, 0, 0);
  return [...g.getImageData(Math.floor(bitmap.width * x), Math.floor(bitmap.height * y), 1, 1).data];
}, [url, x, y]);
const near = (a, b, d = 12) => a.slice(0, 3).every((v, i) => Math.abs(v - b[i]) <= d);
const GRAY = [0x26, 0x28, 0x2c];

// A clean library for this run's 3D models, a new GPU token, and a picture of one object on a plain background.
for (const row of (await get('library&origin=3d')).items) { await call('trash', { id: row[0] }); await call('purge', { id: row[0] }); }
const { token } = await call('gpu-token', {});
const data = await page.evaluate(() => {
  const canvas = document.createElement('canvas'); canvas.width = 480; canvas.height = 640;
  const g = canvas.getContext('2d'); g.fillStyle = '#ececec'; g.fillRect(0, 0, 480, 640);
  g.fillStyle = '#c0392b'; g.beginPath(); g.ellipse(240, 330, 140, 230, 0, 0, Math.PI * 2); g.fill();
  return canvas.toDataURL('image/png');
});
const picture = (await call('import', { data })).image;
await call('metadata', { id: picture.id, title: 'Boneco vermelho', prompt: '' });
await page.reload(); await page.locator('#application').waitFor();

const work = mkdtempSync(join(tmpdir(), 'atelier-gpu-'));
const worker = spawn('python3', ['colab/atelier_worker.py', '--engine', 'fake', '--keep-runtime'], { cwd: process.cwd(), env: { ...process.env, ATELIER_URL: base, ATELIER_TOKEN: token, HOME: work }, stdio: ['ignore', 'pipe', 'pipe'] });
let log = ''; worker.stdout.on('data', d => { log += d; }); worker.stderr.on('data', d => { log += d; });
process.on('exit', () => { if (worker.exitCode === null) worker.kill(); });
await until(async () => (await get('gpu')).worker?.phase === 'ready', 'the worker to be ready', 30);

// "Make 3D" on the picture: the four models, the chosen one's card, Pixal3D's extra views.
await page.locator(`.tile[data-id="${picture.id}"] .tile-open`).click();
await page.locator('#viewer[open]').waitFor();
await page.locator('#model3d-open').click();
const sheet = page.locator('.model3d-sheet[open]');
await sheet.waitFor();
assert.deepEqual(await sheet.locator('.model3d-engine strong').allInnerTexts(), ['Pixal3D', 'TRELLIS.2 (4B)', 'Idol', 'TripoSplat']);
assert.equal(await sheet.locator('.model3d-engine[aria-checked=true] strong').innerText(), 'Pixal3D');
assert.match(await sheet.locator('.engine-card').innerText(), /Malha \(GLB com texturas PBR\).*A100 ou maior.*MIT/s);
assert.ok(await sheet.locator('.model3d-views').isVisible(), 'Pixal3D takes extra views');
assert.match(await sheet.locator('.composer-gpu').innerText(), /Pronta|Ligada|CPU/);
await sheet.locator('.model3d-engine', { hasText: 'Idol' }).click();
assert.ok(await sheet.locator('.model3d-views').isHidden(), 'Idol takes a single picture');
assert.match(await sheet.locator('.engine-card').innerText(), /Gaussian splat \(SPZ\).*T4 ou maior.*Apache 2\.0/s);
assert.deepEqual(await sheet.locator('select option').allInnerTexts(), ['Padrão', 'Densa']);
await sheet.locator('.model3d-engine', { hasText: 'Pixal3D' }).click();
assert.deepEqual(await sheet.locator('select option').allInnerTexts(), ['Padrão', 'Máxima']);
await shot('model3d-composer', sheet);
await sheet.locator('button[type=submit]').click();
await sheet.waitFor({ state: 'hidden' });
await page.keyboard.press('Escape');
const made3d = engine => until(async () => (await get('jobs&scope=history')).jobs.find(j => j.kind === '3d' && j.status === 'completed' && j.options.engine === engine && j.parent_ids[0] === picture.id), `the ${engine} model to be made`);
const meshJob = await made3d('pixal3d');
assert.equal(meshJob.label, 'Boneco vermelho em 3D (Pixal3D)', 'the request is named after the picture');
const meshId = meshJob.image_ids[0];

// The library's 3D filter, and the viewer: the cube drawn on the gray, and its first cover drawn by the viewer.
await page.locator('[data-origin="3d"]').click();
await page.locator(`.tile[data-id="${meshId}"]`).waitFor({ timeout: 20000 });
assert.equal(await page.locator('.tile.model3d .tile-badge').first().innerText(), '3D');
await page.locator(`.tile[data-id="${meshId}"] .tile-open`).click();
const viewer = page.locator('.model3d-viewer[open]');
await viewer.waitFor();
await viewer.locator('.model3d-status').waitFor({ state: 'hidden', timeout: 30000 });
assert.equal(new URL(page.url()).hash, `#v/${meshId}`);
assert.match(await viewer.locator('.model3d-title').innerText(), /Boneco vermelho/);
assert.match(await viewer.locator('.model3d-meta').innerText(), /Pixal3D · GLB · .* · 12 faces/);
const covered = await until(async () => (await get(`model3d-detail&id=${meshId}`)).model.poster === 'view', 'the viewer to draw the first cover', 20);
assert.ok(covered);
const center = await pixel(`index.php?action=image&id=${meshId}&v=1`, 0.5, 0.5), corner = await pixel(`index.php?action=image&id=${meshId}&v=1`, 0.03, 0.03);
assert.ok(near(corner, GRAY), `the cover has the viewer's gray around (${corner})`);
assert.ok(!near(center, GRAY, 20), `and the model in the middle (${center})`);
await shot('model3d-viewer');

// A view saved as a picture with a transparent background, a quarter turn that is kept, the details.
await viewer.locator('.model3d-tools button', { hasText: 'Salvar vista' }).click();
await page.locator('#toast', { hasText: 'A vista está na biblioteca.' }).waitFor();
const views = (await get(`model3d-detail&id=${meshId}`)).views;
assert.equal(views.length, 1, 'the model lists the saved view');
const viewUrl = `index.php?action=image&id=${views[0].id}`;
assert.equal((await pixel(viewUrl, 0.02, 0.02))[3], 0, 'the view has a transparent background');
assert.equal((await pixel(viewUrl, 0.5, 0.5))[3], 255, 'and the model is opaque');
await viewer.locator('.model3d-tools button', { hasText: 'Endireitar' }).click();
await until(async () => (await get(`model3d-detail&id=${meshId}`)).model.tilt === 90, 'the quarter turn to be kept', 10);
await viewer.locator('.model3d-tools button', { hasText: 'Detalhes' }).click();
assert.match(await viewer.locator('.model3d-details').innerText(), /Faces\s*12[\s\S]*Feito a partir de[\s\S]*Vistas salvas/);
await shot('model3d-details');

// From the saved view back to the model, then Back closes it.
await viewer.locator('.model3d-details .model3d-thumb').last().click();
await page.locator('#viewer[open]').waitFor();
await page.locator('#open-model').waitFor();
assert.match(await page.locator('#info-prompt').innerText(), /Uma vista salva de um modelo 3D/);
await page.locator('#open-model').click();
await viewer.waitFor();
await viewer.locator('.model3d-status').waitFor({ state: 'hidden', timeout: 30000 });
assert.ok(await page.locator('#viewer').evaluate(d => !d.open), 'the image viewer gave the 3D viewer its place');
await page.goBack();
await viewer.waitFor({ state: 'hidden' });
assert.equal(new URL(page.url()).hash, '');

// A splat: "Make again" with Idol, drawn by Spark, and a cover chosen in the viewer.
await page.locator(`.tile[data-id="${meshId}"] .tile-open`).click();
await viewer.waitFor();
await viewer.locator('.model3d-tools button', { hasText: 'Fazer de novo' }).click();
await sheet.waitFor();
await sheet.locator('.model3d-engine', { hasText: 'Idol' }).click();
await sheet.locator('button[type=submit]').click();
await sheet.waitFor({ state: 'hidden' });
await page.keyboard.press('Escape');
await viewer.waitFor({ state: 'hidden' });
const splatJob = await made3d('idol');
const splatId = splatJob.image_ids[0];
await page.locator(`.tile[data-id="${splatId}"]`).waitFor({ timeout: 20000 });
await page.locator(`.tile[data-id="${splatId}"] .tile-open`).click();
await viewer.waitFor();
await viewer.locator('.model3d-status').waitFor({ state: 'hidden', timeout: 60000 });
assert.match(await viewer.locator('.model3d-meta').innerText(), /Idol · SPZ · .* · 1\.024 gaussianas/);
await page.waitForTimeout(1500);
await viewer.locator('.model3d-tools button', { hasText: 'Usar como capa' }).click();
await until(async () => (await get(`model3d-detail&id=${splatId}`)).model.poster === 'view', 'the chosen cover', 15);
const splatCenter = await pixel(`index.php?action=image&id=${splatId}&v=2`, 0.5, 0.5);
assert.ok(!near(splatCenter, GRAY, 20), `Spark drew the splat (${splatCenter})`);
await shot('model3d-splat');

// On a phone the tools show their icons only, and the details come up from below.
await page.setViewportSize({ width: 390, height: 844 });
assert.ok(await viewer.locator('.model3d-tools .chip span').first().isHidden(), 'only icons on a phone');
assert.equal(await viewer.locator('.model3d-tools .chip').first().getAttribute('aria-label'), 'Vista de frente');
await shot('model3d-phone');
await page.keyboard.press('Escape');
await page.setViewportSize({ width: 1440, height: 900 });

// Turning the GPU off, and what this run made leaves.
await call('gpu-stop', {});
const exit = await new Promise(resolve => { const timer = setTimeout(() => resolve(null), 30000); worker.on('exit', code => { clearTimeout(timer); resolve(code); }); });
assert.equal(exit, 0, 'the worker turned off: ' + log.slice(-600));
for (const id of [meshId, splatId, views[0].id, picture.id]) { await call('trash', { id }); await call('purge', { id }); }
for (const job of (await get('jobs&scope=history')).jobs.filter(j => j.kind === '3d' && j.status !== 'completed')) await call('dismiss', { id: job.id });
assert.deepEqual(errors, []);
await browser.close();
console.log('3D browser checks passed.');
