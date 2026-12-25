'use strict';
/* Bystrozrak – klient. Žádný framework; vše do DOM jde přes h() a textContent. */

const app = document.getElementById('app');
const S = { setup: false, user: null, cfg: {}, opts: null, hasKey: false };
let cleanup = null;
let renderTok = 0;
const MIN_PASS = 10;   // nejkratší nové heslo; stejné číslo hlídá server (Auth::MIN_PASS)

/* ------------------------------------------------------------------ pomůcky */

function h(tag, attrs, ...kids) {
  const el = document.createElement(tag);
  for (const [k, v] of Object.entries(attrs || {})) {
    if (v == null || v === false) continue;
    if (k === 'class') el.className = v;
    else if (k.startsWith('on')) el.addEventListener(k.slice(2), v);
    else if (k === 'style') Object.assign(el.style, v);
    else if (typeof v === 'boolean') el[k] = v;
    else el.setAttribute(k, v);
  }
  for (const kid of kids.flat(Infinity)) {
    if (kid == null || kid === false) continue;
    el.append(kid.nodeType ? kid : document.createTextNode(String(kid)));
  }
  return el;
}
function put(el, ...kids) {
  el.replaceChildren(...kids.flat(Infinity).filter(k => k != null && k !== false));
}
const sleep = ms => new Promise(r => setTimeout(r, ms));

async function call(a, body, query) {
  let url = 'api.php?a=' + a;
  for (const [k, v] of Object.entries(query || {})) url += '&' + k + '=' + encodeURIComponent(v);
  const opt = { credentials: 'same-origin' };
  if (body !== undefined) {
    opt.method = 'POST';
    opt.headers = { 'Content-Type': 'application/json', 'X-RZ': '1' };
    opt.body = JSON.stringify(body);
    opt.keepalive = a === 'pause';
  }
  let res, data;
  try {
    res = await fetch(url, opt);
    data = await res.json();
  } catch (e) {
    throw new Error('Spojení se serverem selhalo. Zkuste to znovu.');
  }
  if (res.status === 401 && S.user) {
    S.user = null;
    render();
  }
  if (!res.ok) {
    const err = new Error(data.message || 'Něco se nepovedlo.');
    err.code = data.error;
    throw err;
  }
  return data;
}
const api = (a, body) => call(a, body || {});
const get = (a, query) => call(a, undefined, query);

function toast(msg, bad) {
  const t = h('div', { class: 'toast' + (bad ? ' bad' : '') }, msg);
  document.getElementById('toasts').append(t);
  setTimeout(() => t.remove(), bad ? 5000 : 2800);
}
const oops = e => toast(e.message, true);

function fmt(ms, fine) {
  if (ms == null) return '–';
  const s = Math.floor(ms / 1000);
  const base = Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0');
  return fine ? base + ',' + Math.floor((ms % 1000) / 100) : base;
}
function fmtDate(ts) {
  return new Date(ts * 1000).toLocaleDateString('cs-CZ', { day: 'numeric', month: 'numeric', year: 'numeric' });
}
const plural = (n, one, few, many) => n + ' ' + (n === 1 ? one : n >= 2 && n <= 4 ? few : many);

function applyBoot(b) {
  S.setup = b.setup;
  S.user = b.user;
  S.cfg = b.cfg || {};
  S.opts = b.opts;
  S.hasKey = !!b.has_key;
}

/* velikost písma a zvuk si pamatuje zařízení */
const prefs = {
  get size() { return +(localStorage.getItem('rz_size') ?? 1); },
  set size(v) { localStorage.setItem('rz_size', v); document.documentElement.className = 'sz' + v; },
  get mute() { return localStorage.getItem('rz_mute') === '1'; },
  set mute(v) { localStorage.setItem('rz_mute', v ? '1' : '0'); },
};
document.documentElement.className = 'sz' + prefs.size;

/* ------------------------------------------------------------------ zvuky (Web Audio, bez souborů) */

let actx = null;
function tone(freq, t, dur, type, vol) {
  const o = actx.createOscillator(), g = actx.createGain();
  o.type = type || 'sine';
  o.frequency.value = freq;
  g.gain.setValueAtTime(0, actx.currentTime + t);
  g.gain.linearRampToValueAtTime(vol || 0.18, actx.currentTime + t + 0.02);
  g.gain.exponentialRampToValueAtTime(0.001, actx.currentTime + t + dur);
  o.connect(g).connect(actx.destination);
  o.start(actx.currentTime + t);
  o.stop(actx.currentTime + t + dur + 0.05);
}
function sound(kind) {
  if (!S.cfg.sounds || prefs.mute) return;
  try {
    actx = actx || new (window.AudioContext || window.webkitAudioContext)();
    if (actx.state === 'suspended') actx.resume();
    if (kind === 'hit') { tone(660, 0, 0.14); tone(990, 0.1, 0.22); }
    else if (kind === 'miss') { tone(150, 0, 0.25, 'triangle', 0.25); }
    else if (kind === 'hint') { tone(520, 0, 0.3, 'sine', 0.12); }
    else if (kind === 'done') { [523, 659, 784, 1047].forEach((f, i) => tone(f, i * 0.13, 0.35)); }
  } catch (e) { /* zvuk není nutný */ }
}

/* ------------------------------------------------------------------ kostra stránky */

function page(active, ...content) {
  const link = (href, text, key) => h('a', { href, class: active === key ? 'on' : '' }, text);
  put(app, 
    h('header', { class: 'mast' },
      h('a', { class: 'brand', href: '#/' },
        h('img', { src: 'assets/icon.svg', alt: '' }),
        h('span', {}, h('b', {}, 'Bystrozrak'), h('i', {}, 'Spolek pro odhalování nepatrných rozdílů'))),
      h('nav', {},
        link('#/', 'Galerie', 'galerie'),
        link('#/novy', 'Nový obraz', 'novy'),
        link('#/slava', 'Síň slávy', 'slava'),
        S.user.is_admin && link('#/sprava', 'Správa', 'sprava'),
        link('#/ucet', S.user.name, 'ucet'))),
    h('main', {}, content));
}
const loading = text => h('p', { class: 'loading' }, text || 'Okamžik…');

