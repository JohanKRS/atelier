import { chromium } from '@playwright/test';
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdtempSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

// The Audio section in a browser: tabs on a computer and a drop-down on a phone, a sound imported from the computer, a
// song and a cloned voice made on the GPU, what goes to each model, and the sound editor saving a version. The GPU is the
// worker of colab/ with its test tones (ffmpeg), started as the notebook would start it. Runs on the instance
// tests/http_checks.py left (after tests/gpu-browser.mjs), with TEST_PASSWORD, served by several PHP processes.
const base = 'http://127.0.0.1:8099';
const shots = process.env.SCREENSHOTS || '';
const browser = await chromium.launch({ headless: true });
const context = await browser.newContext({ locale: 'pt-BR', viewport: { width: 1440, height: 900 }, deviceScaleFactor: shots ? 2 : 1 });
await context.route('**/index.php?action=models', route => route.continue({ postData: JSON.stringify({ refresh: false, force: false }) }));
const page = await context.newPage();
const errors = [];
page.on('pageerror', e => { errors.push(e.message); console.error('pageerror:', e.message); });
const shot = async (name, locator = page) => { if (shots) await locator.screenshot({ path: join(shots, `${name}.png`) }); };

/** A mono 16-bit WAV of a tone that swells and fades, so its waveform has a shape. */
function wav(seconds, frequency, rate = 22050) {
  const n = Math.floor(seconds * rate), buffer = Buffer.alloc(44 + n * 2);
  buffer.write('RIFF', 0); buffer.writeUInt32LE(36 + n * 2, 4); buffer.write('WAVE', 8); buffer.write('fmt ', 12); buffer.writeUInt32LE(16, 16); buffer.writeUInt16LE(1, 20);
  buffer.writeUInt16LE(1, 22); buffer.writeUInt32LE(rate, 24); buffer.writeUInt32LE(rate * 2, 28); buffer.writeUInt16LE(2, 32); buffer.writeUInt16LE(16, 34); buffer.write('data', 36);
  buffer.writeUInt32LE(n * 2, 40);
  for (let i = 0; i < n; i++) buffer.writeInt16LE(Math.round(Math.sin(2 * Math.PI * frequency * i / rate) * 12000 * (0.4 + 0.4 * Math.sin(i / rate * 3))), 44 + i * 2);
  return buffer;
}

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
const tracks = async () => (await page.evaluate(async () => (await (await fetch('index.php?action=audio-list')).json()).tracks));
// The Audio section as this run makes it: the tracks of earlier runs leave, and a new GPU token.
for (const track of await tracks()) { await call('trash', { id: track.id }); await call('purge', { id: track.id }); }
const { token } = await call('gpu-token', {});
await page.reload(); await page.locator('#application').waitFor();

// On a computer the sections are tabs; the Audio tab opens the section with its own address.
assert.ok(await page.locator('.section-switch').isVisible() && await page.locator('#section-select').isHidden(), 'tabs on a computer');
await page.locator('.section-switch button[data-section=audio]').click();
await page.locator('.audio-head h2').waitFor();
assert.equal(await page.locator('.audio-head h2').innerText(), 'Áudio');
assert.equal(await page.evaluate(() => document.body.dataset.section), 'audio');
assert.match(await page.locator('#audio-view').innerText(), /Ainda não há sons/);

// A sound from the computer becomes a track: the voice to clone and the sound to edit.
await page.locator('#audio-view input[type=file]').first().setInputFiles([{ name: 'Minha voz.wav', mimeType: 'audio/wav', buffer: wav(8, 220) }]);
await page.locator('.track-row').first().waitFor({ timeout: 30000 });
const imported = (await tracks())[0];
assert.equal(imported.title, 'Minha voz'); assert.ok(Math.abs(imported.duration - 8) < 0.1, 'the browser measured it');

// The worker, as the notebook runs it.
const work = mkdtempSync(join(tmpdir(), 'atelier-gpu-'));
const worker = spawn('python3', ['colab/atelier_worker.py', '--engine', 'fake', '--keep-runtime'], { cwd: process.cwd(), env: { ...process.env, ATELIER_URL: base, ATELIER_TOKEN: token, HOME: work }, stdio: ['ignore', 'pipe', 'pipe'] });
let log = ''; worker.stdout.on('data', d => { log += d; }); worker.stderr.on('data', d => { log += d; });
process.on('exit', () => { if (worker.exitCode === null) worker.kill(); });
await page.waitForFunction(() => /Ligada|Pronta/i.test(document.querySelector('.audio-home .gpu-line-text')?.textContent || ''), null, { timeout: 30000 });

