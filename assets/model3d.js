import { t, number } from './i18n.js';
// 3D models made on the account's GPU (Model3d.php, colab/): the window that asks for one from a picture of the library,
// the viewer that turns a model around, stands it up, saves views as images and picks its cover, and how a 3D request
// reads in its details. The viewer is three.js for a mesh (GLB) and Spark for a gaussian splat (SPZ), bundled in
// assets/vendor and loaded only when a model is opened (Spark only for a splat).

/** The 3D file of the library: the viewer reads it whole; download=true gets it as a file to save. */
export const modelUrl = (id, download = false) => `index.php?action=model3d&id=${encodeURIComponent(id)}${download ? '&download=1' : ''}`;
export const megabytes = bytes => bytes < 1048576 ? t('{n} KB', { n: number(Math.max(1, Math.round(bytes / 1024))) }) : t('{n} MB', { n: number(Math.round(bytes / 104857.6) / 10) });
/** How far from its center the camera stands so a ball of this radius fills the view, with a margin around it. */
export function fitDistance(radius, fov, aspect, margin = 1.2) {
  const half = fov * Math.PI / 360, side = Math.atan(Math.tan(half) * Math.max(aspect, 0.05));
  return radius * margin / Math.sin(Math.min(half, side));
}
/** The next quarter turn that stands a model up (0, 90, 180, 270, then 0 again). */
export const nextTilt = tilt => ((Number(tilt) || 0) + 90) % 360;
/** The pixel ratio that draws a saved view with its longer side about `side` pixels, never below the screen's or above 4. */
export function captureRatio(width, height, screen = 1, side = 2048) {
  return Math.min(4, Math.max(screen || 1, side / Math.max(1, width, height)));
}
/** What a model holds, in words: the faces of a mesh, the gaussians of a splat. */
export function countLine(model) {
  if (model.gaussians) return t('{n} gaussians', { n: number(model.gaussians) });
  if (model.faces) return t('{n} faces', { n: number(model.faces) });
  return '';
}