async function render() {
  if (cleanup) { try { cleanup(); } catch (e) { /* nic */ } cleanup = null; }
  const tok = ++renderTok;
  const alive = () => tok === renderTok;
  document.body.classList.remove('in-game');
  document.querySelectorAll('.modal').forEach(m => m.remove());
  if (S.setup) return viewSetup();
  if (!S.user) return viewLogin();
  const [name, arg] = location.hash.replace(/^#\/?/, '').split('/');
  try {
    if (name === 'obraz') await viewPuzzle(+arg, alive);
    else if (name === 'hra') await viewGame(+arg, alive);
    else if (name === 'novy') await viewNew(alive, arg ? +arg : null);
    else if (name === 'slava') await viewHall(alive);
    else if (name === 'ucet') viewAccount();
    else if (name === 'sprava' && S.user.is_admin) await viewAdmin(alive, arg || 'hraci');
    else await viewGallery(alive);
  } catch (e) {
    if (alive() && S.user) {
      page('', h('div', { class: 'card' }, h('p', { class: 'note err' }, e.message), h('a', { class: 'btn', href: '#/' }, 'Zpět do galerie')));
    }
  }
}
window.addEventListener('hashchange', render);

/* ------------------------------------------------------------------ přihlášení */

function authForm(title, intro, action, button) {
  const name = h('input', { type: 'text', name: 'username', autocomplete: 'username', required: true, maxlength: '24', autocapitalize: 'words' });
  const pass = h('input', { type: 'password', name: 'password', required: true,
    minlength: action === 'setup' ? String(MIN_PASS) : null,
    autocomplete: action === 'setup' ? 'new-password' : 'current-password' });
  const msg = h('p', { class: 'note err', hidden: true });
  const btn = h('button', { class: 'btn primary big', type: 'submit' }, button);
  const form = h('form', { class: 'card narrow', onsubmit: async e => {
    e.preventDefault();
    btn.disabled = true;
    msg.hidden = true;
    try {
      applyBoot(await api(action, { name: name.value, password: pass.value }));
      render();
    } catch (err) {
      msg.textContent = err.message;
      msg.hidden = false;
      btn.disabled = false;
    }
  } },
    h('div', { style: { textAlign: 'center' } }, h('img', { src: 'assets/icon.svg', alt: '', width: '84', height: '84' })),
    h('h1', { style: { textAlign: 'center' } }, title),
    h('p', { class: 'muted', style: { textAlign: 'center' } }, intro),
    msg,
    h('label', { class: 'field' }, h('span', {}, 'Jméno'), name),
    h('label', { class: 'field' }, h('span', {}, 'Heslo'), pass),
    h('div', { class: 'row end' }, btn));
  put(app, form);
  name.focus();
}
function viewLogin() {
  authForm('Bystrozrak', 'Spolek pro odhalování nepatrných rozdílů. Členové se prokáží jménem a heslem; prohlížeč si je rád zapamatuje.', 'login', 'Vstoupit');
}
function viewSetup() {
  authForm('Založení spolku', 'Spolek zatím nemá správce. Zvolte si jméno a heslo; další členy pak přijmete ve Správě.', 'setup', 'Založit spolek');
}

/* ------------------------------------------------------------------ galerie */

async function viewGallery(alive) {
  page('galerie', loading('Rozsvěcím v galerii…'));
  const d = await get('puzzles');
  if (!alive()) return;
  let filter = sessionStorage.getItem('rz_filter') || 'vse';
  const grid = h('div', { class: 'grid' });
  const chips = h('div', { class: 'chips' });
  const filters = [['vse', 'Vše'], ['nove', 'Dosud nehrané'], ['moje', 'Rozehrané a dohrané']];
  const themes = [...new Map(d.puzzles.map(p => [p.theme, p.theme_label])).entries()];
  if (themes.length > 1) themes.forEach(([k, l]) => filters.push(['t:' + k, l]));
  if (!filters.some(f => f[0] === filter)) filter = 'vse';

  function status(p) {
    if (p.active) return h('span', { class: 'badge live' }, 'rozehráno');
    if (!p.mine) return h('span', { class: 'badge' }, 'nehráno');
    if (p.mine.status !== 'done') return h('span', { class: 'badge' }, p.mine.status === 'gaveup' ? 'kapitulace' : 'nestihnuto');
    return h('span', { class: 'badge ok' }, (p.mine.rank ? p.mine.rank + '. místo · ' : '') + fmt(p.mine.total_ms));
  }
  function draw() {
    put(chips, filters.map(([k, l]) => h('button', { class: 'chip' + (k === filter ? ' on' : ''), type: 'button',
      onclick: () => { filter = k; sessionStorage.setItem('rz_filter', k); draw(); } }, l)));
    const list = d.puzzles.filter(p => filter === 'vse' || (filter === 'nove' && !p.mine && !p.active)
      || (filter === 'moje' && (p.mine || p.active)) || filter === 't:' + p.theme);
    put(grid, list.map(p => h('a', { class: 'tile', href: '#/obraz/' + p.id },
      h('div', { class: 'th', style: { backgroundImage: `url(img.php?p=${p.id}&s=t&v=${p.v})` } }),
      h('div', { class: 'tx' },
        h('h2', {}, p.title),
        h('div', { class: 'meta' },
          h('span', { class: 'badge' }, plural(p.count, 'rozdíl', 'rozdíly', 'rozdílů')),
          h('span', { class: 'badge' }, p.level_label),
          h('span', { class: 'badge' }, p.style_label),
          status(p)),
        h('div', { class: 'small muted' },
          p.best ? `Vede ${p.best.user} (${fmt(p.best.total_ms)})` : 'Zatím bez vítěze',
          p.creator ? ' · objednal(a) ' + p.creator : '')))));
    if (!list.length) put(grid, h('p', { class: 'empty' }, d.puzzles.length ? 'V tomto výběru nic nevisí.' : 'Galerie zeje prázdnotou. Objednejte první obraz.'));
  }
  draw();
  page('galerie',
    h('div', { class: 'head' }, h('h1', {}, 'Galerie'), h('span', { class: 'spacer' }),
      h('a', { class: 'btn primary', href: '#/novy' }, 'Objednat nový obraz')),
    d.puzzles.length > 0 && h('div', { style: { marginBottom: '1rem' } }, chips),
    grid);
}

/* ------------------------------------------------------------------ detail obrazu a žebříček */

function boardTable(rows) {
  if (!rows.length) return h('p', { class: 'muted' }, 'Zatím nikdo nedohrál. První místo je volné.');
  return h('div', { class: 'tablewrap' }, h('table', {},
    h('thead', {}, h('tr', {}, h('th', {}, 'Pořadí'), h('th', {}, 'Hráč'), h('th', { class: 'r' }, 'Výsledný čas'),
      h('th', { class: 'r' }, 'Čistý čas'), h('th', { class: 'r' }, 'Plané poplachy'), h('th', { class: 'r' }, 'Nápovědy'))),
    h('tbody', {}, rows.map(r => h('tr', { class: r.user_id === S.user.id ? 'me' : '' },
      h('td', {}, r.rank ? r.rank + '.' : '–'),
      h('td', {}, r.user),
      h('td', { class: 'r num' }, r.status === 'done' ? fmt(r.total_ms, true) : r.status === 'gaveup' ? 'kapitulace' : 'nestihnuto'),
      h('td', { class: 'r num' }, fmt(r.elapsed_ms, true)),
      h('td', { class: 'r num' }, r.wrong),
      h('td', { class: 'r num' }, r.hints))))));
}
function rulesLine() {
  const c = S.cfg, parts = [];
  parts.push(c.wrong_penalty_s ? `planý poplach +${c.wrong_penalty_s} s` : 'plané poplachy se jen počítají');
  if (c.hint_enabled) parts.push(`nápověda +${c.hint_penalty_s} s`);
  if (c.time_limit_min) parts.push(`limit ${c.time_limit_min} min`);
  parts.push(c.leaderboard_mode === 'first' ? 'do žebříčku platí první pokus' : 'do žebříčku platí nejlepší pokus');
  return 'Pravidla: ' + parts.join(' · ') + '.';
}

async function viewPuzzle(id, alive) {
  page('galerie', loading());
  const d = await get('puzzle', { id });
  if (!alive()) return;
  const p = d.puzzle;
  const again = d.my_attempts > 0;
  const label = d.active ? 'Pokračovat v pátrání' : again ? (S.cfg.leaderboard_mode === 'first' ? 'Zkusit znovu (cvičně)' : 'Zkusit znovu') : 'Začít pátrání';
  page('galerie',
    h('div', { class: 'head' }, h('a', { class: 'btn quiet', href: '#/' }, '‹ Galerie'), h('h1', {}, p.title)),
    h('div', { class: 'detail' },
      h('div', {},
        h('div', { class: 'frame', style: { backgroundImage: `url(img.php?p=${p.id}&s=t&v=${p.v})` } }),
        h('p', { class: 'small muted', style: { marginTop: '.6rem' } },
          `${p.style_label} · ${p.level_label.toLowerCase()} obtížnost · ${plural(p.count, 'rozdíl', 'rozdíly', 'rozdílů')}`,
          h('br'), `Vystaveno ${fmtDate(p.created_at)}`, p.creator ? `, objednal(a) ${p.creator}` : '',
          p.theme_text ? [h('br'), `Popis: „${p.theme_text}“`] : '')),
      h('div', {},
        h('div', { class: 'card' },
          h('p', {}, d.active
            ? `Máte rozehráno: nalezeno ${d.active.found} z ${p.count}, na stopkách ${fmt(d.active.elapsed_ms)}.`
            : 'Dva obrazy, na pohled stejné. Ťukněte na každé místo, kde se liší. Stopky se spustí, až odhrnete oponu.'),
          h('p', { class: 'small muted' }, rulesLine()),
          h('a', { class: 'btn primary big', href: '#/hra/' + p.id }, label)),
        h('div', { class: 'card' }, h('h2', {}, 'Žebříček obrazu'), boardTable(d.board)),
        d.can_delete && h('div', { class: 'row end', style: { marginTop: '1rem' } },
          h('button', { class: 'btn danger sm', type: 'button', onclick: async () => {
            if (!confirm(`Opravdu sundat obraz „${p.title}“ z galerie? Zmizí i všechny jeho výsledky.`)) return;
            try { await api('puzzle_delete', { id: p.id }); location.hash = '#/'; } catch (e) { oops(e); }
          } }, 'Sundat obraz z galerie')),
        d.can_edit && editCard(d))));
}

/* úprava obrazu správcem: název, popis, počet rozdílů */
function editCard(d) {
  const p = d.puzzle, max = S.opts.max_count;
  const title = h('input', { type: 'text', maxlength: '60', required: true, value: p.title });
  const text = h('input', { type: 'text', maxlength: '200', value: p.theme_text });
  const count = h('input', { type: 'number', min: '1', max: String(d.can_raise ? max : p.count), step: '1', value: String(p.count), inputmode: 'numeric', style: { maxWidth: '6rem' } });
  const btn = h('button', { class: 'btn primary', type: 'submit' }, 'Uložit úpravy');
  return h('form', { class: 'card', style: { marginTop: '1rem' }, onsubmit: async e => {
    e.preventDefault();
    const n = Math.round(+count.value);
    if (!(n >= 1 && n <= max)) return toast(`Počet rozdílů musí být 1 až ${max}.`, true);
    if (n !== p.count && d.games > 0
      && !confirm(`Změna počtu rozdílů smaže dosavadní hry a výsledky tohoto obrazu (${d.games}). Pokračovat?`)) return;
    btn.disabled = true;
    try {
      await api('puzzle_update', { id: p.id, title: title.value, theme_text: text.value, count: n });
      toast('Úpravy uloženy.');
      render();
    } catch (err) { oops(err); btn.disabled = false; }
  } },
    h('h2', {}, 'Úprava obrazu (správce)'),
    h('label', { class: 'field' }, h('span', {}, 'Název'), title),
    h('label', { class: 'field' }, h('span', {}, 'Popis'), text),
    h('label', { class: 'field' }, h('span', {}, 'Počet rozdílů'), count),
    h('p', { class: 'small muted' }, d.can_raise
      ? 'Při změně počtu aplikace oba dodané obrazy porovná znovu a vezme přesně tolik nejvýraznějších rozdílů. Druhý obraz se podle toho přepíše.'
      : 'U tohoto obrazu lze počet jen snížit: nejmenší rozdíly se z druhého obrazu odstraní.'),
    h('div', { class: 'row end' }, btn));
}

/* ------------------------------------------------------------------ hra */

function preload(url) {
  return new Promise((ok, bad) => {
    const im = new Image();
    im.onload = () => ok();
    im.onerror = () => bad(new Error('Obraz se nepodařilo načíst.'));
    im.src = url;
  });
}
function verdict(st) {
  if (st.status === 'gaveup') return ['Kapitulace', 'Moudřejší ustoupí. Zbylé rozdíly jsou vyznačeny červeně.'];
  if (st.status === 'timeout') return ['Čas vypršel', 'Stopky byly neúprosné. Zbylé rozdíly jsou vyznačeny červeně.'];
  const slips = st.wrong + st.hints * 2;
  if (slips === 0) return ['Sokolí oko', 'Bez jediného omylu. Klobouk dolů.'];
  if (slips <= 2) return ['Bystrozrak', 'Téměř neomylně. Spolek je na vás hrdý.'];
  if (slips <= 6) return ['Pozorný čtenář', 'Případ uzavřen, i když ne bez zaváhání.'];
  return ['Střelec od boku', 'Kdo hodně ťuká, ten se doťuká. Případ je přesto uzavřen.'];
}

async function viewGame(pid, alive) {
  document.body.classList.add('in-game');
  put(app, loading('Věším obrazy…'));
  let st = await api('start', { puzzle: pid });
  if (!alive()) return;
  const urls = ['a', 'b'].map(s => `img.php?p=${pid}&s=${s}&v=${st.v}`);
  await Promise.all(urls.map(preload));
  if (!alive()) return;

  const c = S.cfg;
  const limitMs = (c.time_limit_min || 0) * 60000;
  let base = 0, t0 = 0, busy = false, coolUntil = 0, lastNew = null, ended = false;

  const elTime = h('b', {}, '0:00'), elFound = h('b', {}, ''), elWrong = h('b', {}, '0');
  const stWrong = h('div', { class: 'stat' }, elWrong, h('span', {}, 'plané poplachy'));
  const stFound = h('div', { class: 'stat' }, elFound, h('span', {}, 'nalezeno'));
  const btnHint = h('button', { class: 'btn', type: 'button', onclick: onHint }, 'Nápověda');
  const btnPause = h('button', { class: 'btn', type: 'button', onclick: () => setRun(false) }, 'Pauza');
  const btnGive = h('button', { class: 'btn', type: 'button', onclick: onGiveUp }, 'Vzdát');
  const btnMute = h('button', { class: 'btn', type: 'button', onclick: () => { prefs.mute = !prefs.mute; drawMute(); } });
  const drawMute = () => { btnMute.textContent = prefs.mute ? 'Zvuk: ne' : 'Zvuk: ano'; };
  drawMute();
  const btnFull = h('button', { class: 'btn', type: 'button', onclick: () => {
    if (document.fullscreenElement) document.exitFullscreen();
    else document.documentElement.requestFullscreen?.().catch(() => {});
  } }, 'Celá obrazovka');
  const actions = h('div', { class: 'row' }, c.hint_enabled && btnHint, c.allow_pause && btnPause, c.giveup_enabled && btnGive, c.sounds && btnMute, btnFull);

  const pics = urls.map((u, i) => h('div', { class: 'pic' },
    h('img', { src: u, alt: i ? 'Druhý obraz' : 'První obraz', draggable: 'false' }), h('div', { class: 'marks' })));
  const curtain = h('div', { class: 'curtain' });
  const stage = h('div', { class: 'stage' }, pics, curtain);

  put(app, h('div', { class: 'game' },
    h('div', { class: 'gbar' },
      h('a', { class: 'btn', href: '#/obraz/' + pid }, '‹ Zpět'),
      h('span', { class: 'title' }, st.title),
      h('span', { class: 'spacer' }),
      h('div', { class: 'stat' }, elTime, h('span', {}, limitMs ? 'zbývá' : 'stopky')),
      stFound, stWrong,
      h('span', { class: 'spacer' }),
      actions),
    stage));

  const elapsed = () => st.running ? base + (performance.now() - t0) : base;
  function tick() {
    const e = elapsed();
    elTime.textContent = fmt(limitMs ? Math.max(0, limitMs - e) : e);
    if (limitMs && st.status === 'active' && st.running && e >= limitMs + 300 && !busy) {
      busy = true;
      get('state', { attempt: st.attempt_id }).then(sync).catch(() => {}).finally(() => { busy = false; });
    }
  }
  const timer = setInterval(tick, 200);

  function ellipse(d, cls) {
    const rx = Math.max(d.w / 2 * 1.15 + 0.012, 0.04), ry = Math.max(d.h / 2 * 1.15 + 0.012, 0.04);
    const cx = d.x + d.w / 2, cy = d.y + d.h / 2;
    return h('div', { class: 'mark ' + cls + (d.i === lastNew ? ' new' : ''), style: {
      left: (cx - rx) * 100 + '%', top: (cy - ry) * 100 + '%', width: rx * 200 + '%', height: ry * 200 + '%' } });
  }
  function draw() {
    for (const p of pics) {
      const layer = p.querySelector('.marks');
      layer.querySelectorAll('.mark').forEach(m => m.remove());
      st.found.forEach(d => layer.append(ellipse(d, d.how === 'hint' ? 'hint' : 'ok')));
      st.missed.forEach(d => layer.append(ellipse(d, 'missed')));
    }
    lastNew = null;
    elFound.textContent = st.found.length + ' / ' + st.total;
    elWrong.textContent = st.wrong;
    const left = c.max_hints ? c.max_hints - st.hints : null;
    btnHint.textContent = left === null ? 'Nápověda' : `Nápověda (${Math.max(0, left)})`;
    btnHint.disabled = st.status !== 'active' || !st.running || left === 0;
    btnPause.disabled = btnGive.disabled = st.status !== 'active' || !st.running;
    drawCurtain();
    tick();
  }
  function drawCurtain() {
    const veiled = st.status === 'active' && !st.running;
    stage.classList.toggle('veiled', veiled);
    curtain.hidden = !veiled;
    if (!veiled) return;
    const fresh = st.fresh;
    put(curtain, h('div', { class: 'card' },
      h('h2', {}, fresh ? 'Připraveni?' : 'Pauza'),
      h('p', {}, fresh
        ? `Za oponou visí dva obrazy a liší se na ${plural(st.total, 'místě', 'místech', 'místech')}. Stopky se spustí, jakmile oponu odhrnete.`
        : `Obrazy jsou zakryty a stopky stojí na ${fmt(base)}. Nalezeno ${st.found.length} z ${st.total}.`),
      fresh && st.attempt_no > 1 && c.leaderboard_mode === 'first' && h('p', { class: 'small muted' }, 'Tohle je cvičná hra; do žebříčku platí první pokus.'),
      h('button', { class: 'btn primary big', type: 'button', onclick: () => setRun(true) }, fresh ? 'Odhrnout oponu' : 'Pokračovat')));
  }
  function sync(n) {
    const was = st.status;
    st = n;
    base = n.elapsed_ms;
    t0 = performance.now();
    draw();
    if (was === 'active' && n.status !== 'active') finish();
  }
  async function setRun(run) {
    if (busy || st.status !== 'active') return;
    busy = true;
    try { sync(await api(run ? 'resume' : 'pause', { attempt: st.attempt_id })); } catch (e) { oops(e); }
    busy = false;
  }
  function bump(el) {
    el.classList.remove('bump');
    void el.offsetWidth;
    el.classList.add('bump');
  }

  let queued = null;   // dotyk, který přišel během čekání na server (nejvýš jeden), se provede hned potom
  async function doTap(pic, x, y) {
    if (st.status !== 'active' || !st.running || performance.now() < coolUntil) return;
    if (busy) { queued = [pic, x, y]; return; }
    busy = true;
    const layer = pic.querySelector('.marks');
    const pos = { left: x * 100 + '%', top: y * 100 + '%' };
    const ping = h('div', { class: 'ping', style: pos });
    layer.append(ping);
    try {
      const r = await api('tap', { attempt: st.attempt_id, x, y });
      if (r.hit) {
        lastNew = r.hit_index;
        sound(r.status === 'done' ? 'done' : 'hit');
        bump(stFound);
      } else if (r.wrong > st.wrong) {
        const cross = h('div', { class: 'miss', style: pos });
        layer.append(cross);
        setTimeout(() => cross.remove(), 950);
        sound('miss');
        bump(stWrong);
        if (c.miss_cooldown_ms) {
          coolUntil = performance.now() + c.miss_cooldown_ms;
          stage.classList.add('cool');
          setTimeout(() => stage.classList.remove('cool'), c.miss_cooldown_ms);
        }
      }
      sync(r);
    } catch (e) {
      oops(e);
      get('state', { attempt: st.attempt_id }).then(sync).catch(() => {});
    } finally {
      ping.remove();
      busy = false;
    }
    if (queued) {
      const q = queued;
      queued = null;
      doTap(...q);
    }
  }
  async function onHint() {
    if (busy || !st.running) return;
    if (c.hint_penalty_s && !confirm(`Nápověda ukáže jeden rozdíl a přičte ${c.hint_penalty_s} s. Chcete ji?`)) return;
    busy = true;
    try {
      const r = await api('hint', { attempt: st.attempt_id });
      lastNew = r.hit_index;
      sound(r.status === 'done' ? 'done' : 'hint');
      sync(r);
    } catch (e) { oops(e); }
    busy = false;
  }
  async function onGiveUp() {
    if (busy || !confirm('Opravdu to vzdát? Zbylé rozdíly se ukážou a hra se do žebříčku nezapočítá.')) return;
    busy = true;
    try { sync(await api('giveup', { attempt: st.attempt_id })); } catch (e) { oops(e); }
    busy = false;
  }

  /* Dotyk: počítá se jen krátké klepnutí jedním prstem bez tažení. Dlaň a vícedotyk se ignorují. */
  const active = new Map();
  let multi = false;
  for (const pic of pics) {
    pic.addEventListener('contextmenu', e => e.preventDefault());
    pic.addEventListener('pointerdown', e => {
      if (e.pointerType === 'mouse' && e.button !== 0) return;
      if (active.size > 0) multi = true;
      active.set(e.pointerId, { x: e.clientX, y: e.clientY, t: performance.now(), big: e.pointerType === 'touch' && Math.max(e.width, e.height) > 70 });
    });
    const end = e => {
      const d = active.get(e.pointerId);
      active.delete(e.pointerId);
      const wasMulti = multi;
      if (active.size === 0) multi = false;
      if (!d || e.type !== 'pointerup' || wasMulti || d.big) return;
      if (Math.hypot(e.clientX - d.x, e.clientY - d.y) > 22 || performance.now() - d.t > 1200) return;
      const r = pic.querySelector('.marks').getBoundingClientRect();
      const x = (e.clientX - r.left) / r.width, y = (e.clientY - r.top) / r.height;
      if (x < 0 || x > 1 || y < 0 || y > 1) return;
      doTap(pic, x, y);
    };
    pic.addEventListener('pointerup', end);
    pic.addEventListener('pointercancel', end);
    pic.addEventListener('pointerleave', e => { if (e.pointerType === 'mouse') active.delete(e.pointerId); });
  }

  function finish() {
    if (ended) return;
    ended = true;
    const [title, text] = verdict(st);
    const again = h('a', { class: 'btn', href: '#/obraz/' + pid }, 'Žebříček obrazu');
    put(actions, again, h('a', { class: 'btn primary', href: '#/' }, 'Do galerie'), btnFull);
    const rows = [];
    if (st.status === 'done') {
      rows.push(h('span', {}, 'Čistý čas'), h('span', {}, fmt(st.elapsed_ms, true)));
      rows.push(h('span', {}, `Plané poplachy: ${st.wrong}`), h('span', {}, '+' + st.wrong * c.wrong_penalty_s + ' s'));
      if (c.hint_enabled) rows.push(h('span', {}, `Nápovědy: ${st.hints}`), h('span', {}, '+' + st.hints * c.hint_penalty_s + ' s'));
    } else {
      rows.push(h('span', {}, 'Nalezeno'), h('span', {}, st.found.length + ' z ' + st.total));
      rows.push(h('span', {}, 'Plané poplachy'), h('span', {}, st.wrong));
    }
    const modal = h('div', { class: 'modal' }, h('div', { class: 'card' },
      h('h3', {}, st.status === 'done' ? 'Případ uzavřen' : 'Konec pátrání'),
      h('h1', {}, title),
      st.status === 'done' && h('div', { class: 'result' }, fmt(st.total_ms, true)),
      h('p', {}, text),
      h('div', { class: 'sum' }, rows),
      st.status === 'done' && h('p', { class: 'note' }, st.counts
        ? (st.rank ? `V žebříčku tohoto obrazu vám patří ${st.rank}. místo.` : 'Výsledek je zapsán v žebříčku.')
        : 'Cvičná hra: do žebříčku platí váš první pokus.'),
      h('div', { class: 'row', style: { justifyContent: 'center' } },
        h('button', { class: 'btn', type: 'button', onclick: () => modal.remove() }, 'Prohlédnout obrazy'),
        h('a', { class: 'btn', href: '#/obraz/' + pid }, 'Žebříček'),
        h('a', { class: 'btn primary', href: '#/' }, 'Do galerie'))));
    document.body.append(modal);
  }

  const onHide = () => {
    if (document.hidden && st.status === 'active' && st.running && c.allow_pause) {
      api('pause', { attempt: st.attempt_id }).then(sync).catch(() => {});
    }
  };
  document.addEventListener('visibilitychange', onHide);
  cleanup = () => {
    clearInterval(timer);
    document.removeEventListener('visibilitychange', onHide);
    if (st.status === 'active' && st.running && c.allow_pause) api('pause', { attempt: st.attempt_id }).catch(() => {});
    if (document.fullscreenElement) document.exitFullscreen().catch(() => {});
  };

  base = st.elapsed_ms;
  t0 = performance.now();
  draw();
}

/* ------------------------------------------------------------------ nový obraz */

const GEN_LINES = ['Malíř si vybírá štětce…', 'Míchají se barvy…', 'Napíná se plátno…', 'Malíř poodstoupil a mhouří oči…',
  'Přimalovává se drobnost, která tam předtím nebyla…', 'Cosi nenápadně mizí…', 'Zametají se stopy…', 'Lak zasychá…'];

async function viewNew(alive, resumeId) {
  page('novy', loading());
  const d = await get('gen_mine');
  if (!alive()) return;
  const o = S.opts, c = S.cfg;
  const box = h('div', {});
  page('novy', h('div', { class: 'head' }, h('h1', {}, 'Objednávka nového obrazu')), box);

  async function run(id) {
    const title = h('h2', {}, 'Malíř pracuje');
    const line = h('p', { class: 'muted' }, GEN_LINES[0]);
    const bar = h('i');
    const info = h('p', { class: 'num' }, '');
    const foot = h('div', { class: 'row' });
    const wait = h('p', { class: 'small muted' }, 'Trvá to obvykle minutu až tři. Nechte prosím tuto stránku otevřenou; kdyby se zavřela, objednávku tu později dokončíte.');
    put(box, h('div', { class: 'card' }, title, h('div', { class: 'bar' }, bar), info, line, wait, foot));
    let n = 0;
    const rot = setInterval(() => { line.textContent = GEN_LINES[++n % GEN_LINES.length]; }, 3500);
    cleanup = () => clearInterval(rot);
    const stop = () => { clearInterval(rot); wait.remove(); };
    while (alive()) {
      let r;
      try {
        r = await api('gen_step', { id });
      } catch (e) {
        if (!alive()) return;
        stop();
        line.textContent = '';
        put(info, h('span', { class: 'note err' }, e.message));
        put(foot, h('button', { class: 'btn primary', type: 'button', onclick: () => run(id) }, 'Zkusit pokračovat'));
        return;
      }
      if (!alive()) return;
      const share = r.stage === 'base' ? 0.05 : 0.12 + 0.88 * (r.found / r.want);
      bar.style.width = Math.round(share * 100) + '%';
      info.textContent = r.stage === 'base' ? 'Vzniká základní obraz.' : `Ukryto rozdílů: ${r.found} z ${r.want}.`;
      if (r.status === 'ready') {
        stop();
        bar.style.width = '100%';
        title.textContent = 'Obraz visí v galerii';
        line.textContent = r.found < r.want
          ? `Malíř ukryl ${r.found} z ${r.want} objednaných rozdílů; víc se jich na plátno nevešlo.`
          : 'Kde rozdíly jsou, neví nikdo – ani vy. Můžete soutěžit s ostatními.';
        info.textContent = `„${r.title}“ · ${plural(r.found, 'rozdíl', 'rozdíly', 'rozdílů')}`;
        put(foot, h('a', { class: 'btn primary big', href: '#/obraz/' + r.id }, 'Pustit se do pátrání'), h('a', { class: 'btn', href: '#/' }, 'Do galerie'));
        return;
      }
      if (r.status === 'failed') {
        stop();
        title.textContent = 'Obraz se nepovedl';
        line.textContent = '';
        put(info, h('span', { class: 'note err' }, r.error || 'Tvorba selhala.'));
        put(foot, h('a', { class: 'btn primary', href: '#/novy', onclick: () => setTimeout(render) }, 'Objednat jiný'));
        return;
      }
      if (r.busy) await sleep(2500);
    }
  }
  if (resumeId) return run(resumeId);

  if (c.gen_who === 'admin' && !S.user.is_admin) {
    put(box, h('div', { class: 'card' }, h('p', { class: 'note' }, 'Nové obrazy smí objednávat jen správce.')));
    return;
  }

  let mode = S.hasKey ? 'api' : 'import';
  const v = { theme: o.themes[0].key, style: o.styles[0].key, difficulty: o.levels[1].key, count: Math.min(o.max_count, Math.max(o.min_count, c.default_count)) };
  const picker = (items, field) => {
    const wrap = h('div', { class: 'chips' });
    const draw = () => put(wrap, items.map(it => h('button', { type: 'button', class: 'chip' + (v[field] === it.key ? ' on' : ''),
      onclick: () => { v[field] = it.key; draw(); onChange(); } }, it.label)));
    draw();
    return wrap;
  };
  const text = h('input', { type: 'text', maxlength: '200' });
  const textLabel = h('span', {});
  const prompts = h('div', {});
  const onChange = () => {
    const own = v.theme === 'vlastni';
    textLabel.textContent = own ? 'Co má na obraze být' : 'Upřesnění (nepovinné)';
    text.placeholder = own ? 'např. hodinářská dílna plná kukaček' : 'např. na venkovském nádraží za první republiky';
    put(prompts);   // zadání už neodpovídá formuláři
  };
  text.addEventListener('input', () => put(prompts));
  const out = h('output', {}, v.count);
  const step = dlt => { v.count = Math.min(o.max_count, Math.max(o.min_count, v.count + dlt)); out.textContent = v.count; put(prompts); };
  onChange();
  const order = () => ({ ...v, theme_text: text.value });

  /* --- malíř přes API */
  function apiTail() {
    if (!S.hasKey) {
      return [h('p', { class: 'note' }, 'Malíř zatím nemá čím malovat: chybí Gemini API klíč. Obrazy lze zatím dodat vlastní (druhá záložka).'),
        S.user.is_admin && h('a', { class: 'btn', href: '#/sprava/gemini' }, 'Zadat klíč ve Správě')];
    }
    const limitNote = c.gen_daily_limit && !S.user.is_admin
      ? `Dnes jste objednal(a) ${d.made_today} z ${c.gen_daily_limit} povolených obrazů.` : '';
    const btn = h('button', { class: 'btn primary big', type: 'button', onclick: async () => {
      btn.disabled = true;
      try { run((await api('gen_create', order())).id); } catch (err) { oops(err); btn.disabled = false; }
    } }, 'Objednat obraz');
    return [h('p', { class: 'small muted' },
      'Obraz namaluje umělá inteligence a sama v něm ukryje rozdíly. Řešení neuvidíte, takže můžete soutěžit s ostatními. ', limitNote),
      h('div', { class: 'row end' }, btn)];
  }

  /* --- tvorba bokem: export zadání, import obrazů */
  async function fileData(file, wantRatio) {
    const url = URL.createObjectURL(file);
    try {
      const im = new Image();
      await new Promise((ok, bad) => { im.onload = ok; im.onerror = () => bad(new Error(`Soubor „${file.name}“ není čitelný obrázek.`)); im.src = url; });
      const w = im.naturalWidth, hh = im.naturalHeight, s = Math.min(w, hh);
      if (s < 400) throw new Error(`Obraz „${file.name}“ je příliš malý (aspoň 400 × 400 bodů).`);
      if (wantRatio && Math.abs(w / hh - wantRatio) > 0.02) throw new Error('Obrazy mají různý poměr stran. Druhý obraz musí být úpravou prvního.');
      const cv = h('canvas', { width: '1024', height: '1024' });
      cv.getContext('2d').drawImage(im, (w - s) / 2, (hh - s) / 2, s, s, 0, 0, 1024, 1024);
      return { data: cv.toDataURL('image/jpeg', 0.95), ratio: w / hh };
    } finally {
      URL.revokeObjectURL(url);
    }
  }
  function promptBox(title, hint, value) {
    const ta = h('textarea', { readonly: true, rows: '5' });
    ta.value = value;
    return h('div', { style: { marginTop: '.8rem' } }, h('div', { class: 'row' }, h('b', {}, title), h('span', { class: 'spacer' }),
      h('button', { class: 'btn sm', type: 'button', onclick: async () => {
        try { await navigator.clipboard.writeText(value); } catch (e) { ta.select(); document.execCommand('copy'); }
        toast('Zkopírováno do schránky.');
      } }, 'Kopírovat')), h('p', { class: 'small muted' }, hint), ta);
  }
  function importTail() {
    const fa = h('input', { type: 'file', accept: 'image/png,image/jpeg,image/webp' });
    const fb = h('input', { type: 'file', accept: 'image/png,image/jpeg,image/webp' });
    const btn = h('button', { class: 'btn primary big', type: 'button', onclick: async () => {
      if (!fa.files[0]) return toast('Vyberte aspoň první obraz.', true);
      btn.disabled = true;
      btn.textContent = 'Porovnávám obrazy…';
      try {
        const a = await fileData(fa.files[0]);
        const b = fb.files[0] ? await fileData(fb.files[0], a.ratio) : null;
        const r = await api('gen_import', { ...order(), image_a: a.data, image_b: b ? b.data : '' });
        if (r.status !== 'ready') return run(r.id);
        put(box, h('div', { class: 'card' }, h('h2', {}, 'Obraz visí v galerii'),
          h('p', {}, `„${r.title}“ · nalezeno ${plural(r.found, 'rozdíl', 'rozdíly', 'rozdílů')}.`,
            r.dropped ? ` Dalších ${r.dropped} drobných nebo nadbytečných změn jsem vynechal; v obraze nejsou.` : ''),
          r.found < r.want && h('p', { class: 'note' }, `Objednáno bylo ${r.want}, zřetelných rozdílů jsem ale našel jen ${r.found}. `
            + 'Je-li jich v obrazech opravdu víc, správce může počet upravit v detailu obrazu.'),
          h('p', { class: 'small muted' }, 'Druhý obraz se od prvního liší jen v nalezených místech, zbytek je převzat z prvního obrazu.'),
          h('div', { class: 'row' }, h('a', { class: 'btn primary big', href: '#/obraz/' + r.id }, 'Pustit se do pátrání'), h('a', { class: 'btn', href: '#/' }, 'Do galerie'))));
      } catch (err) {
        oops(err);
        btn.disabled = false;
        btn.textContent = 'Importovat';
      }
    } }, 'Importovat');
    return [
      h('p', { class: 'small muted' }, 'Obrazy si můžete nechat namalovat jinde (třeba v aplikaci Gemini) a sem je jen nahrát. Rozdíly si aplikace najde sama porovnáním obou obrazů; API klíč k tomu není potřeba.'),
      h('div', { class: 'row' }, h('button', { class: 'btn', type: 'button', onclick: async () => {
        try {
          const r = await api('gen_prompts', order());
          put(prompts,
            promptBox('1. Zadání obrazu', 'Vložte do nástroje na obrázky a výsledek si uložte jako první obraz. Hodí se čtvercový formát.', r.base),
            promptBox('2. Zadání úpravy', 'Pošlete spolu s prvním obrazem (jako přílohu) a výsledek si uložte jako druhý obraz.', r.edit));
        } catch (err) { oops(err); }
      } }, 'Zobrazit zadání pro malíře')),
      prompts,
      h('h3', { style: { marginTop: '1.2rem' } }, 'Import'),
      h('label', { class: 'field' }, h('span', {}, 'První obraz (původní)'), fa),
      h('label', { class: 'field' }, h('span', {}, 'Druhý obraz (s rozdíly)'), fb),
      h('p', { class: 'small muted' }, S.hasKey
        ? 'Nahrajete-li jen první obraz, rozdíly do něj ukryje malíř přes API a řešení neuvidíte.'
        : 'Bez API klíče jsou potřeba oba obrazy.',
        ' Kdo dodá oba obrazy, viděl je předem; v žebříčku tohoto obrazu má tedy náskok.'),
      h('div', { class: 'row end' }, btn)];
  }

  const modeChips = h('div', { class: 'chips', style: { marginBottom: '1rem' } });
  const tail = h('div', { style: { marginTop: '1rem' } });
  const countNote = h('p', { class: 'small muted' });
  function drawMode() {
    countNote.textContent = mode === 'import' ? 'Při importu dvojice: kolik rozdílů druhý obraz obsahuje. Víc se jich nezapočítá.' : '';
    put(modeChips, [['api', 'Namaluje malíř (Gemini API)'], ['import', 'Dodám obrazy sám (import)']].map(([k, l]) =>
      h('button', { type: 'button', class: 'chip' + (mode === k ? ' on' : ''), onclick: () => { mode = k; drawMode(); } }, l)));
    put(prompts);
    put(tail, mode === 'api' ? apiTail() : importTail());
  }
  drawMode();

  put(box,
    d.jobs.length > 0 && h('div', { class: 'card' }, h('h2', {}, 'Rozdělaná objednávka'),
      d.jobs.map(j => h('div', { class: 'row' }, h('span', {}, `${j.title} – ukryto ${j.found} z ${j.want}`), h('span', { class: 'spacer' }),
        h('button', { class: 'btn primary sm', type: 'button', onclick: () => run(j.id) }, 'Dokončit'),
        h('button', { class: 'btn danger sm', type: 'button', onclick: async () => {
          try { await api('puzzle_delete', { id: j.id }); render(); } catch (e) { oops(e); }
        } }, 'Zahodit')))),
    h('form', { class: 'card', onsubmit: e => e.preventDefault() },
      modeChips,
      h('h3', {}, 'Námět'), picker(o.themes, 'theme'),
      h('label', { class: 'field', style: { marginTop: '.8rem' } }, textLabel, text),
      h('h3', {}, 'Provedení'), picker(o.styles, 'style'),
      h('h3', { style: { marginTop: '1rem' } }, 'Počet rozdílů'),
      countNote,
      h('div', { class: 'stepper' },
        h('button', { class: 'btn', type: 'button', onclick: () => step(-1) }, '−'), out,
        h('button', { class: 'btn', type: 'button', onclick: () => step(1) }, '+')),
      h('h3', { style: { marginTop: '1rem' } }, 'Obtížnost'), picker(o.levels, 'difficulty'),
      tail));
}

/* ------------------------------------------------------------------ síň slávy */

async function viewHall(alive) {
  page('slava', loading());
  const d = await get('overall');
  if (!alive()) return;
  page('slava',
    h('div', { class: 'head' }, h('h1', {}, 'Síň slávy')),
    h('div', { class: 'card' },
      d.rows.length ? h('div', { class: 'tablewrap' }, h('table', {},
        h('thead', {}, h('tr', {}, h('th', {}, 'Pořadí'), h('th', {}, 'Hráč'), h('th', { class: 'r' }, 'Zlaté'), h('th', { class: 'r' }, 'Stříbrné'),
          h('th', { class: 'r' }, 'Bronzové'), h('th', { class: 'r' }, 'Dohráno'), h('th', { class: 'r' }, 'Kapitulace'),
          h('th', { class: 'r' }, 'Průměrný čas'), h('th', { class: 'r' }, 'Poplachů na hru'))),
        h('tbody', {}, d.rows.map((r, i) => h('tr', { class: r.user === S.user.name ? 'me' : '' },
          h('td', {}, i + 1 + '.'), h('td', {}, r.user),
          h('td', { class: 'r num' }, r.gold), h('td', { class: 'r num' }, r.silver), h('td', { class: 'r num' }, r.bronze),
          h('td', { class: 'r num' }, r.done), h('td', { class: 'r num' }, r.gaveup),
          h('td', { class: 'r num' }, fmt(r.avg_ms)), h('td', { class: 'r num' }, r.avg_wrong == null ? '–' : String(r.avg_wrong).replace('.', ','))))))
      ) : h('p', { class: 'empty' }, 'Síň slávy čeká na první hrdiny.'),
      h('p', { class: 'small muted', style: { marginTop: '.8rem' } },
        `Medaile se udělují za první tři místa u každého obrazu (v galerii jich visí ${d.puzzles}). `,
        d.mode === 'first' ? 'Počítá se vždy první pokus.' : 'Počítá se nejlepší pokus.')));
}

/* ------------------------------------------------------------------ účet */

function viewAccount() {
  const oldP = h('input', { type: 'password', autocomplete: 'current-password', required: true });
  const newP = h('input', { type: 'password', autocomplete: 'new-password', required: true, minlength: String(MIN_PASS) });
  const sizes = h('div', { class: 'chips' });
  const drawSizes = () => put(sizes, ['Menší', 'Větší', 'Největší'].map((l, i) =>
    h('button', { type: 'button', class: 'chip' + (prefs.size === i ? ' on' : ''), onclick: () => { prefs.size = i; drawSizes(); } }, l)));
  drawSizes();
  const mute = h('input', { type: 'checkbox', checked: !prefs.mute, onchange: e => { prefs.mute = !e.target.checked; } });
  page('ucet',
    h('div', { class: 'head' }, h('h1', {}, S.user.name), S.user.is_admin && h('span', { class: 'badge' }, 'správce')),
    h('div', { class: 'card' }, h('h2', {}, 'Na tomto zařízení'),
      h('h3', {}, 'Velikost písma'), sizes,
      h('p', { style: { marginTop: '1rem' } }, h('label', {}, mute, ' Zvuky při hře')),
      h('p', { class: 'small muted' }, 'Tip: v prohlížeči Edge lze Bystrozraka nainstalovat jako aplikaci (nabídka ⋯ → Aplikace → Nainstalovat tento web jako aplikaci). Dostane vlastní ikonu a okno bez lišt.')),
    h('form', { class: 'card', onsubmit: async e => {
      e.preventDefault();
      try { await api('password', { old: oldP.value, new: newP.value }); toast('Heslo změněno.'); oldP.value = newP.value = ''; } catch (err) { oops(err); }
    } }, h('h2', {}, 'Změna hesla'),
      h('input', { type: 'text', autocomplete: 'username', value: S.user.name, hidden: true }),
      h('label', { class: 'field' }, h('span', {}, 'Stávající heslo'), oldP),
      h('label', { class: 'field' }, h('span', {}, 'Nové heslo'), newP),
      h('div', { class: 'row end' }, h('button', { class: 'btn', type: 'submit' }, 'Změnit heslo'))),
    h('div', { class: 'card row' }, h('span', {}, 'Odchod ze spolku na tomto zařízení'), h('span', { class: 'spacer' }),
      h('button', { class: 'btn', type: 'button', onclick: async () => {
        try { await api('logout'); } catch (e) { /* i tak odhlásit */ }
        S.user = null;
        location.hash = '#/';
        render();
      } }, 'Odhlásit se')));
}

/* ------------------------------------------------------------------ správa */

async function viewAdmin(alive, tab) {
  const tabs = [['hraci', 'Hráči'], ['pravidla', 'Pravidla'], ['gemini', 'Gemini'], ['obrazy', 'Obrazy']];
  const body = h('div', {}, loading());
  page('sprava',
    h('div', { class: 'head' }, h('h1', {}, 'Správa spolku')),
    h('div', { class: 'tabs' }, tabs.map(([k, l]) => h('a', { class: 'chip' + (k === tab ? ' on' : ''), href: '#/sprava/' + k,
      style: { display: 'inline-flex', alignItems: 'center', textDecoration: 'none', color: k === tab ? '' : 'inherit' } }, l))),
    body);
  const show = (...n) => { if (alive()) put(body, ...n); };

  if (tab === 'pravidla') {
    const d = await get('settings');
    const inputs = {};
    const groups = [...new Set(d.settings.map(s => s.group))];
    show(h('form', { onsubmit: async e => {
      e.preventDefault();
      const values = {};
      for (const s of d.settings) values[s.key] = s.type === 'bool' ? inputs[s.key].checked : inputs[s.key].value;
      try { const r = await api('settings_save', { values }); S.cfg = r.cfg; toast('Pravidla uložena.'); } catch (err) { oops(err); }
    } },
      groups.map(g => h('div', { class: 'card' }, h('h2', {}, g), d.settings.filter(s => s.group === g).map(s => {
        let inp;
        if (s.type === 'bool') inp = h('input', { type: 'checkbox', checked: !!s.value });
        else if (s.type === 'select') inp = h('select', {}, Object.entries(s.options).map(([k, l]) => h('option', { value: k, selected: k === s.value }, l)));
        else if (s.type === 'int') inp = h('input', { type: 'number', min: String(s.min), max: String(s.max), step: String(s.step || 1), value: String(s.value), inputmode: 'numeric' });
        else inp = h('input', { type: 'text', value: String(s.value), autocomplete: 'off', spellcheck: 'false' });
        inputs[s.key] = inp;
        return h('label', { class: 'setrow' }, h('span', {}, s.label, s.help && h('small', {}, s.help)), h('span', {}, inp));
      }))),
      h('div', { class: 'row end', style: { marginTop: '1rem' } }, h('button', { class: 'btn primary big', type: 'submit' }, 'Uložit pravidla'))));
    return;
  }

  if (tab === 'gemini') {
    const d = await get('key_status');
    const key = h('input', { type: 'password', autocomplete: 'off', placeholder: 'vložte API klíč', spellcheck: 'false' });
    const out = h('div', {});
    show(h('div', { class: 'card' }, h('h2', {}, 'Gemini API klíč'),
      h('p', {}, d.set ? `Klíč je uložen${d.hint ? ' (končí na …' + d.hint + ')' : ''}.` : 'Klíč zatím není zadán.'),
      h('p', { class: 'small muted' }, 'Klíč se ukládá zašifrovaně na serveru a do prohlížeče se už nikdy nevrací. Získáte jej v Google AI Studiu; generování obrázků vyžaduje účet se zapnutou platbou.'),
      h('form', { class: 'row', onsubmit: async e => {
        e.preventDefault();
        try { await api('key_save', { key: key.value }); S.hasKey = true; toast('Klíč uložen.'); render(); } catch (err) { oops(err); }
      } }, h('div', { style: { flex: '1 1 16rem' } }, key), h('button', { class: 'btn primary', type: 'submit' }, 'Uložit klíč')),
      h('div', { class: 'row', style: { marginTop: '.8rem' } },
        h('button', { class: 'btn', type: 'button', disabled: !d.set, onclick: async e => {
          e.target.disabled = true;
          put(out, h('p', { class: 'muted' }, 'Ptám se u Googlu…'));
          try {
            const r = await api('key_test');
            put(out, 
              h('p', { class: 'note' }, 'Klíč funguje. ', r.current_found ? `Nastavený model „${r.current}“ je k dispozici.` : `Nastavený model „${r.current}“ v nabídce není – vyberte jiný:`),
              h('div', { class: 'chips' }, r.image_models.map(m => h('button', { type: 'button', class: 'chip' + (m === r.current ? ' on' : ''), onclick: async () => {
                try { await api('settings_save', { values: { gemini_image_model: m } }); toast('Model nastaven: ' + m); render(); } catch (err) { oops(err); }
              } }, m))),
              !r.image_models.length && h('p', {}, 'Tento klíč nenabízí žádný model pro obrázky.'));
          } catch (err) { put(out, h('p', { class: 'note err' }, err.message)); }
          e.target.disabled = false;
        } }, 'Otestovat klíč'),
        h('button', { class: 'btn danger', type: 'button', disabled: !d.hint, onclick: async () => {
          if (!confirm('Smazat uložený klíč?')) return;
          try { const r = await api('key_delete'); S.hasKey = r.set; render(); } catch (err) { oops(err); }
        } }, 'Smazat klíč')),
      out,
      h('p', { class: 'small muted', style: { marginTop: '.8rem' } }, `Model pro obrázky: ${d.model} (mění se zde po otestování klíče, nebo v Pravidlech).`)));
    return;
  }

  if (tab === 'obrazy') {
    const d = await get('admin_puzzles');
    const names = { ready: 'visí v galerii', generating: 'rozpracováno', failed: 'nepovedlo se' };
    show(h('div', { class: 'card' }, d.puzzles.length ? h('div', { class: 'tablewrap' }, h('table', {},
      h('thead', {}, h('tr', {}, h('th', {}, 'Obraz'), h('th', {}, 'Stav'), h('th', {}, 'Objednal'), h('th', { class: 'r' }, 'Rozdíly'), h('th', { class: 'r' }, 'Volání Gemini'), h('th', {}))),
      h('tbody', {}, d.puzzles.map(p => h('tr', {},
        h('td', {}, p.title || '#' + p.id, h('div', { class: 'small muted' }, fmtDate(p.created_at)),
          (p.error || p.log.length > 0) && h('details', {}, h('summary', { class: 'small' }, 'Záznam tvorby'), h('pre', {}, [p.error, ...p.log].filter(Boolean).join('\n')))),
        h('td', {}, names[p.status] || p.status), h('td', {}, p.creator || '–'),
        h('td', { class: 'r num' }, p.status === 'ready' ? p.count : `${p.count} / ${p.want}`), h('td', { class: 'r num' }, p.calls),
        h('td', { class: 'r' }, h('button', { class: 'btn danger sm', type: 'button', onclick: async () => {
          if (!confirm(`Smazat „${p.title}“ včetně výsledků?`)) return;
          try { await api('puzzle_delete', { id: p.id }); render(); } catch (err) { oops(err); }
        } }, 'Smazat'))))))) : h('p', { class: 'empty' }, 'Zatím žádné obrazy.')));
    return;
  }

  // Hráči
  const d = await get('users');
  const name = h('input', { type: 'text', maxlength: '24', required: true, autocomplete: 'off' });
  const pass = h('input', { type: 'text', required: true, minlength: String(MIN_PASS), autocomplete: 'off' });
  const adm = h('input', { type: 'checkbox' });
  const act = async (a, body) => { try { await api(a, body); render(); } catch (err) { oops(err); } };
  show(
    h('div', { class: 'card' }, h('div', { class: 'tablewrap' }, h('table', {},
      h('thead', {}, h('tr', {}, h('th', {}, 'Hráč'), h('th', { class: 'r' }, 'Her'), h('th', {}, 'Naposledy'), h('th', {}))),
      h('tbody', {}, d.users.map(u => h('tr', { class: u.id === S.user.id ? 'me' : '' },
        h('td', {}, u.name, ' ', u.is_admin && h('span', { class: 'badge' }, 'správce'), u.disabled && h('span', { class: 'badge live' }, 'pozastaven')),
        h('td', { class: 'r num' }, u.games),
        h('td', {}, u.last_seen ? fmtDate(u.last_seen) : 'ještě nepřišel'),
        h('td', {}, h('div', { class: 'row end' },
          h('button', { class: 'btn sm', type: 'button', onclick: () => {
            const p = prompt(`Nové heslo pro hráče ${u.name} (aspoň ${MIN_PASS} znaků):`);
            if (p) act('user_update', { id: u.id, password: p });
          } }, 'Nové heslo'),
          u.id !== S.user.id && h('button', { class: 'btn sm', type: 'button', onclick: () => act('user_update', { id: u.id, is_admin: !u.is_admin }) }, u.is_admin ? 'Odebrat správu' : 'Udělat správcem'),
          u.id !== S.user.id && h('button', { class: 'btn sm', type: 'button', onclick: () => act('user_update', { id: u.id, disabled: !u.disabled }) }, u.disabled ? 'Obnovit' : 'Pozastavit'),
          u.id !== S.user.id && h('button', { class: 'btn danger sm', type: 'button', onclick: () => {
            if (confirm(`Smazat hráče ${u.name} i s jeho výsledky?`)) act('user_delete', { id: u.id });
          } }, 'Smazat'))))))))),
    h('form', { class: 'card', onsubmit: e => {
      e.preventDefault();
      act('user_add', { name: name.value, password: pass.value, is_admin: adm.checked });
    } }, h('h2', {}, 'Přijmout nového člena'),
      h('div', { class: 'row', style: { alignItems: 'flex-end' } },
        h('label', { class: 'field', style: { flex: '1 1 12rem' } }, h('span', {}, 'Jméno'), name),
        h('label', { class: 'field', style: { flex: '1 1 12rem' } }, h('span', {}, 'Heslo (sdělíte mu ho)'), pass),
        h('label', { class: 'field' }, adm, ' správce'),
        h('div', { class: 'field' }, h('button', { class: 'btn primary', type: 'submit' }, 'Přijmout')))));
}

/* ------------------------------------------------------------------ start */

(async () => {
  try {
    applyBoot(await get('boot'));
    render();
  } catch (e) {
    put(app, h('p', { class: 'loading' }, e.message));
  }
})();