// A song: the lyrics and the style in the composer, what goes to ACE-Step, and the track the GPU makes.
await page.locator('.audio-head .btn.primary').click();
const sheet = page.locator('.audio-sheet[open]');
await sheet.waitFor();
assert.equal(await sheet.locator('.audio-model select').inputValue(), 'ace-step-15');
assert.deepEqual(await sheet.locator('.audio-model select option').evaluateAll(o => o.map(x => x.value)), ['ace-step-15', 'yue2', 'minimax-music3', 'stable-audio-3']);
await sheet.getByPlaceholder('Título da música (opcional)').fill('Barquinho');
await sheet.getByPlaceholder(/^Gênero, clima/).fill('bossa nova, violão de nylon, voz suave');
await sheet.locator('textarea[maxlength="6000"]').fill('[Verse]\nUm barco de papel\nNa chuva da manhã\n\n[Chorus - powerful]\nVai, vai, barquinho');
await sheet.locator('.audio-preview-box button').click();
await sheet.locator('.audio-preview:not([hidden])').waitFor();
const sent = await sheet.locator('.audio-preview').innerText();
assert.match(sent, /^caption: bossa nova, violão de nylon, voz suave/); assert.match(sent, /lyrics:\n\[Verse\]\nUm barco de papel/);
await shot('audio-music', sheet);
await sheet.locator('button[type=submit]').click();
await page.locator('.audio-sheet[open]').waitFor({ state: 'detached', timeout: 5000 }).catch(() => {});
await page.locator('.track-row', { hasText: 'Barquinho' }).waitFor({ timeout: 60000 });
const song = (await tracks()).find(t => t.title === 'Barquinho');
assert.equal(song.mode, 'music'); assert.equal(song.engine, 'ace-step-15'); assert.equal(song.mime, 'audio/mpeg');

// A cloned voice: the recording, the consent, the text; the voice keeps who it clones.
await page.locator('.audio-head .btn.secondary').click();
await sheet.waitFor();
await sheet.locator('.audio-model select').selectOption('voxcpm2');
await sheet.locator('.field .segmented button', { hasText: 'Clonada' }).click();
await sheet.locator('.voice-ref select').selectOption(imported.id);
await sheet.locator('.voice-clone .consent input').check({ force: true });
await sheet.getByPlaceholder('O que a voz diz').fill('Bom dia. Hoje vamos falar de barcos de papel.');
await sheet.getByPlaceholder(/^Cansada, quase sussurrando/).fill('calm, warm');
await sheet.locator('.audio-preview-box button').click();
await page.waitForFunction(() => /^\(calm, warm\)Bom dia/.test(document.querySelector('.audio-sheet .audio-preview')?.textContent || ''));
await shot('audio-voice', sheet);
await sheet.locator('button[type=submit]').click();
await page.locator('.track-row', { hasText: 'Bom dia' }).waitFor({ timeout: 60000 });
const said = (await tracks()).find(t => t.mode === 'voice' && t.engine === 'voxcpm2');
await page.locator('.track-row', { hasText: 'Bom dia' }).locator('.track-main').click();
const trackSheet = page.locator('.track-sheet[open]');
await trackSheet.waitFor();
assert.match(await trackSheet.innerText(), /Voz clonada/);
await trackSheet.locator('.track-sent summary').click();
assert.match(await trackSheet.locator('.track-sent pre').innerText(), /^\(calm, warm\)Bom dia/);
await shot('audio-track', trackSheet);
await page.keyboard.press('Escape');
assert.ok(said, 'the voice is in the list');

// The sound editor: a stretch of the imported sound kept, saved as a new version of it.
await page.locator('.track-row', { hasText: 'Minha voz' }).locator('.track-main').click();
await trackSheet.waitFor();
await trackSheet.locator('.tool', { hasText: 'Editar o som' }).click();
await page.locator('.audio-editor[open] canvas.wave').waitFor({ timeout: 15000 });
const box = await page.locator('.audio-editor canvas.wave').boundingBox();
await page.mouse.move(box.x + box.width * 0.25, box.y + box.height / 2); await page.mouse.down();
await page.mouse.move(box.x + box.width * 0.75, box.y + box.height / 2, { steps: 8 }); await page.mouse.up();
await page.locator('.audio-editor button', { hasText: 'Manter só o trecho' }).click();
await shot('audio-editor', page.locator('.audio-editor'));
await page.locator('.audio-editor .btn.primary').click();
await page.locator('.track-sheet[open] .track-tree').waitFor({ timeout: 20000 });
const versions = (await tracks()).filter(t => t.root === imported.id);
assert.equal(versions.length, 2, 'the edit is a version of the sound');
const edit = versions.find(t => t.id !== imported.id);
assert.ok(Math.abs(edit.duration - 4) < 0.3, `the stretch kept lasts about half the sound (${edit.duration})`);
await page.keyboard.press('Escape');

// On a phone the sections are a drop-down.
await page.setViewportSize({ width: 390, height: 844 });
assert.ok(await page.locator('#section-select').isVisible() && await page.locator('.section-switch').isHidden(), 'a drop-down on a phone');
assert.equal(await page.locator('#section-select').inputValue(), 'audio');
await shot('audio-phone');
await page.locator('#section-select').selectOption('images');
await page.waitForFunction(() => document.body.dataset.section === 'images');
await page.locator('#section-select').selectOption('audio');
await page.waitForFunction(() => document.body.dataset.section === 'audio');

// Turning the GPU off, and what this run made leaves.
await call('gpu-stop', {});
const exit = await new Promise(resolve => { const timer = setTimeout(() => resolve(null), 30000); worker.on('exit', code => { clearTimeout(timer); resolve(code); }); });
assert.equal(exit, 0, 'the worker turned off: ' + log.slice(-600));
for (const track of await tracks()) { await call('trash', { id: track.id }); await call('purge', { id: track.id }); }
assert.deepEqual(errors, []);
await browser.close();
console.log('Audio browser checks passed.');
