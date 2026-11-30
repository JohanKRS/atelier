import { t, number } from './i18n.js';
import { videoPhase } from './gpu.js';
// The Audio section: voices and songs made on the account's GPU (Colab), with the models side by side, the lyrics and
// the style written once in a neutral form that the server puts in the form of each model (Music.php), a helper that
// writes or revises them (MusicPrompt.php), the versions of a track as a tree, music albums, covers and posters made by
// the image generator, and an editor that cuts, fades and changes the volume in the browser (the result is a version).

const ACTIVE = new Set(['queued', 'running', 'cancelling']);
// Whole seconds as a player shows them (3.6 s is 0:03).
const clock = seconds => { const s = Math.max(0, Math.floor((seconds || 0) + 0.02)); return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`; };
const audioUrl = (id, download = false) => `index.php?action=audio&id=${encodeURIComponent(id)}${download ? '&download=1' : ''}`;
const megabytes = bytes => bytes < 1048576 ? t('{n} KB', { n: number(Math.max(1, Math.round(bytes / 1024))) }) : t('{n} MB', { n: number(Math.round(bytes / 104857.6) / 10) });
/** The formats the server keeps as they come (Audio::type); anything else the browser can play becomes a WAV first. */
function knownType(head) {
  const b = new Uint8Array(head), s = String.fromCharCode(...b.slice(0, 12));
  return s.startsWith('ID3') || (b[0] === 0xFF && (b[1] & 0xE0) === 0xE0 && (b[1] & 0x06) !== 0) || (s.startsWith('RIFF') && s.slice(8, 12) === 'WAVE')
    || s.startsWith('fLaC') || s.startsWith('OggS') || (s.slice(4, 8) === 'ftyp' && ['M4A ', 'M4B ', 'mp42', 'isom', 'dash'].includes(s.slice(8, 12)))
    || (b[0] === 0x1A && b[1] === 0x45 && b[2] === 0xDF && b[3] === 0xA3);
}
/** An AudioBuffer as a 16-bit WAV file. */
export function encodeWav(buffer) {
  const channels = buffer.numberOfChannels, rate = buffer.sampleRate, frames = buffer.length, bytes = frames * channels * 2;
  const view = new DataView(new ArrayBuffer(44 + bytes));
  const text = (at, s) => { for (let i = 0; i < s.length; i++) view.setUint8(at + i, s.charCodeAt(i)); };
  text(0, 'RIFF'); view.setUint32(4, 36 + bytes, true); text(8, 'WAVE'); text(12, 'fmt '); view.setUint32(16, 16, true); view.setUint16(20, 1, true);
  view.setUint16(22, channels, true); view.setUint32(24, rate, true); view.setUint32(28, rate * channels * 2, true); view.setUint16(32, channels * 2, true);
  view.setUint16(34, 16, true); text(36, 'data'); view.setUint32(40, bytes, true);
  const data = Array.from({ length: channels }, (_, c) => buffer.getChannelData(c));
  let at = 44;
  for (let i = 0; i < frames; i++) for (let c = 0; c < channels; c++) { const v = Math.max(-1, Math.min(1, data[c][i])); view.setInt16(at, v < 0 ? v * 0x8000 : v * 0x7FFF, true); at += 2; }
  return new Blob([view], { type: 'audio/wav' });
}
/**
 * The editor's changes on a sound: keep or remove a stretch (from start to end, in seconds), fade in and out, then the
 * volume (dB) or a normalization to just under full scale. Short ramps where a stretch was cut out avoid a click.
 * Works on plain channel arrays, so it can be tested without a browser: { rate, channels: Float32Array[] }.
 */
export function editSound(sound, { cut = 'none', start = 0, end = 0, fadeIn = 0, fadeOut = 0, gain = 0, normalize = false }) {
  const { rate, channels } = sound, length = channels[0].length, at = s => Math.max(0, Math.min(length, Math.round(s * rate)));
  const a = at(Math.min(start, end)), b = at(Math.max(start, end));
  const parts = cut === 'keep' && b > a ? [[a, b]] : cut === 'remove' && b > a ? [[0, a], [b, length]].filter(([x, y]) => y > x) : [[0, length]];
  const total = parts.reduce((n, [x, y]) => n + y - x, 0);
  const out = channels.map(() => new Float32Array(total));
  const joints = [];
  let offset = 0;
  for (const [x, y] of parts) { channels.forEach((data, c) => out[c].set(data.subarray(x, y), offset)); offset += y - x; joints.push(offset); }
  joints.pop();
  const ramp = (from, count, up) => { for (const data of out) for (let i = 0; i < count && from + i < total; i++) { const k = (i + 1) / count; data[from + i] *= up ? k : 1 - k + 1 / count; } };
  const short = Math.round(rate * 0.006);
  for (const j of joints) { ramp(Math.max(0, j - short), Math.min(short, j), false); ramp(j, short, true); }
  if (fadeIn > 0) ramp(0, Math.min(total, Math.round(fadeIn * rate)), true);
  if (fadeOut > 0) { const n = Math.min(total, Math.round(fadeOut * rate)); for (const data of out) for (let i = 0; i < n; i++) data[total - n + i] *= (n - i - 1) / n; }
  let scale = 10 ** (gain / 20);
  if (normalize) { let peak = 0; for (const data of out) for (let i = 0; i < total; i++) { const v = Math.abs(data[i]); if (v > peak) peak = v; } scale = peak > 0 ? 0.977 / peak : 1; }
  if (scale !== 1) for (const data of out) for (let i = 0; i < total; i++) data[i] *= scale;
  return { rate, channels: out };
}

export function createAudio(ctx) {
  const { api, h, icon, toast, confirmAction, newId, $, imageUrl, plural, dateTime, askName, gpu } = ctx;
  const ui = { tracks: [], albums: [], models: null, trash: false, filter: 'all', album: null, loaded: false, loading: null, playing: null, detail: null, shown: false };
  const view = $('#audio-view');
  const engines = () => ui.models?.engines || {};
  const engine = id => engines()[id] || null;
  // edit: cuts, fades and volume made by the GPU's ffmpeg (asked over MCP).
  const engineLabel = id => id === 'edit' ? t('Sound editor') : engine(id)?.label || id || '';
  const audioJobs = () => ctx.jobs().filter(j => j.kind === 'audio' && !j.dismissed && j.status !== 'completed');
  const coverJobs = () => ctx.jobs().filter(j => j.cover_for && ACTIVE.has(j.status));

  // Loading and the list -------------------------------------------------------------------------------------------------

  async function load() {
    if (ui.loading) return ui.loading;
    ui.loading = (async () => {
      try {
        const data = await api('audio-list', undefined, { trash: ui.trash ? '1' : '0' });
        Object.assign(ui, { tracks: data.tracks, albums: data.albums, models: data.models, loaded: true });
        if (ui.album) ui.album = ui.albums.find(a => a.id === ui.album.id) || null;
        render();
      } catch (e) { toast(e.message, { tone: 'error' }); }
    })();
    try { await ui.loading; } finally { ui.loading = null; }
  }
  /** Asks for the list of models alone, for a window opened before the section (from a link or the MCP). */
  const ready = () => ui.loaded ? Promise.resolve() : load();

  const head = h('div', { class: 'audio-head' });
  const gpuLine = h('button', { type: 'button', class: 'gpu-line', onclick: () => ctx.showSettings('gpu') }, h('span', { class: 'gpu-dot', 'aria-hidden': 'true' }), h('span', { class: 'gpu-line-text' }));
  const pending = h('div', { class: 'audio-pending', 'aria-live': 'polite' });
  const body = h('div', { class: 'audio-body' });
  const player = h('div', { class: 'audio-player', hidden: true });
  const element = h('audio', { controls: true, preload: 'metadata' });
  const fileInput = h('input', { type: 'file', accept: 'audio/*,.mp3,.wav,.flac,.ogg,.oga,.opus,.m4a,.aac,.webm', multiple: true, hidden: true, onchange: () => { const files = [...fileInput.files]; fileInput.value = ''; importFiles(files); } });
  const menu = h('div', { class: 'menu', popover: 'auto', role: 'menu' });
  view.append(h('section', { class: 'audio-home' }, head, gpuLine, pending, body), player, fileInput, menu);

  const FILTERS = () => [['all', t('All', { ctx: 'picker' })], ['voice', t('Voices')], ['music', t('Music')], ['albums', t('Albums')]];
  function renderHead() {
    const filters = h('div', { class: 'segmented small', role: 'group', 'aria-label': t('What to show') },
      ...FILTERS().map(([id, label]) => h('button', { type: 'button', 'aria-pressed': String(ui.filter === id && !ui.album), onclick: () => { ui.filter = id; ui.album = null; render(); } }, label)));
    head.replaceChildren(
      h('h2', {}, ui.trash ? t('Audio trash') : t('Audio')),
      ui.trash ? h('button', { type: 'button', class: 'btn ghost small', onclick: () => { ui.trash = false; load(); } }, icon('back'), t('Back')) : filters,
      h('span', { class: 'grow' }),
      ui.trash ? '' : h('button', { type: 'button', class: 'icon-btn', title: t('Trash'), 'aria-label': t('Trash'), onclick: () => { ui.trash = true; ui.album = null; load(); } }, icon('trash')),
      ui.trash ? '' : h('button', { type: 'button', class: 'btn ghost small', title: t('A sound from the computer: a voice to clone, a song to remix or edit'), onclick: () => fileInput.click() }, icon('upload'), h('span', {}, t('Import'))),
      ui.trash ? '' : h('button', { type: 'button', class: 'btn secondary small', onclick: () => openComposer({ mode: 'voice' }) }, icon('mic'), h('span', {}, t('New voice'))),
      ui.trash ? '' : h('button', { type: 'button', class: 'btn primary small', onclick: () => openComposer({ mode: 'music' }) }, icon('music'), h('span', {}, t('New music'))));
  }
  function renderGpu() {
    const s = gpu.summary();
    gpuLine.classList.toggle('on', !!s.on);
    gpuLine.querySelector('.gpu-line-text').textContent = s.text;
    gpuLine.hidden = ui.trash;
  }

  /** The requests on their way: what each does on the GPU, with the buttons to stop, see, make again or set aside. */
  function renderPending() {
    const list = audioJobs().sort((a, b) => b.created - a.created);
    const w = gpu.worker();
    pending.replaceChildren(...(ui.trash ? [] : list.map(job => {
      const active = ACTIVE.has(job.status), failed = !active;
      const o = job.options || {}, title = job.label || o.title || o.song?.title || (o.mode === 'voice' ? (o.text || '').slice(0, 80) : (o.song?.style || '').slice(0, 80)) || t('Sound');
      const line = active ? videoPhase(job, w) : job.status === 'cancelled' ? t('Cancelled') : job.error || t('It did not finish.');
      const actions = [];
      if (active && job.status !== 'cancelling') actions.push(h('button', { type: 'button', class: 'btn ghost small', onclick: () => cancel(job) }, t('Cancel')));
      if (failed) actions.push(h('button', { type: 'button', class: 'btn ghost small', onclick: () => again(job) }, icon('redo'), t('Make again')));
      actions.push(h('button', { type: 'button', class: 'btn ghost small', onclick: () => ctx.openJobDetails(job.id, job) }, t('Details')));
      if (failed) actions.push(h('button', { type: 'button', class: 'icon-btn small', title: t('Dismiss'), 'aria-label': t('Dismiss'), onclick: () => dismiss(job) }, icon('close')));
      return h('div', { class: `audio-job${failed ? ' failed' : ''}` },
        h('span', { class: 'audio-job-icon' }, active ? h('span', { class: 'spinner small', 'aria-hidden': 'true' }) : icon('alert')),
        h('div', { class: 'audio-job-main' }, h('strong', {}, title),
          h('span', { class: 'muted' }, [o.mode === 'voice' ? t('Voice') : t('Music'), engineLabel(o.engine), line].filter(Boolean).join(' · '))),
        h('div', { class: 'audio-job-actions' }, ...actions));
    })));
  }
  async function cancel(job) {
    if (job.status === 'running' && !await confirmAction({ title: t('Cancel the sound?'), message: t('The GPU stops making it.'), confirm: t('Cancel'), danger: true })) return;
    try { const { job: updated } = await api('cancel', { id: job.id }); ctx.trackJob(updated); } catch (e) { toast(e.message, { tone: 'error' }); }
  }
  async function again(job) {
    try { const { jobs } = await api('retry', { id: newId(), from: job.id }); ctx.forgetJob(job.id); jobs.forEach(ctx.trackJob); render(); toast(t('Sent to the GPU again.')); }
    catch (e) { toast(e.message, { tone: 'error' }); }
  }
  async function dismiss(job) {
    try { await api('dismiss', { id: job.id }); ctx.forgetJob(job.id); render(); } catch (e) { toast(e.message, { tone: 'error' }); }
  }

  const OPERATION = () => ({ speech: t('Voice'), music: t('Song'), version: t('New version'), remix: t('Remix'), restyle: t('New style'), edit: t('Edited'), import: t('From the computer') });
  function meta(track) {
    return [track.mode === 'voice' ? t('Voice') : track.mode === 'music' ? t('Music') : t('Sound'), track.engine ? engineLabel(track.engine) : OPERATION()[track.operation] || '',
      clock(track.duration), track.versions > 1 ? plural(track.versions, t('{n} version'), t('{n} versions')) : ''].filter(Boolean).join(' · ');
  }
  function trackRow(track, { grouped }) {
    const playing = ui.playing?.id === track.id && !element.paused;
    const making = coverJobs().some(j => j.cover_for?.track === track.id);
    return h('div', { class: `track-row${playing ? ' playing' : ''}`, 'data-id': track.id },
      h('button', { type: 'button', class: 'track-art', title: playing ? t('Pause') : t('Play'), 'aria-label': playing ? t('Pause') : t('Play'), onclick: () => play(track) },
        h('img', { alt: '', loading: 'lazy', src: `${imageUrl(track.id, true)}&v=${encodeURIComponent(track.cover_image || '')}` }), h('span', { class: 'track-play' }, icon(playing ? 'pause' : 'play'))),
      h('button', { type: 'button', class: 'track-main', onclick: () => openTrack(track.id) },
        h('strong', {}, track.title || t('Untitled')),
        h('span', { class: 'muted' }, grouped ? meta(track) : meta({ ...track, versions: 0 })),
        track.label && track.label !== track.title ? h('span', { class: 'track-label' }, track.label) : '',
        making ? h('span', { class: 'track-label' }, h('span', { class: 'spinner small', 'aria-hidden': 'true' }), t('Making the cover…')) : ''),
      ui.trash ? h('button', { type: 'button', class: 'btn ghost small', onclick: () => restore(track) }, t('Restore'))
        : h('button', { type: 'button', class: 'icon-btn small', 'aria-pressed': String(!!track.favorite), title: t('Favorite'), 'aria-label': t('Favorite'), onclick: () => favorite(track) }, icon('star')),
      h('button', { type: 'button', class: 'icon-btn small', title: t('More'), 'aria-label': t('More'), 'aria-haspopup': 'menu', onclick: e => trackMenu(track, e.currentTarget) }, icon('list')));
  }
  /** One row per song or voice: its newest version (the others are in its tree), unless an album lists its own. */
  function visibleTracks() {
    let list = ui.tracks;
    if (ui.album) return list.filter(tr => tr.albums.includes(ui.album.id));
    if (ui.filter === 'voice' || ui.filter === 'music') list = list.filter(tr => tr.mode === ui.filter);
    if (ui.trash) return list;
    const newest = new Map();
    for (const tr of list) { const seen = newest.get(tr.root); if (!seen || tr.created > seen.created) newest.set(tr.root, tr); }
    return [...newest.values()].sort((a, b) => b.created - a.created);
  }
  function renderBody() {
    if (!ui.loaded) { body.replaceChildren(h('p', { class: 'hint' }, t('Loading…'))); return; }
    if (ui.filter === 'albums' && !ui.album && !ui.trash) { body.replaceChildren(albumGrid()); return; }
    const list = visibleTracks();
    const top = ui.album ? albumHead(ui.album) : '';
    if (!list.length) {
      body.replaceChildren(top, h('div', { class: 'empty compact' }, icon(ui.album ? 'album' : 'music'),
        h('strong', {}, ui.trash ? t('The trash is empty') : ui.album ? t('No tracks in this album yet') : t('No sounds yet')),
        h('span', { class: 'hint' }, ui.trash ? '' : ui.album ? t('Add tracks from their menu, or make a song straight into the album.') : t('Make a voice or a song on your GPU, or import a sound from the computer.'))));
      return;
    }
    body.replaceChildren(top, h('div', { class: 'track-list' }, ...list.map(tr => trackRow(tr, { grouped: !ui.album && !ui.trash }))));
  }
  function render() {
    if (!ui.shown) return;
    renderHead(); renderGpu(); renderPending(); renderBody(); renderPlayer();
  }

  // Albums -------------------------------------------------------------------------------------------------------------

  function albumGrid() {
    const cards = ui.albums.map(a => h('button', { type: 'button', class: 'album-card', onclick: () => { ui.album = a; render(); } },
      a.cover ? h('img', { alt: '', loading: 'lazy', src: imageUrl(a.cover, true) }) : h('span', { class: 'album-card-blank' }, icon('music')),
      h('strong', {}, a.name), h('span', { class: 'muted' }, plural(a.count, t('{n} track'), t('{n} tracks')))));
    return h('div', { class: 'album-grid' }, ...cards,
      h('button', { type: 'button', class: 'album-card new', onclick: () => newAlbum() }, h('span', { class: 'album-card-blank' }, icon('plus')), h('strong', {}, t('New album'))));
  }
  async function newAlbum(add = null) {
    const name = await askName({ title: t('New music album'), confirm: t('Create'), label: t('Name of the album') });
    if (!name) return null;
    try {
      const { album } = await api('album-create', { name, kind: 'music', ...(add ? { ids: [add] } : {}) });
      await load(); toast(t('Album {album} created.', { album: album.name }));
      return album;
    } catch (e) { toast(e.message, { tone: 'error' }); return null; }
  }
  function albumHead(album) {
    const making = coverJobs().some(j => j.cover_for?.album === album.id);
    return h('div', { class: 'album-head' },
      h('button', { type: 'button', class: 'icon-btn', title: t('All albums'), 'aria-label': t('All albums'), onclick: () => { ui.album = null; ui.filter = 'albums'; render(); } }, icon('back')),
      album.cover ? h('img', { class: 'album-head-art', alt: '', src: imageUrl(album.cover, true) }) : h('span', { class: 'album-head-art blank' }, icon('music')),
      h('div', { class: 'album-head-main' }, h('h3', {}, album.name), h('span', { class: 'muted' }, plural(album.count, t('{n} track'), t('{n} tracks'))),
        making ? h('span', { class: 'track-label' }, h('span', { class: 'spinner small', 'aria-hidden': 'true' }), t('Making the cover…')) : ''),
      h('button', { type: 'button', class: 'btn ghost small', onclick: () => openComposer({ mode: 'music', album: album.id }) }, icon('plus'), t('New song here')),
      h('button', { type: 'button', class: 'icon-btn', title: t('More'), 'aria-label': t('More'), 'aria-haspopup': 'menu', onclick: e => albumMenu(album, e.currentTarget) }, icon('list')));
  }
  function albumMenu(album, button) {
    ctx.openMenu(menu, button, [
      ctx.menuTitle(t('Cover')),
      ctx.menuItem(t('Make a cover…'), { iconName: 'sparkle', onclick: () => openCover({ album }, 'cover') }),
      ctx.menuItem(t('Make a poster…'), { iconName: 'sparkle', onclick: () => openCover({ album }, 'poster') }),
      ctx.menuItem(t('Choose from the gallery…'), { iconName: 'gallery', onclick: () => chooseCover({ album }) }),
      ...(album.art ? [ctx.menuItem(t('Back to the newest track\'s cover'), { iconName: 'undo', onclick: () => setCover({ album }, null) })] : []),
      ctx.menuSeparator(),
      ctx.menuItem(t('Rename album…'), { iconName: 'pencil', onclick: async () => {
        const name = await askName({ title: t('Rename album'), value: album.name }); if (!name) return;
        try { await api('album-rename', { id: album.id, name }); await load(); } catch (e) { toast(e.message, { tone: 'error' }); }
      } }),
      ctx.menuItem(t('Delete album…'), { iconName: 'trash', danger: true, onclick: async () => {
        if (!await confirmAction({ title: t('Delete the album {album}?', { album: album.name }), message: t('Its tracks stay in the Audio section.'), confirm: t('Delete album'), danger: true })) return;
        try { await api('album-delete', { id: album.id }); ui.album = null; ui.filter = 'albums'; await load(); } catch (e) { toast(e.message, { tone: 'error' }); }
      } }),
    ]);
  }
  /** The albums a track is in, to add it or take it out. */
  function albumItems(track, after = () => load()) {
    return [ctx.menuTitle(t('Albums')),
      ...ui.albums.map(a => ctx.menuItem(a.name, { role: 'menuitemcheckbox', checked: track.albums.includes(a.id), onclick: async () => {
        const inside = track.albums.includes(a.id);
        try { await api('bulk', { op: inside ? 'album-remove' : 'album-add', ids: [track.id], album: a.id }); toast(inside ? t('Taken out of {album}.', { album: a.name }) : t('Added to {album}.', { album: a.name })); await after(); }
        catch (e) { toast(e.message, { tone: 'error' }); }
      } })),
      ctx.menuItem(t('New album…'), { iconName: 'plus', onclick: async () => { if (await newAlbum(track.id)) after(); } })];
  }

  // Playing ------------------------------------------------------------------------------------------------------------

  function play(track) {
    if (ui.playing?.id === track.id) { if (element.paused) element.play().catch(() => {}); else element.pause(); return; }
    ui.playing = track; element.src = audioUrl(track.id); element.play().catch(() => {});
    renderPlayer();
  }
  function renderPlayer() {
    const tr = ui.playing;
    player.hidden = !tr || !ui.shown;
    if (!tr) return;
    player.replaceChildren(h('img', { alt: '', src: imageUrl(tr.id, true) }), h('button', { type: 'button', class: 'audio-player-title', onclick: () => openTrack(tr.id) }, h('strong', {}, tr.title || t('Untitled')), h('span', { class: 'muted' }, meta({ ...tr, versions: 0 }))),
      element, h('button', { type: 'button', class: 'icon-btn small', title: t('Close'), 'aria-label': t('Close'), onclick: () => { element.pause(); element.removeAttribute('src'); element.load(); ui.playing = null; renderPlayer(); renderBody(); } }, icon('close')));
  }
  for (const event of ['play', 'pause', 'ended']) element.addEventListener(event, () => { for (const row of body.querySelectorAll('.track-row')) { const on = row.dataset.id === ui.playing?.id && !element.paused; row.classList.toggle('playing', on); const b = row.querySelector('.track-art'); b.querySelector('.track-play').replaceChildren(icon(on ? 'pause' : 'play')); b.title = on ? t('Pause') : t('Play'); b.setAttribute('aria-label', b.title); } });

  // A track's menu and actions -------------------------------------------------------------------------------------------

  function trackMenu(track, button, { inDialog = false } = {}) {
    const m = inDialog ? trackDialog.menu : menu;
    const items = ui.trash || track.deleted ? [
      ctx.menuItem(t('Restore'), { iconName: 'undo', onclick: () => restore(track) }),
      ctx.menuItem(t('Delete forever…'), { iconName: 'trash', danger: true, onclick: () => purge(track) })] : [
      ...(inDialog ? [] : [ctx.menuItem(t('Open'), { iconName: 'eye', onclick: () => openTrack(track.id) })]),
      ...reuseItems(track),
      ctx.menuItem(t('Edit the sound…'), { iconName: 'crop', onclick: () => openEditor(track) }),
      ctx.menuSeparator(),
      ctx.menuTitle(t('Cover')),
      ctx.menuItem(t('Make a cover…'), { iconName: 'sparkle', onclick: () => openCover({ track }, 'cover') }),
      ctx.menuItem(t('Make a poster…'), { iconName: 'sparkle', onclick: () => openCover({ track }, 'poster') }),
      ctx.menuItem(t('Choose from the gallery…'), { iconName: 'gallery', onclick: () => chooseCover({ track }) }),
      ...(track.cover_image ? [ctx.menuItem(t('Remove the cover'), { iconName: 'close', onclick: () => setCover({ track }, null) })] : []),
      ctx.menuSeparator(),
      ...albumItems(track, async () => { await load(); if (inDialog) openTrack(track.id); }),
      ctx.menuSeparator(),
      ctx.menuItem(t('Download'), { iconName: 'download', onclick: () => { location.href = audioUrl(track.id, true); } }),
      ctx.menuItem(t('Rename…'), { iconName: 'pencil', onclick: () => rename(track) }),
      ctx.menuItem(t('Move to the trash'), { iconName: 'trash', danger: true, onclick: () => trash(track) })];
    ctx.openMenu(m, button, items);
  }
  /** Making something from a track: a new version with the lyrics or text changed, the lyrics in another song, a remix. */
  function reuseItems(track) {
    const items = [];
    const made = track.mode === 'voice' || track.mode === 'music';
    if (made) items.push(ctx.menuItem(t('New version…'), { iconName: 'redo', onclick: () => fromTrack(track, 'version') }));
    if (track.mode === 'music') items.push(ctx.menuItem(t('Use these lyrics in a new song…'), { iconName: 'copy', onclick: () => fromTrack(track, 'reuse') }));
    if (track.mode === 'voice') items.push(ctx.menuItem(t('Use this text again…'), { iconName: 'copy', onclick: () => fromTrack(track, 'reuse') }));
    items.push(ctx.menuItem(t('Clone this voice…'), { iconName: 'user', onclick: () => fromTrack(track, 'clone') }));
    items.push(ctx.menuItem(t('Remix…'), { iconName: 'variations', onclick: () => fromTrack(track, 'remix') }));
    items.push(ctx.menuItem(t('Sing its melody in another style…'), { iconName: 'music', onclick: () => fromTrack(track, 'restyle') }));
    return items;
  }
  async function favorite(track) {
    try { await api('favorite', { id: track.id }); track.favorite = !track.favorite; renderBody(); if (ui.detail?.track.id === track.id) openTrack(track.id); }
    catch (e) { toast(e.message, { tone: 'error' }); }
  }
  async function trash(track) {
    try {
      await api('trash', { id: track.id });
      if (ui.playing?.id === track.id) { element.pause(); ui.playing = null; }
      if (trackDialog.el.open) trackDialog.el.close();
      await load();
      toast(t('Moved to the trash.'), { action: { label: t('Undo'), run: () => restore(track) } });
    } catch (e) { toast(e.message, { tone: 'error' }); }
  }
  async function restore(track) { try { await api('restore', { id: track.id }); await load(); toast(t('Restored.')); } catch (e) { toast(e.message, { tone: 'error' }); } }
  async function purge(track) {
    if (!await confirmAction({ title: t('Delete forever?'), message: t('The sound and its cover are deleted for good. This cannot be undone.'), confirm: t('Delete forever'), danger: true })) return;
    try { await api('purge', { id: track.id }); if (trackDialog.el.open) trackDialog.el.close(); await load(); } catch (e) { toast(e.message, { tone: 'error' }); }
  }
  async function rename(track) {
    const title = await askName({ title: t('Rename'), value: track.title || '', maxLength: 160, label: t('Title') }); if (title === null) return;
    try { await api('audio-update', { id: track.id, title }); await load(); if (trackDialog.el.open) openTrack(track.id); } catch (e) { toast(e.message, { tone: 'error' }); }
  }

  // Covers and posters ---------------------------------------------------------------------------------------------------

  async function setCover(target, image) {
    try {
      await api('audio-cover', target.album ? { album: target.album.id, image } : { id: target.track.id, image });
      await load();
      if (target.track && trackDialog.el.open) openTrack(target.track.id);
      toast(image ? t('Cover changed.') : t('Cover removed.'));
    } catch (e) { toast(e.message, { tone: 'error' }); }
  }
  function chooseCover(target) {
    const list = [];
    ctx.pickImages(list, 1, () => { if (list[0]?.id) setCover(target, list[0].id); }, t('A picture for the cover'));
  }
  const coverDialog = h('dialog', { class: 'sheet audio-cover-sheet', 'aria-label': t('Cover') });
  document.body.append(coverDialog);
  /** A cover (square) or poster (tall) made by the image generator from the track's title, style and lyrics. */
  async function openCover(target, shape) {
    let prompts;
    try {
      prompts = target.album ? await api('audio-album-prompt', { album: target.album.id }) : await api('audio-detail', undefined, { id: target.track.id });
    } catch (e) { toast(e.message, { tone: 'error' }); return; }
    const models = ctx.imageModels(), last = ctx.composerModel();
    const prompt = h('textarea', { rows: 7, maxlength: 32000 }); prompt.value = shape === 'poster' ? prompts.poster_prompt : prompts.cover_prompt;
    const model = h('select', {}); ctx.fill(model, models, last.model);
    const quality = h('select', {});
    const count = h('select', {}); ctx.fill(count, [1, 2, 3, 4].map(n => [String(n), String(n)]), '1');
    const note = h('p', { class: 'hint' });
    const fillQuality = () => { ctx.fill(quality, ctx.qualities(model.value), last.quality); price(); };
    const size = shape === 'poster' ? '1024x1536' : '1024x1024';
    const price = () => { note.textContent = ctx.price({ model: model.value, quality: quality.value, size, n: Number(count.value) }) || ''; };
    model.onchange = fillQuality; quality.onchange = price; count.onchange = price; fillQuality();
    const error = h('p', { class: 'error', role: 'alert' });
    const name = target.album ? target.album.name : target.track.title;
    const submit = h('button', { type: 'submit', class: 'btn primary' }, icon('sparkle'), shape === 'poster' ? t('Make the poster') : t('Make the cover'));
    const form = h('form', { class: 'stack', onsubmit: async e => {
      e.preventDefault(); error.textContent = '';
      if (ctx.needsKey(model.value)) { coverDialog.close(); ctx.showSettings(); return; }
      submit.disabled = true;
      try {
        const n = Number(count.value);
        const created = await api('create', { id: newId(), prompt: prompt.value.trim(), options: { model: model.value, quality: quality.value, size, n, previews: 0 },
          cover_for: target.album ? { album: target.album.id } : { track: target.track.id }, label: shape === 'poster' ? t('Poster') : t('Cover') });
        ctx.startJobs(created); coverDialog.close(); render();
        toast(n > 1 ? t('Making {n} options. The first becomes the cover; the others stay in the album Music covers, to choose from the gallery.', { n: number(n) }) : t('Making the cover. It shows on the track when ready.'));
      } catch (err) { error.textContent = err.message; } finally { submit.disabled = false; }
    } },
      h('div', { class: 'sheet-head' }, h('h2', {}, shape === 'poster' ? t('Poster for {name}', { name }) : t('Cover for {name}', { name })), h('button', { type: 'button', class: 'icon-btn', 'aria-label': t('Close'), onclick: () => coverDialog.close() }, icon('close'))),
      h('p', { class: 'hint' }, shape === 'poster' ? t('A tall picture (2:3), made with your image model from the title, the style and the lyrics. Change the description as you like.') : t('A square picture, made with your image model from the title, the style and the lyrics. Change the description as you like.')),
      h('label', {}, t('Description of the picture'), prompt),
      h('div', { class: 'row3' }, h('label', {}, t('Model'), model), h('label', {}, t('Quality'), quality), h('label', {}, t('Options'), count)),
      note, error,
      h('div', { class: 'row-end' }, h('button', { type: 'button', class: 'btn ghost', onclick: () => coverDialog.close() }, t('Cancel')), submit));
    coverDialog.replaceChildren(form);
    coverDialog.showModal(); prompt.focus();
  }

  // The track's window ---------------------------------------------------------------------------------------------------

  const trackDialog = { el: h('dialog', { class: 'sheet wide track-sheet', 'aria-label': t('Sound') }), menu: h('div', { class: 'menu', popover: 'auto', role: 'menu' }) };
  document.body.append(trackDialog.el);
  trackDialog.el.addEventListener('close', () => { const a = trackDialog.el.querySelector('audio'); a?.pause(); ui.detail = null; });

  async function openTrack(id) {
    try {
      await ready();
      const data = await api('audio-detail', undefined, { id });
      ui.detail = data; renderTrack();
      if (!trackDialog.el.open) trackDialog.el.showModal();
    } catch (e) { toast(e.message, { tone: 'error' }); }
  }
  const copy = text => navigator.clipboard?.writeText(text).then(() => toast(t('Copied.')), () => toast(t('Could not copy.'), { tone: 'error' }));
  /** The versions of a track as a tree, oldest first, each under the one it came from. */
  function tree(lineage, current) {
    if (!lineage || lineage.nodes.length < 2) return '';
    const nodes = lineage.nodes, children = new Map(), byId = new Map(nodes.map(n => [n.id, n]));
    for (const n of nodes) { const p = n.parent && byId.has(n.parent) ? n.parent : null; if (!children.has(p)) children.set(p, []); children.get(p).push(n); }
    const rows = [];
    const walk = (parent, depth) => { for (const n of children.get(parent) || []) { rows.push([n, depth]); walk(n.id, depth + 1); } };
    walk(null, 0);
    return h('div', { class: 'track-versions' }, h('h3', {}, t('Versions')),
      h('ol', { class: 'track-tree' }, ...rows.map(([n, depth]) => h('li', { 'data-depth': String(depth), vars: { '--depth': String(depth) } },
        h('button', { type: 'button', 'aria-current': n.id === current ? 'true' : null, disabled: n.deleted !== null, onclick: () => openTrack(n.id) },
          h('img', { alt: '', src: imageUrl(n.id, true) }),
          h('span', { class: 'grow' }, h('strong', {}, n.label || n.title || t('Untitled')), h('span', { class: 'muted' }, [OPERATION()[n.operation] || '', clock(n.duration), dateTime(n.created)].filter(Boolean).join(' · '))))))));
  }
  function renderTrack() {
    const { track: tr, lineage } = ui.detail, o = tr.options || {}, song = o.song || null, e = engine(tr.engine);
    const deleted = tr.deleted !== null;
    const making = coverJobs().some(j => j.cover_for?.track === tr.id);
    const facts = [[t('Kind'), [tr.mode === 'voice' ? t('Voice') : tr.mode === 'music' ? t('Music') : t('Sound'), ['speech', 'music'].includes(tr.operation) ? '' : OPERATION()[tr.operation] || ''].filter(Boolean).join(' · ')],
      [t('Model'), e ? e.label : ''], [t('Length'), clock(tr.duration)], [t('File'), [String(tr.mime || '').replace('audio/', '').toUpperCase(), megabytes(tr.size || 0), tr.sample_rate ? t('{n} kHz', { n: number(tr.sample_rate / 1000) }) : '', tr.channels === 1 ? t('mono') : tr.channels === 2 ? t('stereo') : ''].filter(Boolean).join(' · ')],
      [t('Made'), [dateTime(tr.created), tr.made?.gpu, tr.made?.seconds ? t('in {time}', { time: clock(tr.made.seconds) }) : '', tr.seed !== undefined && tr.seed !== null ? t('seed {seed}', { seed: tr.seed }) : ''].filter(Boolean).join(' · ')]].filter(([, v]) => v);
    const text = [];
    if (song) {
      const tempo = [song.bpm ? t('{n} BPM', { n: song.bpm }) : '', song.key || '', song.meter ? { 2: '2/4', 3: '3/4', 4: '4/4', 6: '6/8' }[song.meter] : ''].filter(Boolean).join(' · ');
      text.push(h('dl', { class: 'track-facts' }, ...[[t('Style'), song.style], [t('Vocals'), song.vocal], [t('Arrangement'), song.arrangement], [t('Tempo and key'), tempo]].filter(([, v]) => v).flatMap(([k, v]) => [h('dt', {}, k), h('dd', {}, v)])));
      if (song.lyrics) text.push(h('div', { class: 'track-text' }, h('div', { class: 'track-text-head' }, h('h3', {}, t('Lyrics')), h('button', { type: 'button', class: 'btn ghost small', onclick: () => copy(song.lyrics) }, icon('copy'), t('Copy'))), h('pre', {}, song.lyrics)));
      else text.push(h('p', { class: 'hint' }, t('Instrumental')));
    } else if (tr.mode === 'voice' && o.text) {
      const voice = o.voice === 'clone' ? t('Cloned voice') : o.voice === 'design' ? t('Voice described: {design}', { design: o.design || '' }) : t('Ready voice: {name}', { name: e?.presets?.[o.preset] || o.preset || '' });
      text.push(h('dl', { class: 'track-facts' }, ...[[t('Voice'), voice], [t('Direction'), o.direction], [t('Emotion'), o.emotion]].filter(([, v]) => v).flatMap(([k, v]) => [h('dt', {}, k), h('dd', {}, v)])));
      text.push(h('div', { class: 'track-text' }, h('div', { class: 'track-text-head' }, h('h3', {}, t('Text')), h('button', { type: 'button', class: 'btn ghost small', onclick: () => copy(o.text) }, icon('copy'), t('Copy'))), h('pre', {}, o.text)));
    }
    // The words a recording says: what a model that clones a voice needs with it.
    const words = h('textarea', { rows: 3, maxlength: 5000, placeholder: t('Write exactly what the recording says') }); words.value = tr.transcript || '';
    const saveWords = h('button', { type: 'button', class: 'btn ghost small', onclick: async () => { try { await api('audio-update', { id: tr.id, transcript: words.value }); toast(t('Saved.')); load(); } catch (err) { toast(err.message, { tone: 'error' }); } } }, t('Save'));
    const transcript = tr.mode !== 'music' && !deleted ? h('div', { class: 'track-text' }, h('div', { class: 'track-text-head' }, h('h3', {}, t('What it says')), saveWords),
      h('p', { class: 'hint' }, t('To clone this voice, some models need the exact words of the recording.')), words) : '';
    const sent = tr.sent ? h('details', { class: 'track-sent' }, h('summary', {}, t('What went to the model')), h('div', { class: 'track-text-head' }, h('span', { class: 'hint' }, tr.mode === 'voice' ? t('The text and its direction as the server put them for {model}.', { model: e?.label || tr.engine || '' }) : t('The lyrics and the description as the server put them for {model}.', { model: e?.label || tr.engine || '' })), h('button', { type: 'button', class: 'btn ghost small', onclick: () => copy(tr.sent) }, icon('copy'), t('Copy'))), h('pre', {}, tr.sent)) : '';
    const tool = (name, label, onclick, hint) => h('button', { type: 'button', class: 'tool', title: hint || label, onclick }, icon(name), h('span', {}, label));
    const tools = deleted ? [tool('undo', t('Restore'), () => restore(tr)), tool('trash', t('Delete forever'), () => purge(tr))] : [
      ...(tr.mode ? [tool('redo', t('New version'), () => fromTrack(tr, 'version'), tr.mode === 'music' ? t('Change the lyrics or the style and make it again, as a version of this one') : t('Change the text and make it again, as a version of this one'))] : []),
      ...(tr.mode === 'music' ? [tool('copy', t('Use the lyrics'), () => fromTrack(tr, 'reuse'), t('A new song with these lyrics, in another style or model'))] : []),
      ...(tr.mode === 'voice' ? [tool('copy', t('Use the text'), () => fromTrack(tr, 'reuse'), t('The same text in another voice or model'))] : []),
      ...(tr.mode !== 'music' ? [tool('user', t('Clone the voice'), () => fromTrack(tr, 'clone'), t('Another text said in this voice'))] : []),
      ...(tr.mode !== 'voice' ? [tool('variations', t('Remix'), () => fromTrack(tr, 'remix'), t('A new take that keeps the outline of this one (ACE-Step)'))] : []),
      tool('crop', t('Edit the sound'), () => openEditor(tr), t('Cut, fade and change the volume: the result is a new version')),
      tool('download', t('Download'), () => { location.href = audioUrl(tr.id, true); })];
    trackDialog.el.replaceChildren(
      h('div', { class: 'sheet-head' }, h('h2', {}, tr.title || t('Untitled')),
        h('span', { class: 'grow' }),
        deleted ? '' : h('button', { type: 'button', class: 'icon-btn', 'aria-pressed': String(!!tr.favorite), title: t('Favorite'), 'aria-label': t('Favorite'), onclick: () => favorite({ ...tr, favorite: tr.favorite }) }, icon('star')),
        h('button', { type: 'button', class: 'icon-btn', title: t('More'), 'aria-label': t('More'), 'aria-haspopup': 'menu', onclick: ev => trackMenu({ ...tr, albums: ui.tracks.find(x => x.id === tr.id)?.albums || [] }, ev.currentTarget, { inDialog: true }) }, icon('list')),
        h('button', { type: 'button', class: 'icon-btn', 'aria-label': t('Close'), onclick: () => trackDialog.el.close() }, icon('close'))),
      h('div', { class: 'track-top' },
        h('figure', { class: 'track-cover' }, h('img', { alt: '', src: `${imageUrl(tr.id)}&v=${encodeURIComponent(tr.cover_image || '')}` }),
          making ? h('figcaption', { class: 'track-label' }, h('span', { class: 'spinner small', 'aria-hidden': 'true' }), t('Making the cover…')) : '',
          deleted ? '' : h('div', { class: 'track-cover-actions' },
            h('button', { type: 'button', class: 'btn ghost small', onclick: () => openCover({ track: tr }, 'cover') }, icon('sparkle'), t('Cover')),
            h('button', { type: 'button', class: 'btn ghost small', onclick: () => openCover({ track: tr }, 'poster') }, icon('sparkle'), t('Poster')),
            h('button', { type: 'button', class: 'icon-btn small', title: t('Choose from the gallery…'), 'aria-label': t('Choose from the gallery…'), onclick: () => chooseCover({ track: tr }) }, icon('gallery')))),
        h('div', { class: 'track-side' }, h('audio', { controls: true, preload: 'metadata', src: audioUrl(tr.id) }),
          h('dl', { class: 'track-facts' }, ...facts.flatMap(([k, v]) => [h('dt', {}, k), h('dd', {}, v)])),
          tr.label && tr.label !== tr.title ? h('p', { class: 'track-label' }, tr.label) : '')),
      h('div', { class: 'tools track-tools' }, ...tools),
      tree(lineage, tr.id), ...text, transcript, sent, trackDialog.menu);
  }

  // Making a voice or a song ---------------------------------------------------------------------------------------------

  const composer = h('dialog', { class: 'sheet wide audio-sheet', 'aria-label': t('New sound') });
  document.body.append(composer);
  let form = null;
  const prefs = () => ctx.prefs().audio || {};
  const remember = patch => ctx.savePrefs({ audio: { ...prefs(), ...patch } });

  /** Opens the window from a track: a version of it, its lyrics or text in something new, its voice cloned, a remix. */
  async function fromTrack(track, how) {
    let full = track;
    if (!full.options) { try { full = (await api('audio-detail', undefined, { id: track.id })).track; } catch (e) { toast(e.message, { tone: 'error' }); return; } }
    const o = full.options || {};
    if (how === 'clone') return openComposer({ mode: 'voice', voice: 'clone', voiceId: full.id, transcript: full.transcript || '' });
    if (how === 'remix') return openComposer({ mode: 'music', engine: 'ace-step-15', op: 'remix', source: full, song: o.song || null });
    if (how === 'restyle') return openComposer({ mode: 'music', engine: 'yue2', op: 'restyle', source: full, song: o.song || null });
    const version = how === 'version';
    if (o.mode === 'music') return openComposer({ mode: 'music', engine: version ? o.engine : null, song: o.song, seconds: o.seconds, quality: version ? o.quality : null, language: o.language,
      parent: version ? full : null, title: version ? full.title : '' });
    return openComposer({ mode: 'voice', engine: version ? o.engine : null, text: o.text, voice: version ? o.voice : null, preset: o.preset, design: o.design, direction: o.direction,
      emotion: version ? o.emotion : '', delivery: o.delivery, speed: o.speed, language: o.language, parent: version ? full : null,
      voiceId: version && o.voice === 'clone' ? (full.voice_of || null) : null });
  }

  async function openComposer(start = {}) {
    await ready();
    if (!ui.models) return;
    const mode = start.mode || 'music', p = prefs();
    const list = Object.entries(engines()).filter(([, e]) => e.mode === mode);
    const chosen = start.engine && engine(start.engine)?.mode === mode ? start.engine : (p[`${mode}_engine`] && engine(p[`${mode}_engine`])?.mode === mode ? p[`${mode}_engine`] : list[0][0]);
    form = { mode, engine: chosen, parent: start.parent || null, source: start.source || null, op: start.op || (start.parent ? 'version' : 'new'), album: start.album || null, undo: null };
    buildComposer(start);
    if (!composer.open) composer.showModal();
  }

  function buildComposer(start) {
    const f = {};
    const e = () => engine(form.engine);
    const field = (label, control, extra = {}) => h('label', extra, label, control);
    const select = (entries, value) => { const s = h('select', {}); ctx.fill(s, entries, value); return s; };
    const title = form.parent ? t('New version of {title}', { title: form.parent.title || t('Untitled') })
      : form.op === 'remix' ? t('Remix of {title}', { title: form.source?.title || '' }) : form.op === 'restyle' ? t('New style for {title}', { title: form.source?.title || '' })
      : form.mode === 'voice' ? t('New voice') : t('New music');
    const kinds = form.parent || form.source ? '' : h('div', { class: 'segmented small', role: 'group', 'aria-label': t('Voice or music') },
      h('button', { type: 'button', 'aria-pressed': String(form.mode === 'voice'), onclick: () => switchMode('voice') }, icon('mic'), t('Voice')),
      h('button', { type: 'button', 'aria-pressed': String(form.mode === 'music'), onclick: () => switchMode('music') }, icon('music'), t('Music')));
    const switchMode = mode => { if (mode === form.mode) return; const keep = collect(); openComposer({ mode, text: keep.text, song: keep.song, album: form.album }); };

    f.engine = select(Object.entries(engines()).filter(([, x]) => x.mode === form.mode).map(([id, x]) => [id, x.label]), form.engine);
    f.card = h('div', { class: 'engine-card' });
    f.engine.onchange = () => { form.engine = f.engine.value; remember({ [`${form.mode}_engine`]: form.engine }); update(); };
    f.language = select(Object.entries(ui.models.languages), start.language || prefs().language || 'auto');
    f.seed = h('input', { type: 'number', min: 0, step: 1, inputmode: 'numeric', placeholder: t('Random') });
    f.format = select(ui.models.formats.map(x => [x, x.toUpperCase()]), prefs().format || 'mp3');
    f.label = h('input', { maxlength: 160, autocomplete: 'off', placeholder: form.parent ? t('What changed (optional)') : t('Title (optional)') });
    if (!form.parent && start.title) f.label.value = start.title;
    f.error = h('p', { class: 'error', role: 'alert' });
    f.preview = h('pre', { class: 'audio-preview', hidden: true });
    f.previewButton = h('button', { type: 'button', class: 'btn ghost small', onclick: () => preview() }, icon('eye'), t('See what goes to the model'));
    f.submit = h('button', { type: 'submit', class: 'btn primary' }, icon(form.mode === 'voice' ? 'mic' : 'music'), form.mode === 'voice' ? t('Make the voice') : t('Make the music'));
    f.albums = select([['', t('None')], ...ui.albums.map(a => [a.id, a.name])], form.album || '');
    f.helperWith = select([...(ctx.keys().claude ? [['claude', 'Claude']] : []), ...(ctx.keys().openai ? [['gpt', 'GPT']] : []), ...(ctx.keys().gemini ? [['gemini', 'Gemini']] : [])], prefs().helper || 'claude');
    f.helperNote = h('span', { class: 'hint grow', 'aria-live': 'polite' });
    f.undo = h('button', { type: 'button', class: 'btn ghost small', hidden: true, onclick: () => { if (form.undo) { apply(form.undo); form.undo = null; f.undo.hidden = true; f.helperNote.textContent = ''; } } }, icon('undo'), t('Back to mine'));
    form.f = f;

    let fields;
    if (form.mode === 'voice') fields = voiceFields(f, start, field, select);
    else fields = musicFields(f, start, field, select);

    composer.replaceChildren(h('form', { class: 'stack', novalidate: true, onsubmit: ev => { ev.preventDefault(); submit(); } },
      h('div', { class: 'sheet-head' }, h('h2', {}, title), h('button', { type: 'button', class: 'icon-btn', 'aria-label': t('Close'), onclick: () => composer.close() }, icon('close'))),
      h('button', { type: 'button', class: 'gpu-line composer-gpu', onclick: () => ctx.showSettings('gpu') }, h('span', { class: 'gpu-dot', 'aria-hidden': 'true' }), h('span', { class: 'gpu-line-text' })),
      kinds,
      h('div', { class: 'audio-model' }, field(form.mode === 'voice' ? t('Voice model') : t('Music model'), f.engine), f.card),
      ...fields,
      h('div', { class: 'video-options' }, field(t('Language'), f.language), field(t('Seed (optional)'), f.seed), field(t('File'), f.format),
        form.mode === 'music' && !form.parent ? field(t('Album'), f.albums) : '',
        // A song has its title above; a version says what changed, and a voice gets a name here.
        form.parent || form.mode === 'voice' ? field(form.parent ? t('What changed') : t('Title'), f.label) : ''),
      h('div', { class: 'audio-preview-box' }, f.previewButton, f.preview),
      f.error,
      h('div', { class: 'row-end' }, h('button', { type: 'button', class: 'btn ghost', onclick: () => composer.close() }, t('Cancel')), f.submit)));
    update();
  }

  /** Inserts text at the caret of a box (a mark, a tag), with line breaks around a tag of the lyrics. */
  function insert(box, text, { block = false } = {}) {
    const a = box.selectionStart ?? box.value.length, b = box.selectionEnd ?? a, before = box.value.slice(0, a), after = box.value.slice(b);
    const piece = block ? `${before && !before.endsWith('\n') ? '\n\n' : before.endsWith('\n') && !before.endsWith('\n\n') && before ? '\n' : ''}${text}\n` : text;
    box.value = before + piece + after; box.focus(); const at = (before + piece).length; box.setSelectionRange(at, at); box.dispatchEvent(new Event('input'));
  }

  function voiceFields(f, start, field, select) {
    f.voiceKind = h('div', { class: 'segmented small', role: 'group', 'aria-label': t('Which voice') });
    f.preset = select([], start.preset);
    f.design = h('input', { maxlength: 600, autocomplete: 'off', placeholder: t('A young woman, warm and bright timbre, Rio accent') }); f.design.value = start.design || '';
    f.reference = select([], start.voiceId || '');
    f.transcript = h('textarea', { rows: 2, maxlength: 5000, placeholder: t('Exactly what the recording says') }); f.transcript.value = start.transcript || '';
    f.consent = h('input', { type: 'checkbox' });
    f.record = h('button', { type: 'button', class: 'btn ghost small', onclick: () => record(f) }, icon('mic'), t('Record'));
    f.upload = h('button', { type: 'button', class: 'btn ghost small', onclick: () => pickVoiceFile(f) }, icon('upload'), t('From the computer'));
    f.reference.onchange = () => { const tr = ui.tracks.find(x => x.id === f.reference.value); if (tr && !f.transcript.value.trim()) loadTranscript(f, tr.id); update(); };
    form.voice = start.voice || null;
    f.text = h('textarea', { rows: 6, placeholder: t('What the voice says') }); f.text.value = start.text || '';
    f.count = h('span', { class: 'counter', 'aria-hidden': 'true' });
    f.text.oninput = () => { const max = engine(form.engine)?.max_chars || 3000; f.count.textContent = `${number(f.text.value.length)} / ${number(max)}`; f.count.classList.toggle('over', f.text.value.length > max); };
    f.marks = h('div', { class: 'audio-marks' });
    f.direction = h('input', { maxlength: 400, autocomplete: 'off', placeholder: t('Tired, almost whispering, as if late at night') }); f.direction.value = start.direction || '';
    f.emotion = select([], start.emotion || '');
    f.strength = h('input', { type: 'range', min: 0.5, max: 2.5, step: 0.1, value: 1.5 });
    f.delivery = select([['', t('Normal')], ['whisper', t('Whispered')], ['loud', t('Loud')], ['sing', t('Sung')]], start.delivery || '');
    f.speed = select([['slow', t('Slow')], ['normal', t('Normal')], ['fast', t('Fast')]], start.speed || 'normal');
    f.request = h('input', { maxlength: 2000, autocomplete: 'off', placeholder: t('What to change, or what it should say (optional)') });
    f.helper = h('button', { type: 'button', class: 'btn small secondary', onclick: () => help() }, icon('sparkle'), t('Prepare the text'));
    return [
      h('div', { class: 'field' }, h('span', { class: 'field-title' }, t('Voice')), f.voiceKind,
        h('div', { class: 'voice-preset' }, field(t('Ready voice'), f.preset)),
        h('div', { class: 'voice-design' }, field(t('Describe the voice'), f.design)),
        h('div', { class: 'voice-clone field' },
          h('div', { class: 'voice-ref' }, field(t('Recording of the voice (10 to 30 seconds is best)'), f.reference), f.record, f.upload),
          h('label', { class: 'voice-transcript' }, t('What the recording says'), f.transcript),
          h('label', { class: 'switch consent' }, f.consent, h('span', { class: 'switch-track', 'aria-hidden': 'true' }), h('span', {}, t('The voice is mine, or its owner allowed me to use it'))))),
      h('label', { class: 'prompt-box' }, h('span', { class: 'sr-only' }, t('Text')), f.text, f.count),
      f.marks,
      h('div', { class: 'video-improve' }, f.request, f.helper, f.helperWith, f.undo, f.helperNote),
      h('div', { class: 'video-options' }, field(t('Direction'), f.direction, { class: 'voice-direction' }), field(t('Emotion'), f.emotion), field(t('Intensity'), f.strength, { class: 'voice-strength' }),
        field(t('Way of speaking'), f.delivery), field(t('Pace'), f.speed))];
  }

  function musicFields(f, start, field, select) {
    const song = start.song || {};
    f.op = h('div', { class: 'segmented small', role: 'group', 'aria-label': t('What to do with the track') });
    f.source = form.source ? h('div', { class: 'audio-source' }, h('img', { alt: '', src: imageUrl(form.source.id, true) }), h('span', {}, h('strong', {}, form.source.title || t('Untitled')), h('span', { class: 'muted' }, clock(form.source.duration)))) : '';
    f.strengthOut = h('output', {});
    f.mix = h('input', { type: 'range', min: 0.1, max: 0.95, step: 0.05, value: 0.6, oninput: () => { f.strengthOut.textContent = `${Math.round(f.mix.value * 100)}%`; } }); f.strengthOut.textContent = '60%';
    f.title = h('input', { maxlength: 160, autocomplete: 'off', placeholder: t('Title of the song (optional)') }); f.title.value = song.title || start.title || '';
    f.style = h('textarea', { rows: 2, maxlength: 800, placeholder: t('Genre, mood, instruments, production: MPB, bossa nova, nostalgic, nylon guitar, upright bass, brushed drums') }); f.style.value = song.style || '';
    f.vocal = h('input', { maxlength: 400, autocomplete: 'off', placeholder: t('Warm female vocal, breathy, close to the mic') }); f.vocal.value = song.vocal || '';
    f.arrangement = h('input', { maxlength: 1000, autocomplete: 'off', placeholder: t('Strings enter in the bridge, the last chorus gets bigger') }); f.arrangement.value = song.arrangement || '';
    f.instrumental = h('input', { type: 'checkbox' }); f.instrumental.checked = !!song.instrumental;
    f.instrumental.onchange = () => update();
    f.lyrics = h('textarea', { rows: 12, maxlength: 6000, placeholder: t('[Verse 1]\nThe first lines…\n\n[Chorus - powerful]\nThe hook, written out every time…') }); f.lyrics.value = song.lyrics || '';
    f.tags = h('div', { class: 'audio-marks' }, h('span', { class: 'hint' }, t('Parts:')),
      ...['Intro', 'Verse', 'Pre-Chorus', 'Chorus', 'Bridge', 'Instrumental', 'Outro'].map(tag => h('button', { type: 'button', class: 'chip', onclick: () => insert(f.lyrics, `[${tag}]`, { block: true }) }, tag)));
    f.bpm = h('input', { type: 'number', min: 30, max: 300, step: 1, inputmode: 'numeric', placeholder: t('Automatic') }); f.bpm.value = song.bpm || '';
    f.key = select([['', t('Automatic')], ...ui.models.keys.map(k => [k, k])], song.key || '');
    f.meter = select([['', t('Automatic')], ...Object.entries(ui.models.meters)], song.meter || '');
    f.seconds = h('input', { type: 'range', step: 5 }); f.secondsOut = h('output', {});
    f.seconds.oninput = () => { f.secondsOut.textContent = clock(f.seconds.value); };
    form.seconds = start.seconds || null;
    f.quality = select([], start.quality || '');
    f.request = h('textarea', { rows: 2, maxlength: 4000, placeholder: t('What the song is about, or what to change: "a samba about the tide coming in", "a sadder second verse", "shorter"') });
    f.helper = h('button', { type: 'button', class: 'btn small secondary', onclick: () => help() }, icon('sparkle'), t('Write with the helper'));
    f.plan = h('p', { class: 'hint audio-plan', hidden: true });
    return [
      f.source ? h('div', { class: 'field' }, h('span', { class: 'field-title' }, t('The track it starts from')), f.source, f.op,
        h('label', { class: 'remix-strength' }, t('How much it changes'), h('span', { class: 'range-row' }, f.mix, f.strengthOut))) : '',
      h('div', { class: 'audio-helper field' }, h('span', { class: 'field-title' }, t('Helper')), f.request, h('div', { class: 'video-improve' }, f.helper, f.helperWith, f.undo, f.helperNote), f.plan),
      field(t('Title'), f.title),
      field(t('Style'), f.style),
      h('div', { class: 'row2' }, field(t('Vocals'), f.vocal, { class: 'music-vocal' }), field(t('Arrangement'), f.arrangement)),
      h('label', { class: 'switch music-instrumental' }, f.instrumental, h('span', { class: 'switch-track', 'aria-hidden': 'true' }), h('span', {}, t('Instrumental (no vocals)'))),
      h('div', { class: 'field music-lyrics' }, h('span', { class: 'field-title' }, t('Lyrics')), h('p', { class: 'hint' }, t('Write each part under its tag, with a hint after a dash when it helps: [Chorus - powerful]. The app puts it in the form of the model chosen.')), f.lyrics, f.tags),
      h('div', { class: 'video-options' }, field(t('Tempo (BPM)'), f.bpm, { class: 'music-bpm' }), field(t('Key'), f.key, { class: 'music-key' }), field(t('Meter'), f.meter, { class: 'music-key' }),
        h('label', {}, t('Length'), h('span', { class: 'range-row' }, f.seconds, f.secondsOut)), field(t('Quality'), f.quality))];
  }

  /** Shows what the chosen model takes: its card, the fields it reads, its voices and marks, its lengths. */
  function composerGpu() {
    const s = gpu.summary(), line = composer.querySelector('.composer-gpu');
    if (line) { line.classList.toggle('on', !!s.on); line.querySelector('.gpu-line-text').textContent = s.text; }
  }
  function update() {
    const f = form.f, e = engine(form.engine); if (!e) return;
    const w = gpu.worker();
    composerGpu();
    const small = w?.vram && e.gpu_mb && w.vram < e.gpu_mb;
    f.card.replaceChildren(h('p', { class: 'engine-best' }, e.best),
      h('div', { class: 'engine-lists' }, h('ul', { class: 'engine-pros' }, ...e.pros.map(x => h('li', {}, x))), h('ul', { class: 'engine-cons' }, ...e.cons.map(x => h('li', {}, x)))),
      h('p', { class: 'hint' }, [t('GPU: {gpu} or larger', { gpu: e.gpu }), t('downloads {n} GB the first time', { n: number(e.download_gb) }), e.license].join(' · ')),
      small ? h('p', { class: 'error' }, t('The GPU on now ({gpu}) is smaller than this model needs: it waits for a larger one.', { gpu: w.gpu || '' })) : '');
    if (form.mode === 'voice') {
      const kinds = e.voices;
      if (!kinds.includes(form.voice)) form.voice = kinds[0];
      const names = { preset: t('Ready voice'), design: t('Described'), clone: t('Cloned') };
      f.voiceKind.replaceChildren(...kinds.map(k => h('button', { type: 'button', 'aria-pressed': String(form.voice === k), onclick: () => { form.voice = k; update(); } }, names[k])));
      composer.querySelector('.voice-preset').hidden = form.voice !== 'preset';
      composer.querySelector('.voice-design').hidden = form.voice !== 'design';
      composer.querySelector('.voice-clone').hidden = form.voice !== 'clone';
      ctx.fill(f.preset, Object.entries(e.presets || {}), f.preset.value);
      const refs = [...ui.tracks].sort((a, b) => (b.mode === 'voice') - (a.mode === 'voice') || b.created - a.created);
      const current = f.reference.value || form.f.reference.dataset.want || '';
      ctx.fill(f.reference, [['', t('Choose a recording…')], ...refs.map(tr => [tr.id, `${tr.title || t('Untitled')} · ${clock(tr.duration)}`])], current);
      composer.querySelector('.voice-transcript').hidden = !e.transcript;
      const emotions = e.direction === 'controls' ? e.emotions || [] : e.tags?.emotion || [];
      ctx.fill(f.emotion, [['', t('None')], ...emotions.map(x => [x, x])], f.emotion.value);
      f.emotion.closest('label').hidden = !emotions.length;
      composer.querySelector('.voice-strength').hidden = e.direction !== 'controls';
      // Higgs (tags) and ZONOS3 (controls) read no direction in words: their marks and doses are it.
      composer.querySelector('.voice-direction').hidden = e.direction === 'controls' || e.direction === 'tags';
      // The marks the model reads inside the text, to put where the caret is.
      const chips = e.direction === 'tags' ? [...(e.tags.sfx || []).map(x => `<|sfx:${x}|>`), ...['pause', 'long_pause'].map(x => `<|prosody:${x}|>`)]
        : e.direction === 'brackets' ? (e.tags.cue || []).map(x => `[${x}]`) : [];
      f.marks.replaceChildren(...(chips.length ? [h('span', { class: 'hint' }, t('Marks this model reads:')), ...chips.map(c => h('button', { type: 'button', class: 'chip', onclick: () => insert(f.text, c) }, c))] : []));
      f.marks.hidden = !chips.length;
      f.text.oninput();
    } else {
      const ops = form.source ? e.ops.filter(op => op === 'remix' || op === 'restyle') : [];
      if (form.source) {
        if (!ops.includes(form.op)) form.op = ops[0] || 'new';
        const names = { remix: t('Remix'), restyle: t('Sing its melody in a new style') };
        f.op.replaceChildren(...(ops.length ? ops.map(op => h('button', { type: 'button', 'aria-pressed': String(form.op === op), onclick: () => { form.op = op; update(); } }, names[op]))
          : [h('span', { class: 'error' }, t('{model} does not start from a track: choose ACE-Step to remix or YuE2 to sing the melody in a new style.', { model: e.label }))]));
        composer.querySelector('.remix-strength').hidden = form.op !== 'remix';
      }
      const canInstrumental = e.instrumental && e.lyrics;
      composer.querySelector('.music-instrumental').hidden = !canInstrumental;
      if (!e.lyrics) f.instrumental.checked = true; else if (!e.instrumental) f.instrumental.checked = false;
      const sings = e.lyrics && !f.instrumental.checked;
      composer.querySelector('.music-lyrics').hidden = !sings;
      composer.querySelector('.music-vocal').hidden = !sings;
      for (const el of composer.querySelectorAll('.music-key')) el.hidden = !e.key;
      composer.querySelector('.music-bpm').hidden = !e.bpm;
      const [min, max] = e.seconds; f.seconds.min = min; f.seconds.max = max;
      const wanted = Number(form.seconds || f.seconds.value || e.default_seconds);
      f.seconds.value = String(Math.max(min, Math.min(max, wanted))); f.seconds.oninput();
      f.seconds.onchange = () => { form.seconds = Number(f.seconds.value); };
      ctx.fill(f.quality, Object.entries(e.qualities), f.quality.value in e.qualities ? f.quality.value : e.default_quality);
      f.helper.textContent = ''; f.helper.append(icon('sparkle'), f.lyrics.value.trim() || f.style.value.trim() ? t('Revise with the helper') : t('Write with the helper'));
    }
    const hasHelper = f.helperWith.options.length > 0;
    f.helper.disabled = !hasHelper; f.helperWith.hidden = f.helperWith.options.length < 2;
    if (!hasHelper) f.helperNote.textContent = t('Add a Claude, OpenAI or Gemini key in Settings to use the helper.');
    f.preview.hidden = true;
  }

  /** The request as the server takes it (Audio::options). */
  function collect() {
    const f = form.f, e = engine(form.engine);
    const common = { mode: form.mode, engine: form.engine, language: f.language.value, format: f.format.value, ...(f.seed.value !== '' ? { seed: Number(f.seed.value) } : {}) };
    if (form.mode === 'voice') {
      return { ...common, text: f.text.value, voice: form.voice, preset: f.preset.value, design: f.design.value, direction: f.direction.value, emotion: f.emotion.value,
        emotion_strength: Number(f.strength.value), delivery: f.delivery.value, speed: f.speed.value, title: form.parent ? '' : f.label.value,
        ...(form.voice === 'clone' ? { voice_id: f.reference.value, transcript: f.transcript.value, consent: f.consent.checked } : {}) };
    }
    const song = { title: f.title.value, style: f.style.value, vocal: f.vocal.value, arrangement: f.arrangement.value, lyrics: f.lyrics.value, instrumental: f.instrumental.checked || !e?.lyrics,
      bpm: f.bpm.value === '' ? null : Number(f.bpm.value), key: f.key.value || null, meter: f.meter.value || null };
    return { ...common, song, seconds: Number(f.seconds.value), quality: f.quality.value, op: form.source ? form.op : 'new', title: f.title.value || (form.parent ? '' : f.label.value),
      ...(form.source ? { source_id: form.source.id, strength: Number(f.mix.value) } : {}) };
  }
  /** Fills the fields with what the helper wrote (or what it replaced). */
  function apply(v) {
    const f = form.f;
    if (form.mode === 'voice') { f.text.value = v.text ?? f.text.value; f.direction.value = v.direction ?? f.direction.value; f.text.oninput(); return; }
    const s = v.song || {};
    f.title.value = s.title ?? f.title.value; f.style.value = s.style ?? ''; f.vocal.value = s.vocal ?? ''; f.arrangement.value = s.arrangement ?? ''; f.lyrics.value = s.lyrics ?? '';
    f.instrumental.checked = !!s.instrumental; f.bpm.value = s.bpm || ''; ctx.fill(f.key, [...f.key.options].map(o => [o.value, o.textContent]), s.key || '');
    f.meter.value = s.meter || '';
    if (v.seconds) form.seconds = v.seconds;
    if (v.language) f.language.value = v.language;
    update();
  }
  async function help() {
    const f = form.f;
    const input = collect();
    const before = form.mode === 'voice' ? { text: f.text.value, direction: f.direction.value } : { song: { ...input.song }, seconds: input.seconds, language: input.language };
    f.helper.disabled = true; f.helperNote.textContent = t('The helper is writing…');
    remember({ helper: f.helperWith.value });
    try {
      const r = await api('music-prompt', { mode: form.mode, engine: form.engine, provider: f.helperWith.value, request: f.request.value, language: input.language,
        ...(form.mode === 'voice' ? { text: input.text } : { song: input.song, seconds: input.seconds }) });
      form.undo = before; apply(r); f.undo.hidden = false;
      if (r.plan && f.plan) { f.plan.textContent = t('Plan: {plan}', { plan: r.plan }); f.plan.hidden = false; }
      f.helperNote.textContent = t('Written by {model}{cost}. Read it and change what you like before making it.', { model: r.model, cost: r.cost ? ` (${ctx.formatUsd(r.cost)})` : '' });
    } catch (e) { f.helperNote.textContent = ''; toast(e.message, { tone: 'error' }); }
    finally { f.helper.disabled = false; }
  }
  async function preview() {
    const f = form.f; f.error.textContent = '';
    try { const { shown } = await api('audio-preview', collect()); f.preview.textContent = shown; f.preview.hidden = false; }
    catch (e) { f.error.textContent = e.message; }
  }
  async function submit() {
    const f = form.f; f.error.textContent = '';
    const input = collect();
    if (form.mode === 'voice' && form.voice === 'clone' && !input.voice_id) { f.error.textContent = t('Choose the recording of the voice to clone.'); return; }
    f.submit.disabled = true;
    try {
      remember({ language: input.language, format: input.format });
      const created = await api('audio-create', { id: newId(), ...input, ...(form.parent ? { parent_id: form.parent.id, label: f.label.value } : {}),
        ...(form.mode === 'music' && !form.parent && f.albums.value ? { album: f.albums.value } : {}) });
      created.jobs.forEach(ctx.trackJob);
      composer.close(); render();
      toast(gpu.worker() ? t('Sent to the GPU.') : t('Saved. It waits until you turn the GPU on in Colab.'));
    } catch (e) { f.error.textContent = e.message; }
    finally { f.submit.disabled = false; }
  }
  async function loadTranscript(f, id) {
    try { const { track } = await api('audio-detail', undefined, { id }); if (track.transcript && !f.transcript.value.trim()) f.transcript.value = track.transcript; } catch { /* the person writes it */ }
  }

  // A voice to clone: from the library, the computer or the microphone ------------------------------------------------------

  async function pickVoiceFile(f) {
    const input = h('input', { type: 'file', accept: 'audio/*,.mp3,.wav,.flac,.ogg,.m4a,.webm' });
    input.onchange = async () => { const file = input.files[0]; if (!file) return; const track = await importOne(file, { mode: 'voice' }); if (track) { await load(); f.reference.dataset.want = track.id; update(); f.reference.value = track.id; } };
    input.click();
  }
  let recorder = null;
  async function record(f) {
    if (recorder) { recorder.stop(); return; }
    if (!navigator.mediaDevices?.getUserMedia || !window.MediaRecorder) { toast(t('This browser cannot record.'), { tone: 'error' }); return; }
    let stream;
    try { stream = await navigator.mediaDevices.getUserMedia({ audio: { echoCancellation: false, noiseSuppression: false, autoGainControl: false } }); }
    catch { toast(t('The microphone was not allowed.'), { tone: 'error' }); return; }
    const chunks = [], started = Date.now();
    recorder = new MediaRecorder(stream);
    recorder.ondataavailable = ev => { if (ev.data.size) chunks.push(ev.data); };
    const tick = setInterval(() => { f.record.lastChild.textContent = t('Stop ({time})', { time: clock((Date.now() - started) / 1000) }); }, 250);
    recorder.onstop = async () => {
      clearInterval(tick); stream.getTracks().forEach(x => x.stop()); recorder = null;
      f.record.lastChild.textContent = t('Record');
      const blob = new Blob(chunks, { type: chunks[0]?.type || 'audio/webm' });
      const file = new File([blob], t('My voice {date}', { date: new Date().toLocaleString() }) + '.webm', { type: blob.type });
      const track = await importOne(file, { mode: 'voice', toWav: true });
      if (track) { await load(); f.reference.dataset.want = track.id; update(); f.reference.value = track.id; f.transcript.focus(); }
    };
    recorder.start(250);
    f.record.lastChild.textContent = t('Stop ({time})', { time: '0:00' });
  }

  // Sounds from the computer ---------------------------------------------------------------------------------------------

  async function decode(blob) {
    const context = new (window.AudioContext || window.webkitAudioContext)();
    try { return await context.decodeAudioData(await blob.arrayBuffer()); } finally { context.close?.(); }
  }
  /** Sends a sound in pieces and makes it a track. A format the server does not keep is turned into a WAV here. */
  async function importOne(file, { mode = null, toWav = false, parent = null, label = '' } = {}) {
    const name = (file.name || t('Sound')).replace(/\.[A-Za-z0-9]{1,5}$/, '');
    try {
      let blob = file, info = null;
      const head = await file.slice(0, 16).arrayBuffer();
      if (toWav || !knownType(head)) { const buffer = await decode(file); blob = encodeWav(buffer); info = { duration: buffer.duration, sample_rate: buffer.sampleRate, channels: buffer.numberOfChannels }; }
      else {
        try { const buffer = await decode(file); info = { duration: buffer.duration, sample_rate: buffer.sampleRate, channels: buffer.numberOfChannels }; }
        catch { info = { duration: await durationOf(file) }; }
      }
      if (ctx.maxBytes() && blob.size > ctx.maxBytes()) throw new Error(t('{name} is {size} and this server takes up to {max}.', { name, size: megabytes(blob.size), max: megabytes(ctx.maxBytes()) }));
      toast(t('Sending {name}…', { name }));
      const id = await ctx.uploadBlob(blob);
      const { track } = await api('audio-finish', { id, name, ...info, ...(mode ? { mode } : {}), ...(parent ? { parent_id: parent, label } : {}) });
      toast(t('{name} is in the Audio section.', { name: track.title || name }));
      return track;
    } catch (e) { toast(`${name}: ${e.message}`, { tone: 'error' }); return null; }
  }
  function durationOf(file) {
    return new Promise((resolve, reject) => {
      const a = new Audio(); const url = URL.createObjectURL(file);
      a.preload = 'metadata'; a.onloadedmetadata = () => { URL.revokeObjectURL(url); resolve(a.duration); }; a.onerror = () => { URL.revokeObjectURL(url); reject(new Error(t('The browser could not read this sound.'))); };
      a.src = url;
    });
  }
  async function importFiles(files) {
    for (const file of files) await importOne(file);
    await load();
  }

  // The editor: cut, fade, volume --------------------------------------------------------------------------------------

  const editor = h('dialog', { class: 'sheet wide audio-editor', 'aria-label': t('Edit the sound') });
  document.body.append(editor);
  let ed = null;
  editor.addEventListener('close', () => { ed?.source?.stop?.(); ed?.context?.close?.(); ed = null; });
  async function openEditor(track) {
    editor.replaceChildren(h('div', { class: 'sheet-head' }, h('h2', {}, t('Edit {title}', { title: track.title || t('Untitled') })), h('button', { type: 'button', class: 'icon-btn', 'aria-label': t('Close'), onclick: () => editor.close() }, icon('close'))),
      h('p', { class: 'hint' }, h('span', { class: 'spinner small', 'aria-hidden': 'true' }), ' ', t('Reading the sound…')));
    editor.showModal();
    try {
      const response = await fetch(audioUrl(track.id), { credentials: 'same-origin', headers: { Range: 'bytes=0-' } });
      if (!response.ok) throw new Error(t('Could not read the sound.'));
      const blob = await response.blob();
      // A range answer brings 8 MB at most: the rest comes in a download.
      const whole = blob.size >= (track.size || 0) ? blob : await (await fetch(audioUrl(track.id, true), { credentials: 'same-origin' })).blob();
      const buffer = await decode(whole);
      if (!editor.open) return;
      ed = { track, buffer, start: 0, end: buffer.duration, cut: 'none', fadeIn: 0, fadeOut: 0, gain: 0, normalize: false, context: null, source: null };
      buildEditor();
    } catch (e) { editor.querySelector('p').replaceChildren(h('span', { class: 'error' }, e.message)); }
  }
  function peaks(buffer, count) {
    const data = Array.from({ length: buffer.numberOfChannels }, (_, c) => buffer.getChannelData(c)), size = Math.max(1, Math.floor(buffer.length / count)), out = new Float32Array(count);
    for (let i = 0; i < count; i++) { let peak = 0; for (const d of data) for (let j = i * size, end = Math.min(d.length, j + size); j < end; j += 4) { const v = Math.abs(d[j]); if (v > peak) peak = v; } out[i] = peak; }
    return out;
  }
  function buildEditor() {
    const canvas = h('canvas', { class: 'wave', height: 140, 'aria-label': t('Waveform: drag to choose a stretch') });
    const start = h('input', { type: 'number', min: 0, step: 0.01 }), end = h('input', { type: 'number', min: 0, step: 0.01 });
    const cut = h('div', { class: 'segmented small', role: 'group', 'aria-label': t('What to do with the stretch') });
    const fadeIn = h('input', { type: 'number', min: 0, max: 20, step: 0.1, value: 0 }), fadeOut = h('input', { type: 'number', min: 0, max: 20, step: 0.1, value: 0 });
    const gain = h('input', { type: 'range', min: -12, max: 12, step: 0.5, value: 0 }), gainOut = h('output', {}, '0 dB');
    const normalize = h('input', { type: 'checkbox' });
    const playButton = h('button', { type: 'button', class: 'btn secondary small' }, icon('play'), t('Listen'));
    const note = h('p', { class: 'hint' });
    const error = h('p', { class: 'error', role: 'alert' });
    const save = h('button', { type: 'button', class: 'btn primary' }, icon('check'), t('Save as a new version'));
    const dur = ed.buffer.duration, wave = peaks(ed.buffer, 1200);
    const sync = () => {
      start.max = end.max = dur.toFixed(2);
      start.value = ed.start.toFixed(2); end.value = ed.end.toFixed(2);
      const names = [['none', t('Whole track')], ['keep', t('Keep only the stretch')], ['remove', t('Cut the stretch out')]];
      cut.replaceChildren(...names.map(([id, label]) => h('button', { type: 'button', 'aria-pressed': String(ed.cut === id), onclick: () => { ed.cut = id; sync(); } }, label)));
      gainOut.textContent = `${ed.gain > 0 ? '+' : ''}${number(ed.gain)} dB`; gain.disabled = ed.normalize;
      const length = ed.cut === 'keep' ? ed.end - ed.start : ed.cut === 'remove' ? dur - (ed.end - ed.start) : dur;
      note.textContent = t('The new version lasts {time}. It is saved as a WAV file, a version of this track.', { time: clock(length) });
      draw();
    };
    const draw = () => {
      const width = canvas.clientWidth || 700; canvas.width = width * devicePixelRatio; canvas.height = 140 * devicePixelRatio;
      const g = canvas.getContext('2d'), w = canvas.width, hgt = canvas.height, styles = getComputedStyle(editor);
      g.clearRect(0, 0, w, hgt);
      const a = ed.start / dur * w, b = ed.end / dur * w;
      if (ed.cut !== 'none') { g.fillStyle = ed.cut === 'keep' ? 'rgba(143,166,255,.18)' : 'rgba(255,128,128,.18)'; g.fillRect(a, 0, b - a, hgt); }
      g.fillStyle = styles.getPropertyValue('--text-2') || '#b9b9c2';
      for (let x = 0; x < w; x++) { const v = wave[Math.floor(x / w * wave.length)] || 0; const y = Math.max(1, v * hgt * 0.92); g.fillRect(x, (hgt - y) / 2, 1, y); }
      if (ed.cut !== 'none') { g.fillStyle = styles.getPropertyValue('--accent') || '#8fa6ff'; g.fillRect(a - 1, 0, 2 * devicePixelRatio, hgt); g.fillRect(b - 1, 0, 2 * devicePixelRatio, hgt); }
    };
    // Dragging over the waveform chooses the stretch; dragging near one of its edges moves that edge.
    let dragging = null;
    const timeAt = ev => { const r = canvas.getBoundingClientRect(); return Math.max(0, Math.min(dur, (ev.clientX - r.left) / r.width * dur)); };
    canvas.onpointerdown = ev => {
      canvas.setPointerCapture(ev.pointerId); const at = timeAt(ev), near = dur * 0.015;
      dragging = ed.cut !== 'none' && Math.abs(at - ed.start) < near ? 'start' : ed.cut !== 'none' && Math.abs(at - ed.end) < near ? 'end' : 'new';
      if (dragging === 'new') { ed.start = ed.end = at; if (ed.cut === 'none') ed.cut = 'keep'; dragging = 'end'; }
      sync();
    };
    canvas.onpointermove = ev => { if (!dragging) return; ed[dragging] = timeAt(ev); if (ed.start > ed.end) { [ed.start, ed.end] = [ed.end, ed.start]; dragging = dragging === 'start' ? 'end' : 'start'; } sync(); };
    canvas.onpointerup = () => { dragging = null; if (ed.end - ed.start < 0.05) { ed.cut = 'none'; ed.start = 0; ed.end = dur; } sync(); };
    start.onchange = () => { ed.start = Math.max(0, Math.min(Number(start.value) || 0, ed.end)); if (ed.cut === 'none') ed.cut = 'keep'; sync(); };
    end.onchange = () => { ed.end = Math.min(dur, Math.max(Number(end.value) || 0, ed.start)); if (ed.cut === 'none') ed.cut = 'keep'; sync(); };
    fadeIn.onchange = () => { ed.fadeIn = Math.max(0, Number(fadeIn.value) || 0); };
    fadeOut.onchange = () => { ed.fadeOut = Math.max(0, Number(fadeOut.value) || 0); };
    gain.oninput = () => { ed.gain = Number(gain.value); sync(); };
    normalize.onchange = () => { ed.normalize = normalize.checked; sync(); };
    const result = () => {
      const sound = { rate: ed.buffer.sampleRate, channels: Array.from({ length: ed.buffer.numberOfChannels }, (_, c) => ed.buffer.getChannelData(c)) };
      const out = editSound(sound, ed);
      const buffer = new AudioBuffer({ length: out.channels[0].length, numberOfChannels: out.channels.length, sampleRate: out.rate });
      out.channels.forEach((data, c) => buffer.copyToChannel(data, c));
      return buffer;
    };
    playButton.onclick = () => {
      if (ed.source) { ed.source.stop(); return; }
      ed.context ||= new (window.AudioContext || window.webkitAudioContext)();
      const source = ed.context.createBufferSource(); source.buffer = result(); source.connect(ed.context.destination);
      source.onended = () => { ed.source = null; playButton.replaceChildren(icon('play'), t('Listen')); };
      ed.source = source; source.start(); playButton.replaceChildren(icon('stop'), t('Stop'));
    };
    save.onclick = async () => {
      error.textContent = ''; save.disabled = true;
      try {
        const buffer = result(), parts = [];
        if (ed.cut === 'keep') parts.push(t('Cut to {from}–{to}', { from: clock(ed.start), to: clock(ed.end) }));
        if (ed.cut === 'remove') parts.push(t('{from}–{to} cut out', { from: clock(ed.start), to: clock(ed.end) }));
        if (ed.fadeIn > 0) parts.push(t('fade in {n} s', { n: number(ed.fadeIn) }));
        if (ed.fadeOut > 0) parts.push(t('fade out {n} s', { n: number(ed.fadeOut) }));
        if (ed.normalize) parts.push(t('normalized')); else if (ed.gain) parts.push(t('volume {db} dB', { db: `${ed.gain > 0 ? '+' : ''}${number(ed.gain)}` }));
        if (!parts.length) throw new Error(t('Change something first: a stretch, a fade or the volume.'));
        const blob = encodeWav(buffer);
        if (ctx.maxBytes() && blob.size > ctx.maxBytes()) throw new Error(t('The new version would be {size} and this server takes up to {max}.', { size: megabytes(blob.size), max: megabytes(ctx.maxBytes()) }));
        const id = await ctx.uploadBlob(blob);
        const label = parts.join(', ');
        const { track } = await api('audio-finish', { id, name: ed.track.title || t('Sound'), duration: buffer.duration, sample_rate: buffer.sampleRate, channels: buffer.numberOfChannels, parent_id: ed.track.id, label: label.charAt(0).toUpperCase() + label.slice(1) });
        editor.close(); await load(); openTrack(track.id);
        toast(t('Saved as a new version.'));
      } catch (e) { error.textContent = e.message; } finally { save.disabled = false; }
    };
    editor.replaceChildren(
      h('div', { class: 'sheet-head' }, h('h2', {}, t('Edit {title}', { title: ed.track.title || t('Untitled') })), h('button', { type: 'button', class: 'icon-btn', 'aria-label': t('Close'), onclick: () => editor.close() }, icon('close'))),
      h('p', { class: 'hint' }, t('Drag over the waveform to choose a stretch, then keep only it or cut it out. The original stays as it is.')),
      canvas, cut,
      h('div', { class: 'video-options' }, h('label', {}, t('From (s)'), start), h('label', {}, t('To (s)'), end), h('label', {}, t('Fade in (s)'), fadeIn), h('label', {}, t('Fade out (s)'), fadeOut),
        h('label', {}, t('Volume'), h('span', { class: 'range-row' }, gain, gainOut))),
      h('label', { class: 'switch' }, normalize, h('span', { class: 'switch-track', 'aria-hidden': 'true' }), h('span', {}, t('Normalize (as loud as it can be without distorting)'))),
      note, error,
      h('div', { class: 'row-end' }, playButton, h('span', { class: 'grow' }), h('button', { type: 'button', class: 'btn ghost', onclick: () => editor.close() }, t('Cancel')), save));
    requestAnimationFrame(sync);
  }

  // What the page asks of the section ------------------------------------------------------------------------------------

  return {
    show() { ui.shown = true; view.hidden = false; if (!ui.loaded) load(); else { render(); load(); } },
    hide() { ui.shown = false; view.hidden = true; player.hidden = true; },
    /** A request ended (app.js onJobEnded): a sound joins the list; a cover shows on its track or album. */
    async jobEnded(job) {
      if (job.kind === 'audio') {
        await load();
        if (job.status === 'completed' && job.image_ids?.length) {
          ctx.forgetJob(job.id);
          if (!trackDialog.el.open && !composer.open && !editor.open) toast(t('{title} is ready.', { title: job.label || job.options?.title || t('The sound') }), { action: { label: t('Open'), run: () => { ctx.showSection(); openTrack(job.image_ids[0]); } } });
        }
        render();
      } else if (job.cover_for) {
        await load();
        if (ui.detail && job.cover_for.track === ui.detail.track.id) openTrack(ui.detail.track.id);
        if (job.status === 'completed') toast(t('The cover is ready.'));
      }
    },
    changed() { if (ui.shown) { renderGpu(); renderPending(); } if (composer.open && form) composerGpu(); },
    /** What a sound request asked for, as rows of its details (app.js). */
    rows(job) {
      const o = job.options || {}, e = engine(o.engine), made = job.made || {}, rows = [[t('Model'), engineLabel(o.engine)]];
      rows.push([t('Kind'), [o.mode === 'voice' ? t('Voice') : t('Music'), ['speech', 'music'].includes(job.operation) ? '' : OPERATION()[job.operation] || ''].filter(Boolean).join(' · ')]);
      if (o.engine === 'edit') { rows.push([t('Changes'), job.label || ''], [t('Request'), dateTime(job.created)]); return rows; }
      if (o.mode === 'voice') rows.push([t('Voice'), o.voice === 'clone' ? t('Cloned voice') : o.voice === 'design' ? t('Voice described: {design}', { design: o.design || '' }) : t('Ready voice: {name}', { name: e?.presets?.[o.preset] || o.preset || '' })]);
      else rows.push([t('Length'), clock(o.seconds)], [t('Quality'), e?.qualities?.[o.quality] || o.quality || '']);
      if (o.language) rows.push([t('Language'), ui.models?.languages?.[o.language] || o.language]);
      if (made.seed !== undefined || (o.seed !== null && o.seed !== undefined)) rows.push([t('Seed'), String(made.seed ?? o.seed)]);
      if (made.gpu) rows.push([t('GPU'), made.seconds ? t('{gpu}, in {time}', { gpu: made.gpu, time: clock(made.seconds) }) : made.gpu]);
      rows.push([t('Request'), dateTime(job.created)]);
      return rows;
    },
    openTrack, openComposer, importFiles,
    reset() { Object.assign(ui, { tracks: [], albums: [], loaded: false, trash: false, album: null, filter: 'all', detail: null }); element.pause(); ui.playing = null; for (const d of [composer, editor, coverDialog, trackDialog.el]) if (d.open) d.close(); },
  };
}