export function createModel3d(ctx) {
  const { api, h, icon, toast, newId, imageUrl, dateTime, gpu } = ctx;
  let models = null;
  const catalog = async () => models || (models = await api('model3d-models'));
  const engine = id => models?.engines?.[id] || null;
  const kindLabel = kind => kind === 'splat' ? t('Gaussian splat (SPZ)') : t('Mesh (GLB with PBR textures)');
  const roleLabel = role => ({ front: t('Front', { ctx: 'side' }), left: t('Left', { ctx: 'side' }), back: t('Back', { ctx: 'side' }), right: t('Right', { ctx: 'side' }) })[role] || role;
  const roleTitle = role => ({ left: t('The object seen from its left'), back: t('The object seen from behind'), right: t('The object seen from its right') })[role] || '';

  // Asking for a 3D model ------------------------------------------------------------------------------------------------

  const composer = h('dialog', { class: 'sheet wide model3d-sheet', 'aria-label': t('Make 3D') });
  document.body.append(composer);
  let form = null;
  const prefs = () => ctx.prefs().model3d || {};

  /**
   * Opens the window: image is the picture it starts from ({ id, width, height, title }); engine, quality, views
   * ({ left, back, right }: picture ids), seed and label come back when a model is made again.
   */
  async function compose(start) {
    try { await catalog(); } catch (e) { toast(e.message, { tone: 'error' }); return; }
    const p = prefs();
    const chosen = engine(start.engine) ? start.engine : engine(p.engine) ? p.engine : Object.keys(models.engines)[0];
    form = { image: start.image, engine: chosen, quality: start.quality || p.quality || 'standard', views: { ...(start.views || {}) }, album: start.album || null };
    build(start);
    if (!composer.open) composer.showModal();
    gpu.refresh();
  }

  function build(start) {
    const f = {};
    f.engines = h('div', { class: 'model3d-engines', role: 'radiogroup', 'aria-label': t('3D model') });
    f.card = h('div', { class: 'engine-card' });
    f.quality = h('select', {});
    f.qualityHint = h('p', { class: 'hint' });
    f.views = h('div', { class: 'model3d-views' });
    f.viewsPart = h('div', { class: 'field' }, h('span', { class: 'field-title' }, t('Extra views (optional)')),
      h('p', { class: 'hint' }, t('Pictures of the same object from its left, back and right, for a better back side. A turnaround sheet cut into views works. The front is the picture above.')), f.views);
    f.seed = h('input', { type: 'number', min: 0, step: 1, inputmode: 'numeric', placeholder: t('Random') });
    if (Number.isInteger(start.seed)) f.seed.value = String(start.seed);
    f.label = h('input', { maxlength: 160, autocomplete: 'off', placeholder: t('Name (optional)') });
    if (start.label) f.label.value = start.label;
    f.note = h('p', { class: 'hint' });
    f.error = h('p', { class: 'error', role: 'alert' });
    f.submit = h('button', { type: 'submit', class: 'btn primary' }, icon('cube'), t('Make the 3D model'));
    f.quality.onchange = () => { form.quality = f.quality.value; update(); };
    form.f = f;
    const image = form.image;
    composer.replaceChildren(h('form', { class: 'stack', novalidate: true, onsubmit: ev => { ev.preventDefault(); submit(); } },
      h('div', { class: 'sheet-head' }, h('h2', {}, t('Make 3D')), h('button', { type: 'button', class: 'icon-btn', 'aria-label': t('Close'), onclick: () => composer.close() }, icon('close'))),
      h('button', { type: 'button', class: 'gpu-line composer-gpu', onclick: () => { composer.close(); ctx.showSettings('gpu'); } }, h('span', { class: 'gpu-dot', 'aria-hidden': 'true' }), h('span', { class: 'gpu-line-text' })),
      h('div', { class: 'model3d-source' }, h('img', { alt: '', src: imageUrl(image.id, true) }),
        h('div', {}, h('strong', {}, image.title || t('The picture')),
          h('p', { class: 'hint' }, t('Best with one whole object or character, centered, on a plain background: the background is removed. To make one from text, generate such a picture first.')))),
      h('div', { class: 'field' }, h('span', { class: 'field-title' }, t('Model')), f.engines, f.card),
      f.viewsPart,
      h('div', { class: 'video-options' }, h('label', {}, t('Quality'), f.quality), h('label', {}, t('Seed (optional)'), f.seed), h('label', {}, t('Name'), f.label)),
      f.qualityHint, f.note, f.error,
      h('div', { class: 'row-end' }, h('button', { type: 'button', class: 'btn ghost', onclick: () => composer.close() }, t('Cancel')), f.submit)));
    update();
  }

  /** The window as the chosen model has it: its card, its qualities, its extra views, the GPU's state. */
  function update() {
    if (!form?.f || !composer.isConnected) return;
    const f = form.f, e = engine(form.engine), w = gpu.worker(), s = gpu.summary();
    const line = composer.querySelector('.composer-gpu');
    if (line) { line.classList.toggle('on', !!s.on); line.querySelector('.gpu-line-text').textContent = s.text; }
    f.engines.replaceChildren(...Object.entries(models.engines).map(([id, x]) => h('button', { type: 'button', role: 'radio', class: 'model3d-engine', 'aria-checked': String(id === form.engine),
      onclick: () => { form.engine = id; ctx.savePrefs({ model3d: { ...prefs(), engine: id } }); update(); } },
      h('strong', {}, x.label), h('span', { class: `model3d-kind ${x.kind}` }, x.kind === 'splat' ? t('Splat · SPZ') : t('Mesh · GLB')),
      h('span', { class: 'muted' }, t('{gpu} or larger', { gpu: x.gpu })))));
    const small = w?.vram && e.gpu_mb && w.vram < e.gpu_mb;
    f.card.replaceChildren(h('p', { class: 'engine-best' }, e.best),
      h('div', { class: 'engine-lists' }, h('ul', { class: 'engine-pros' }, ...e.pros.map(x => h('li', {}, x))), h('ul', { class: 'engine-cons' }, ...e.cons.map(x => h('li', {}, x)))),
      h('p', { class: 'hint' }, [kindLabel(e.kind), t('GPU: {gpu} or larger', { gpu: e.gpu }), t('downloads {n} GB the first time', { n: number(e.download_gb) }), e.license].join(' · ')),
      small ? h('p', { class: 'error' }, t('The GPU on now ({gpu}) is smaller than this model needs: it waits for a larger one.', { gpu: w.gpu || '' })) : '');
    const qualities = Object.entries(e.qualities || {});
    if (!qualities.some(([q]) => q === form.quality)) form.quality = 'standard';
    f.quality.replaceChildren(...qualities.map(([q]) => h('option', { value: q }, q === 'high' ? (e.kind === 'splat' ? t('Dense') : t('Maximum')) : t('Standard'))));
    f.quality.value = form.quality;
    f.qualityHint.textContent = e.qualities?.[form.quality] || '';
    f.viewsPart.hidden = !e.views;
    f.views.replaceChildren(...(models.views || ['left', 'back', 'right']).map(role => viewSlot(role)));
    f.note.textContent = s.on ? t('The GPU is on: the model is made in a few minutes (more the first time, while it downloads).')
      : t('The GPU is off: the request waits in line and starts when the notebook is on in Colab.');
  }

  function viewSlot(role) {
    const id = form.views[role];
    const pick = () => {
      const list = [];
      ctx.pickImages(list, 1, () => { if (list[0]?.id) { form.views[role] = list[0].id; update(); } }, roleTitle(role));
    };
    return h('div', { class: `model3d-view${id ? ' filled' : ''}` },
      id ? h('button', { type: 'button', class: 'model3d-view-pick', onclick: pick, 'aria-label': t('Change this view: {side}', { side: roleTitle(role) }) }, h('img', { alt: '', src: imageUrl(id, true) }))
        : h('button', { type: 'button', class: 'model3d-view-pick empty', onclick: pick, 'aria-label': roleTitle(role) }, icon('image-plus')),
      h('span', {}, roleLabel(role)),
      id ? h('button', { type: 'button', class: 'icon-btn small', 'aria-label': t('Remove'), onclick: () => { delete form.views[role]; update(); } }, icon('close')) : '');
  }

  async function submit() {
    const f = form.f, e = engine(form.engine);
    f.error.textContent = '';
    const seed = f.seed.value.trim();
    if (seed !== '' && !(/^\d+$/.test(seed) && Number(seed) <= 2 ** 53)) { f.error.textContent = t('The seed is a whole number from 0 up.'); f.seed.focus(); return; }
    const body = { id: newId(), image_id: form.image.id, engine: form.engine, quality: form.quality };
    if (seed !== '') body.seed = Number(seed);
    const label = f.label.value.trim(); if (label) body.label = label;
    const views = Object.fromEntries(Object.entries(form.views).filter(([, v]) => v));
    if (e.views && Object.keys(views).length) body.views = views;
    if (form.album) body.album = form.album;
    f.submit.disabled = true;
    try {
      const created = await api('model3d-create', body);
      ctx.savePrefs({ model3d: { ...prefs(), engine: form.engine, quality: form.quality } });
      ctx.trackJob(created.job);
      composer.close();
      toast(gpu.summary().on ? t('Making the 3D model on the GPU. It comes to the library when it is ready.') : t('The 3D model waits for the GPU: it starts when the notebook is on in Colab.'));
    } catch (err) { f.error.textContent = err.message; }
    finally { f.submit.disabled = false; }
  }

  // The viewer -------------------------------------------------------------------------------------------------------------

  const view = { id: null, model: null, views: [], token: 0, pushed: false, three: null, scene: null, object: null, splat: null, spark: null, tilt: 0, turning: false, details: false, coverSent: false };
  const el = {};
  el.title = h('h2', { class: 'model3d-title' });
  el.meta = h('span', { class: 'muted model3d-meta' });
  el.stage = h('div', { class: 'model3d-stage' });
  el.status = h('div', { class: 'model3d-status', hidden: true }, h('span', { class: 'spinner' }), h('span', { class: 'model3d-status-text' }));
  el.hint = h('p', { class: 'model3d-hint' }, t('Drag to turn it · wheel or two fingers to zoom · right button or two fingers to move it'));
  el.details = h('aside', { class: 'model3d-details', hidden: true });
  // On a phone the tools show only their icons: the name stays for screen readers and as a tooltip.
  const chip = (glyph, text, onclick, extra = {}) => h('button', { type: 'button', class: 'chip', onclick, 'aria-label': text, title: text, ...extra }, icon(glyph), h('span', {}, text));
  el.reset = chip('compare', t('Front view'), () => frameCamera(true), { title: t('Back to the first view') });
  el.stand = chip('redo', t('Stand up'), () => standUp(), { title: t('A quarter turn about the horizontal axis, for a model lying down or upside down. It is kept.') });
  el.turn = chip('play', t('Turn'), () => { view.turning = !view.turning; el.turn.setAttribute('aria-pressed', String(view.turning)); if (view.three) view.three.controls.autoRotate = view.turning; }, { 'aria-pressed': 'false', title: t('Turn it by itself') });
  el.save = chip('camera', t('Save view'), () => saveView(), { title: t('Saves what the viewer shows as a picture of the library, with a transparent background: it can be edited, animated or used as a reference.') });
  el.cover = chip('image', t('Use as cover'), () => useAsCover(), { title: t('The library shows this view as the model\'s picture.') });
  el.download = h('a', { class: 'chip', download: '', 'aria-label': t('Download') }, icon('download'), h('span', {}, t('Download')));
  el.again = chip('cube', t('Make again'), () => makeAgain(), { title: t('The same picture in the window that makes 3D models, to try another model, quality or seed.') });
  el.info = chip('list', t('Details'), () => { view.details = !view.details; el.details.hidden = !view.details; el.info.setAttribute('aria-pressed', String(view.details)); resize(); }, { 'aria-pressed': 'false' });
  el.star = h('button', { type: 'button', class: 'icon-btn', onclick: () => favorite() }, icon('star'));
  el.trash = h('button', { type: 'button', class: 'icon-btn', 'aria-label': t('Move to trash'), title: t('Move to trash'), onclick: () => trash() }, icon('trash'));
  const dialog = h('dialog', { class: 'model3d-viewer', 'aria-label': t('3D model') },
    h('div', { class: 'model3d-shell' },
      h('header', { class: 'model3d-bar' }, h('button', { type: 'button', class: 'icon-btn', 'aria-label': t('Close'), onclick: () => close() }, icon('back')),
        h('div', { class: 'model3d-heading' }, el.title, el.meta), el.star, el.trash),
      h('div', { class: 'model3d-main' }, el.stage, el.details),
      h('div', { class: 'model3d-tools' }, el.reset, el.stand, el.turn, el.save, el.cover, el.download, el.again, el.info)));
  el.stage.append(el.status, el.hint);
  document.body.append(dialog);
  dialog.addEventListener('close', () => {
    const reason = view.closeReason; view.closeReason = null;
    unload();
    if (reason !== 'pop' && reason !== 'handoff' && location.hash.startsWith('#v/')) {
      if (view.pushed) history.back(); else history.replaceState(history.state, '', location.pathname + location.search);
    }
    view.pushed = false; view.id = null; view.model = null;
  });

  function status(text) {
    el.status.hidden = !text;
    el.status.querySelector('.model3d-status-text').textContent = text || '';
  }

  /**
   * Shows a model of the library. history: 'push' adds an address (#v/id) that Back closes, 'replace' takes the place of
   * the one the image viewer had (pushed: whether that one was added), 'none' follows an address already there.
   */
  async function open(id, { history: mode = 'push', pushed = false } = {}) {
    const opening = !dialog.open;
    if (opening) { dialog.showModal(); view.pushed = false; }
    if (mode === 'push' && opening) { history.pushState({ model3d: true }, '', `#v/${id}`); view.pushed = true; }
    else if (mode === 'replace') { history.replaceState(history.state, '', `#v/${id}`); view.pushed = pushed; }
    if (view.id === id && view.model) return;
    unload();
    const token = ++view.token;
    view.id = id; view.coverSent = false;
    el.title.textContent = ''; el.meta.textContent = '';
    status(t('Opening…'));
    try {
      const [detail, three] = await Promise.all([api('model3d-detail', undefined, { id }), loadThree(), catalog().catch(() => null)]);
      if (token !== view.token) return;
      view.model = detail.model; view.views = detail.views || [];
      view.tilt = Number(view.model.tilt) || 0;
      renderInfo();
      status(t('Loading the model: {size}', { size: megabytes(view.model.size || 0) }));
      const bytes = await fetchModel(id, (done, total) => { if (token === view.token) status(t('Loading the model: {done} of {total}', { done: megabytes(done), total: megabytes(total) })); });
      if (token !== view.token) return;
      status(t('Preparing the model…'));
      await show(three, bytes, view.model.format);
      if (token !== view.token) return;
      status('');
      // A mesh comes with the cut-out picture it was made from as its cover: the first time it opens, the viewer draws it.
      if (view.model.poster === 'source' && !view.coverSent) setTimeout(() => { if (token === view.token) sendCover({ quiet: true }); }, 1200);
    } catch (e) {
      if (token !== view.token) return;
      status('');
      toast(e.message || t('Could not show the 3D model.'), { tone: 'error' });
      if (opening && !view.model) close();
    }
  }

  function close(reason = null) { if (dialog.open) { view.closeReason = reason; dialog.close(); } }

  function renderInfo() {
    const m = view.model; if (!m) return;
    const e = engine(m.engine);
    el.title.textContent = m.title || t('3D model');
    el.meta.textContent = [e?.label || m.engine, (m.format || '').toUpperCase(), megabytes(m.size || 0), countLine(m)].filter(Boolean).join(' · ');
    el.download.href = modelUrl(m.id, true);
    el.download.title = t('Download the {format} file', { format: (m.format || '').toUpperCase() });
    el.star.setAttribute('aria-pressed', String(!!m.favorite));
    el.star.setAttribute('aria-label', m.favorite ? t('Remove from favorites') : t('Favorite'));
    el.star.title = el.star.getAttribute('aria-label');
    const made = m.made || {}, o = m.options || {};
    const rows = [[t('Model'), e?.label || m.engine || ''], [t('Kind'), kindLabel(e?.kind || o.kind)], [t('Quality'), e?.qualities?.[o.quality] || o.quality || ''],
      [t('File'), `${(m.format || '').toUpperCase()} · ${megabytes(m.size || 0)}`]];
    if (m.faces) rows.push([t('Faces'), number(m.faces)]);
    if (m.vertices) rows.push([t('Vertices'), number(m.vertices)]);
    if (m.gaussians) rows.push([t('Gaussians'), number(m.gaussians)]);
    if (made.gpu) rows.push(['GPU', made.gpu]);
    if (Number.isInteger(made.seconds)) rows.push([t('Time'), t('{n} s', { n: number(made.seconds) })]);
    if (Number.isInteger(m.seed ?? o.seed)) rows.push([t('Seed'), String(m.seed ?? o.seed)]);
    rows.push([t('Made on'), dateTime(m.created)]);
    const from = [['front', m.source_image], ...(m.views || []).map(v => [v.role, v.id])].filter(([, id]) => id);
    const thumbs = list => h('div', { class: 'model3d-thumbs' }, ...list.map(([label, id]) => h('button', { type: 'button', class: 'model3d-thumb', title: label, onclick: () => openImage(id) },
      h('img', { alt: label, src: imageUrl(id, true) }), h('span', {}, label))));
    el.details.replaceChildren(
      h('dl', { class: 'details' }, ...rows.flatMap(([k, v]) => [h('dt', {}, k), h('dd', {}, v)])),
      from.length ? h('div', { class: 'field' }, h('span', { class: 'field-title' }, t('Made from')), thumbs(from.map(([role, id]) => [roleLabel(role), id]))) : '',
      h('div', { class: 'field' }, h('span', { class: 'field-title' }, t('Saved views')),
        view.views.length ? thumbs(view.views.map(v => [dateTime(v.created), v.id])) : h('p', { class: 'hint' }, t('None yet. “Save view” keeps what the viewer shows as a picture.'))));
  }

  function openImage(id) {
    const pushed = view.pushed;
    close('handoff');
    ctx.openImage(id, pushed);
  }

  // three.js and Spark, loaded once
  async function loadThree() {
    if (view.three) return view.three;
    const V = await import(`./vendor/viewer3d.js${ctx.version}`);
    const renderer = new V.WebGLRenderer({ antialias: true, alpha: true, preserveDrawingBuffer: false, powerPreference: 'high-performance' });
    renderer.setPixelRatio(Math.min(2, window.devicePixelRatio || 1));
    renderer.outputColorSpace = V.SRGBColorSpace;
    renderer.toneMapping = V.NeutralToneMapping;
    renderer.setClearColor(0x000000, 0);
    renderer.domElement.className = 'model3d-canvas';
    const scene = new V.Scene();
    const pmrem = new V.PMREMGenerator(renderer);
    scene.environment = pmrem.fromScene(new V.RoomEnvironment(), 0.04).texture;
    scene.add(new V.HemisphereLight(0xffffff, 0x444450, 0.4));
    const camera = new V.PerspectiveCamera(40, 1, 0.01, 100);
    const controls = new V.OrbitControls(camera, renderer.domElement);
    controls.enableDamping = true; controls.dampingFactor = 0.08; controls.minDistance = 0.2; controls.maxDistance = 20; controls.autoRotateSpeed = 1.5;
    const pivot = new V.Group(); scene.add(pivot);
    view.three = { V, renderer, scene, camera, controls, pivot };
    el.stage.prepend(renderer.domElement);
    new ResizeObserver(() => resize()).observe(el.stage);
    return view.three;
  }

  function resize() {
    const T = view.three; if (!T) return;
    const width = el.stage.clientWidth, height = el.stage.clientHeight;
    if (!width || !height) return;
    T.renderer.setSize(width, height, false);
    T.camera.aspect = width / height; T.camera.updateProjectionMatrix();
  }

  async function fetchModel(id, progress) {
    const response = await fetch(modelUrl(id), { credentials: 'same-origin', cache: 'no-store' });
    if (!response.ok) {
      let message = ''; try { message = (await response.json()).error || ''; } catch { /* not JSON */ }
      throw new Error(message || t('Could not load the 3D model.'));
    }
    const total = Number(response.headers.get('Content-Length')) || 0;
    if (!response.body || !total) return new Uint8Array(await response.arrayBuffer());
    const reader = response.body.getReader(), out = new Uint8Array(total);
    let at = 0;
    for (;;) {
      const { done, value } = await reader.read();
      if (done) break;
      if (at + value.length > out.length) throw new Error(t('Could not load the 3D model.'));
      out.set(value, at); at += value.length; progress(at, total);
    }
    return at === total ? out : out.slice(0, at);
  }

  /** Puts the file in the scene, centered and one unit across, and starts drawing. */
  async function show(T, bytes, format) {
    const { V, pivot } = T;
    const holder = new V.Group();
    if (format === 'spz' || format === 'ply') {
      const Spark = await T.V.loadSpark();
      if (!view.spark) { view.spark = new Spark.SparkRenderer({ renderer: T.renderer }); T.scene.add(view.spark); }
      const splat = new Spark.SplatMesh({ fileBytes: bytes, fileName: `model.${format}` });
      await splat.initialized;
      const box = splat.getBoundingBox(true);
      place(V, holder, splat, box);
      view.splat = splat;
    } else {
      const loader = new V.GLTFLoader();
      const copy = bytes.byteOffset === 0 && bytes.byteLength === bytes.buffer.byteLength ? bytes.buffer : bytes.slice().buffer;
      const gltf = await new Promise((resolve, reject) => loader.parse(copy, '', resolve, err => reject(new Error(t('The 3D file could not be read: {error}', { error: err?.message || err })))));
      const object = gltf.scene || gltf.scenes?.[0];
      if (!object) throw new Error(t('The 3D file has nothing to show.'));
      place(V, holder, object, new V.Box3().setFromObject(object));
    }
    pivot.add(holder);
    view.object = holder;
    applyTilt();
    resize();
    frameCamera(false);
    T.controls.autoRotate = view.turning;
    T.renderer.setAnimationLoop(() => { T.controls.update(); T.renderer.render(T.scene, T.camera); });
  }

  /** Centers what was loaded on the origin and scales it to a radius of 1, so every model frames the same way. */
  function place(V, holder, object, box) {
    if (box.isEmpty()) box.set(new V.Vector3(-1, -1, -1), new V.Vector3(1, 1, 1));
    const sphere = box.getBoundingSphere(new V.Sphere());
    const scale = sphere.radius > 0 ? 1 / sphere.radius : 1;
    object.position.sub(sphere.center);
    const inner = new V.Group(); inner.add(object); inner.scale.setScalar(scale);
    holder.add(inner);
  }

  function applyTilt() {
    const T = view.three; if (!T) return;
    T.pivot.rotation.set(-T.V.MathUtils.degToRad(view.tilt), 0, 0);
  }

  /** The camera in front of the model, a little above and to the side, the whole model in view. */
  function frameCamera(smooth) {
    const T = view.three; if (!T) return;
    const distance = fitDistance(1, T.camera.fov, T.camera.aspect || 1);
    T.camera.position.set(0.45, 0.3, 1).normalize().multiplyScalar(distance);
    T.controls.target.set(0, 0, 0);
    T.camera.near = distance / 100; T.camera.far = distance * 20; T.camera.updateProjectionMatrix();
    T.controls.update();
    if (!smooth) T.controls.saveState?.();
  }

  let tiltTimer = null;
  function standUp() {
    if (!view.model) return;
    view.tilt = nextTilt(view.tilt); applyTilt();
    clearTimeout(tiltTimer);
    const id = view.model.id, tilt = view.tilt;
    tiltTimer = setTimeout(() => api('model3d-tilt', { id, tilt }).then(r => { if (view.model?.id === id) view.model.tilt = r.model.tilt; }).catch(e => toast(e.message, { tone: 'error' })), 600);
  }

  /** What the viewer shows as a data URL: a PNG with a transparent background, or the cover (a square JPEG on the viewer's gray). */
  function capture({ cover = false } = {}) {
    const T = view.three;
    const width = el.stage.clientWidth, height = el.stage.clientHeight, ratio = T.renderer.getPixelRatio();
    const background = T.scene.background;
    try {
      if (cover) {
        T.scene.background = new T.V.Color(0x26282c);
        T.renderer.setPixelRatio(1); T.renderer.setSize(1024, 1024, false);
        T.camera.aspect = 1; T.camera.updateProjectionMatrix();
      } else {
        T.renderer.setPixelRatio(captureRatio(width, height, window.devicePixelRatio, 2048)); T.renderer.setSize(width, height, false);
      }
      T.renderer.render(T.scene, T.camera);
      return T.renderer.domElement.toDataURL(cover ? 'image/jpeg' : 'image/png', 0.9);
    } finally {
      T.scene.background = background;
      T.renderer.setPixelRatio(ratio); resize();
    }
  }

  async function saveView() {
    if (!view.object || !view.model) return;
    el.save.disabled = true;
    try {
      const saved = (await api('import', { data: capture(), model: view.model.id })).image;
      view.views = [{ id: saved.id, created: saved.created }, ...view.views]; renderInfo();
      ctx.refresh();
      toast(t('The view is in the library.'), { action: { label: t('Open'), run: () => openImage(saved.id) } });
    } catch (e) { toast(e.message, { tone: 'error' }); }
    finally { el.save.disabled = false; }
  }

  async function sendCover({ quiet = false } = {}) {
    if (!view.object || !view.model) return;
    view.coverSent = true;
    const id = view.model.id;
    try {
      const changed = (await api('model3d-cover', { id, data: capture({ cover: true }) })).model;
      if (view.model?.id === id) Object.assign(view.model, { poster: changed.poster, width: changed.width, height: changed.height });
      ctx.coverChanged(id);
      if (!quiet) toast(t('The library shows this view as the model\'s picture.'));
    } catch (e) { if (!quiet) toast(e.message, { tone: 'error' }); }
  }
  async function useAsCover() { el.cover.disabled = true; try { await sendCover(); } finally { el.cover.disabled = false; } }

  function makeAgain() {
    const m = view.model; if (!m || !m.source_image) { toast(t('The picture this model was made from is no longer in the library.'), { tone: 'error' }); return; }
    const o = m.options || {};
    compose({ image: { id: m.source_image, title: m.title }, engine: m.engine, quality: o.quality,
      views: Object.fromEntries((m.views || []).map(v => [v.role, v.id])), label: '' });
  }

  async function favorite() {
    const m = view.model; if (!m) return;
    try { await api('favorite', { id: m.id }); m.favorite = !m.favorite; renderInfo(); ctx.refresh(); }
    catch (e) { toast(e.message, { tone: 'error' }); }
  }

  async function trash() {
    const m = view.model; if (!m) return;
    try {
      await api('trash', { id: m.id });
      close(); ctx.refresh();
      toast(t('The 3D model went to the trash.'), { action: { label: t('Undo'), run: async () => { await api('restore', { id: m.id }); ctx.refresh(); } } });
    } catch (e) { toast(e.message, { tone: 'error' }); }
  }

  /** Takes the model out of the scene and frees what it held on the GPU; the renderer stays for the next one. */
  function unload() {
    view.token++;
    clearTimeout(tiltTimer);
    const T = view.three;
    if (T) T.renderer.setAnimationLoop(null);
    if (view.splat) { view.splat.dispose?.(); view.splat = null; }
    if (view.object) {
      view.object.traverse(node => {
        node.geometry?.dispose?.();
        for (const material of [node.material].flat().filter(Boolean)) {
          for (const value of Object.values(material)) if (value?.isTexture) value.dispose();
          material.dispose?.();
        }
      });
      view.object.removeFromParent(); view.object = null;
    }
    if (T) { T.renderer.renderLists?.dispose?.(); T.renderer.clear(); }
    status('');
  }

  // A 3D request in its details ------------------------------------------------------------------------------------------

  /** What a 3D request asked for, as rows of its details. */
  function rows(job) {
    if (!models) catalog().then(() => ctx.changed?.()).catch(() => {});
    const o = job.options || {}, e = engine(o.engine), made = job.made || {};
    const list = [[t('Model'), e?.label || o.engine || ''], [t('Kind'), kindLabel(e?.kind || o.kind)], [t('Quality'), e?.qualities?.[o.quality] || o.quality || '']];
    const extra = (job.roles || []).filter(r => r !== 'front');
    if (extra.length) list.push([t('Extra views'), extra.map(roleLabel).join(', ')]);
    if (Number.isInteger(made.seed ?? o.seed)) list.push([t('Seed'), String(made.seed ?? o.seed)]);
    if (made.gpu) list.push(['GPU', made.gpu]);
    if (Number.isInteger(made.seconds)) list.push([t('Time'), t('{n} s', { n: number(made.seconds) })]);
    list.push([t('Request'), dateTime(job.created)]);
    return list;
  }

  /** The window again with what a request asked for: the same picture, model, quality, views and seed. */
  function fromJob(job) {
    const o = job.options || {}, inputs = job.inputs || [];
    const front = inputs.find(i => i.role === 'front')?.id || job.parent_ids?.[0];
    if (!front) return;
    compose({ image: { id: front }, engine: o.engine, quality: o.quality, seed: Number.isInteger(o.seed) ? o.seed : null,
      views: Object.fromEntries(inputs.filter(i => i.role !== 'front' && i.id).map(i => [i.role, i.id])) });
  }

  return {
    compose, open, close, rows, fromJob,
    isOpen: () => dialog.open,
    /** The GPU's state changed: the window follows it. */
    changed: () => { if (composer.open) update(); },
  };
}
