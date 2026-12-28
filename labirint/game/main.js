
// «Игра лабиринт»: интерфейс, ввод и отрисовка. Правила — rules.js, поле — board.js.
import { ZONE, ZONES, stepCursor, cellAngle } from './board.js';
import {
  SIDE, createGame, byId, at, pairInfo, moveBlock, legalTargets, moveTo, assignPair, endTurn, summary, label, sexSym,
} from './rules.js';

const $ = (id) => document.getElementById(id);
const boardEl = $('board');
const ghost = $('ghost');

let g = createGame();
let scene = 'title';
let cursor = { zone: 1, cell: 0 };
let selected = null;
let cycle = null;
let logs = [];
let held = null, atPos = null;

// ---------- согласование по полу ----------
function sexText(p, male, female) {
  return p.sex === 'm' ? male : female;
}

// ---------- поле: паутина и клетки ----------
const f1 = (n) => n.toFixed(1);

function polar(r, deg) {
  const a = (deg * Math.PI) / 180;
  return [200 + r * Math.sin(a), 200 - r * Math.cos(a)];
}

function thread(parts, r1, r2, deg) {
  const [x1, y1] = polar(r1, deg), [x2, y2] = polar(r2, deg);
  parts.push(`<line x1="${f1(x1)}" y1="${f1(y1)}" x2="${f1(x2)}" y2="${f1(y2)}" class="thread"/>`);
  const rm = (r1 + r2) / 2;

  for (const t of [-2.2, 2.2]) {
    const [tx, ty] = polar(rm, deg + t);
    parts.push(`<circle cx="${f1(tx)}" cy="${f1(ty)}" r="1.4" class="tick"/>`);
  }
}

function webSvg() {
  const p = [];

  for (let k = 0; k < 8; k++) {
    const [x1, y1] = polar(24, k * 45), [x2, y2] = polar(171, k * 45);
    p.push(`<line x1="${f1(x1)}" y1="${f1(y1)}" x2="${f1(x2)}" y2="${f1(y2)}" class="spoke"/>`);
  }

  p.push('<circle cx="200" cy="200" r="171" class="band z1"/><circle cx="200" cy="200" r="114" class="band z2"/><circle cx="200" cy="200" r="57" class="band z3"/>');
  p.push('<circle cx="200" cy="200" r="171" class="ring"/><circle cx="200" cy="200" r="114" class="ring"/><circle cx="200" cy="200" r="57" class="ring"/>');
  p.push('<circle cx="200" cy="200" r="24" class="ctr"/>');

  for (let s = 0; s < 4; s++) thread(p, 24, 33, cellAngle(3, s));
  for (let j = 0; j < 8; j++) thread(p, 81, 90, cellAngle(2, j));

  for (let s = 0; s < 4; s++) {
    const [gx1, gy1] = polar(138, cellAngle(2, 2 * s));
    const [gx2, gy2] = polar(147, cellAngle(2, 2 * s));
    p.push(`<line x1="${f1(gx1)}" y1="${f1(gy1)}" x2="${f1(gx2)}" y2="${f1(gy2)}" class="gate"/>`);
    thread(p, 138, 147, cellAngle(2, 2 * s + 1));
  }

  return `<svg viewBox="0 0 400 400" aria-hidden="true">${p.join('')}</svg>`;
}

const cells = new Map();

function buildBoard() {
  boardEl.innerHTML = webSvg();

  for (const z of ZONES) {
    for (let c = 0; c < ZONE[z].size; c++) {
      const el = document.createElement('div');
      el.className = `cell z${z}`;
      el.dataset.zone = String(z);
      el.dataset.cell = String(c);

      const ang = (cellAngle(z, c) * Math.PI) / 180;
      const rr = ZONE[z].r / 4;

      el.style.left = (50 + rr * Math.sin(ang)).toFixed(2) + '%';
      el.style.top = (50 - rr * Math.cos(ang)).toFixed(2) + '%';
      el.innerHTML = '<div class="tokens"></div>';

      boardEl.appendChild(el);
      cells.set(z + ':' + c, el);
    }
  }
}

const wrapEl = document.querySelector('.board-wrap');

function fitBoard() {
  const w = wrapEl.clientWidth, h = wrapEl.clientHeight;
  if (!w || !h) return;

  const s = Math.max(160, Math.round(Math.min(w, h, 620)));
  boardEl.style.width = boardEl.style.height = s + 'px';
  boardEl.style.setProperty('--s', s + 'px');
}

// ---------- отрисовка ----------
function homeOf(p) {
  for (const o of [1, 2]) {
    const pr = g.pairs[o];
    if (!pr) continue;

    const hit = pr.male === p.id
      ? g.counter[o] >= 1
      : pr.female === p.id ? g.counter[o] >= 2 : false;

    if (hit) return g.counter[o] >= 3 ? 'ready' : 'home';
  }

  return '';
}

function tokenHtml(p) {
  const home = homeOf(p);

  return `<span class="tk s${p.owner}${p.id === selected ? ' sel' : ''}${p.fresh ? ' fresh' : ''}">${sexSym(p.sex)}<i>${p.age}</i>`
    + `${home ? `<b class="home${home === 'ready' ? ' ready' : ''}">⌂</b>` : ''}</span>`;
}

function render() {
  $('hudTurn').innerHTML = `Ход ${g.turn}`;
  $('hudActiveName').innerHTML = SIDE[g.active].name;
  $('hudActive').querySelector('.dot').className = 'dot s' + g.active;
  $('hudPop').innerHTML = g.participants.length;
  $('hudBorn').innerHTML = g.stats.born;
  $('hudRecr').innerHTML = g.stats.recruits;
  document.querySelector('.kit-hud').classList.toggle('hud-off', scene !== 'play');

  const pr = g.pairs[g.active];

  if (!pr) {
    $('pairLine').innerHTML = '<span class="dim">Пара не назначена: выберите участника и нажмите «Пара» (B)</span>';
  } else {
    const info = pairInfo(g, g.active, pr);
    const m = byId(g, pr.male), f = byId(g, pr.female);
    const note = info.ok ? (info.mixed ? ' · смешанная' : '') : ` · ${info.why}`;

   const steps = 3 - g.counter[g.active];
const stepsText = steps === 1 ? 'ход' : steps === 2 || steps === 3 ? 'хода' : 'ходов';

$('pairLine').innerHTML = `Пара ${SIDE[g.active].adj}: ${m ? `♂${m.age}` : '♂—'} + ${f ? `♀${f.age}` : '♀—'} · до нового участника ${steps} ${stepsText}`
  + (note ? `<span class="dim">${note}</span>` : '');
  }

  const tm = new Map();

  if (selected != null) {
    for (const t of legalTargets(g, selected)) {
      tm.set(t.zone + ':' + t.cell, t.kind);
    }
  }

  for (const z of ZONES) {
    for (let c = 0; c < ZONE[z].size; c++) {
      const el = cells.get(z + ':' + c);
      const list = at(g, z, c);

      el.className = `cell z${z}${list.length >= 4 ? ' many' : ''}${cursor.zone === z && cursor.cell === c ? ' cursor' : ''}`;

      const k = tm.get(z + ':' + c);
      if (k) {
        el.classList.add('target', k);
        el.dataset.target = k;
      } else {
        delete el.dataset.target;
      }

      el.firstElementChild.innerHTML = list.map(tokenHtml).join('');
    }
  }

  $('log').innerHTML = logs.slice(0, 3).map((s) => `<li>${s}</li>`).join('');
  $('title').hidden = scene !== 'title';
  $('win').hidden = scene !== 'over';
}

function pushLog(text) {
  logs.unshift(text);
  if (logs.length > 12) logs.length = 12;
}

// ---------- выбор и ход ----------
function cellAt(x, y) {
  const el = document.elementFromPoint(x, y);
  const c = el && el.closest ? el.closest('.cell') : null;

  return c ? { zone: +c.dataset.zone, cell: +c.dataset.cell } : null;
}

function deselect() {
  selected = null;
  cycle = null;
  ghost.hidden = true;
  render();
}

function selectAt(c) {
  const list = at(g, c.zone, c.cell).filter((p) => p.owner === g.active);

  if (!list.length) {
    selected = null;
    cycle = null;
    return;
  }

  const same = cycle && cycle.zone === c.zone && cycle.cell === c.cell;
  const i = same ? (cycle.i + 1) % list.length : 0;

  cycle = { zone: c.zone, cell: c.cell, i };

  const p = list[i];
  selected = p.id;

  const block = moveBlock(g, p);

  if (block) {
    Kit.toast(block, 1800);
    Kit.sfx('error');
  } else {
    Kit.sfx('pickup');
    Kit.haptic('light');
  }
}

function afterChange() {
  if (g.outcome) {
    win();
    return;
  }

  render();
}

function tryMove(zone, cell) {
  const id = selected;
  const p = byId(g, id);
  const res = moveTo(g, id, zone, cell);

  if (res.ok) {
    if (res.kind === 'thread') {
      const entered = sexText(p, 'вошёл', 'вошла');
      const died = sexText(p, 'погиб', 'погибла');

      pushLog(`Ход ${g.turn} · ${SIDE[g.active].name}: ${label(p)} ${entered} на нить и ${died}`);
      Kit.toast(`${label(p)} ${died} на нити`, 2000);
      Kit.sfx('hurt');
      Kit.haptic('heavy');
    } else {
      const what = res.kind === 'ring' ? 'шаг по кольцу' : res.kind === 'gate' ? 'через ворота' : 'прыжок';

      pushLog(`Ход ${g.turn} · ${SIDE[g.active].name}: ${label(p)} — ${what} → ${ZONE[zone].name}`);
      Kit.sfx('drop');
      Kit.haptic('light');
    }

    selected = null;
    cycle = null;
    ghost.hidden = true;
    afterChange();
  } else if (res.cancel) {
    deselect();
  } else {
    Kit.toast(res.why, 2400);
    Kit.sfx('error');
    Kit.haptic('warning');
    render();
  }
}

function tapAt(x, y) {
  const c = cellAt(x, y);
  if (!c) return;

  cursor = c;

  if (selected != null) {
    const p = byId(g, selected);

    if (!p) {
      selected = null;
      render();
      return;
    }

    if (p.zone === c.zone && p.cell === c.cell) {
      deselect();
      return;
    }

    tryMove(c.zone, c.cell);
    return;
  }

  selectAt(c);
  render();
}

function pickOrPlace() {
  if (selected != null) {
    const p = byId(g, selected);

    if (!p) {
      selected = null;
      render();
      return;
    }

    if (p.zone === cursor.zone && p.cell === cursor.cell) {
      deselect();
      return;
    }

    tryMove(cursor.zone, cursor.cell);
    return;
  }

  selectAt(cursor);
  render();
}

function assignPairFromUi() {
  let id = selected;

  if (id == null) {
    const own = at(g, cursor.zone, cursor.cell).filter((p) => p.owner === g.active);
    id = own.length ? own[0].id : null;
  }

  if (id == null) {
    Kit.toast('Сначала выберите своего участника', 2000);
    Kit.sfx('error');
    return;
  }

  const res = assignPair(g, id);

  if (res.ok) {
    Kit.toast(`Пара ${SIDE[g.active].adj}: ♂${res.m.age} + ♀${res.f.age}${res.mixed ? ' (смешанная)' : ''}`, 2200);
    Kit.sfx('confirm');
    Kit.haptic('light');

    pushLog(`Ход ${g.turn} · ${SIDE[g.active].name}: назначена пара ♂${res.m.age} + ♀${res.f.age}`);
  } else {
    Kit.toast(res.why, 2200);
    Kit.sfx('error');
    Kit.haptic('warning');
  }

  render();
}

// ---------- события ----------
function logEvents(ev, turnNo, by) {
  for (const e of ev) {
    if (e.t === 'birth') {
      const action = sexText(e.kid, 'вырос', 'выросла');
	  
	  if(SIDE[e.kid.owner].name=='Алые'){
		  var prinadleznost1 = 'алый';
		  var prinadleznost2 = 'алая';
	  }
	  else{
		  var prinadleznost1 = 'синий';
		  var prinadleznost2 = 'синяя';
		  
	  }
		  var prinadleznost = sexText(e.kid, prinadleznost1, prinadleznost2);

      pushLog(`Ход ${turnNo} · ${SIDE[by].name}: ${action} ${prinadleznost} ${sexSym(e.kid.sex)} (${ZONE[e.kid.zone].name})${e.mixed ? ', жребий' : ''}`);

    } else if (e.t === 'pairBreak') {
      pushLog(`Ход ${turnNo}: рядом с парой ${SIDE[e.owner].adj} кто-то есть — домики сброшены`);

    } else if (e.t === 'pairEnd') {
      pushLog(`Ход ${turnNo}: пара ${SIDE[e.owner].adj} распалась`);

    } else if (e.t === 'birthWait') {
      pushLog(`Ход ${turnNo}: роды ${SIDE[e.owner].adj} отложены — нет свободной клетки`);

    } else if (e.t === 'recruit') {
      const action = sexText(e.p, 'завербован', 'завербована');

      pushLog(`Ход ${turnNo} · ${SIDE[e.owner].name}: ${label(e.p)} ${action} у ${SIDE[e.from].adj}`);

    } else if (e.t === 'depart') {
      const action = sexText(e.p, 'ушёл', 'ушла');

      pushLog(`Ход ${turnNo}: ${label(e.p)} ${action} с поля`);
    }
  }
}

function playEvents(ev) {
  let snd = '';

  for (const e of ev) {
    if (e.t === 'birth') snd = snd || 'coin';
    else if (e.t === 'recruit') snd = snd || 'pickup';
    else if (e.t === 'depart') snd = snd || 'hurt';
  }

  if (snd) Kit.sfx(snd);

  const b = ev.find((e) => e.t === 'birth');
  const r = ev.find((e) => e.t === 'recruit');

  if (b) {
    const action = sexText(b.kid, 'вырос', 'выросла');
    Kit.toast(`${SIDE[b.owner].name}: ${action} ${sexSym(b.kid.sex)}`, 2200);

  } else if (r) {
    const action = sexText(r.p, 'завербован', 'завербована');
    Kit.toast(`${SIDE[r.owner].name}: ${label(r.p)} ${action}`, 2200);

  } else if (ev.some((e) => e.t === 'pairBreak')) {
    Kit.toast('Рядом с парой кто-то есть — домики сброшены', 2200);
  }
}

function doEndTurn() {
  if (scene !== 'play' || g.outcome) return;

  selected = null;
  cycle = null;
  ghost.hidden = true;

  const turnNo = g.turn, by = g.active;
  const ev = endTurn(g);

  logEvents(ev, turnNo, by);
  playEvents(ev);

  if (g.outcome) {
    win();
    return;
  }

  render();

  if (!ev.some((e) => e.t === 'birth' || e.t === 'recruit' || e.t === 'pairBreak')) {
    Kit.toast(`Ход ${SIDE[g.active].adj}`, 1200);
  }

  Kit.sfx('tick');
}

function win() {
  scene = 'over';
  selected = null;
  cycle = null;
  ghost.hidden = true;

  $('winTitle').innerHTML = `${SIDE[g.winner].name}: пара в центре!`;
  $('winText').innerHTML = `Выросли: ${g.stats.born} · вербовок: ${g.stats.recruits} · гибелей на нитях: ${g.stats.deaths} · покинули поле: ${g.stats.departed}.`;

  render();
  Kit.sfx('win');
  Kit.haptic('success');
}

function startGame() {
  g = createGame();
  cursor = { zone: 1, cell: 0 };
  selected = null;
  cycle = null;
  held = null;
  atPos = null;
  logs = [];
  scene = 'play';
  ghost.hidden = true;

  I.reset();
  render();

  Kit.sfx('confirm');
  Kit.toast('Первый ход за алыми участниками!', 4000);
}

// ---------- ввод: Kit.controls('board') + клавиши ----------
buildBoard();
fitBoard();
new ResizeObserver(fitBoard).observe(wrapEl);

const I = Kit.input({ ...Kit.KEYS, end: ['KeyE'], birth: ['KeyB'] });

const C = Kit.controls('board', {
  input: I,
  maxTap: 3000,

  tap: (ev) => {
    if (scene === 'play' && !held) tapAt(ev.x, ev.y);
  },

  drag: (ev) => {
    if (scene !== 'play') return;

    if (!held) held = pickByDrag(ev.x0, ev.y0);

    atPos = { x: ev.x, y: ev.y - (Kit.touch ? 40 : 0) };

    if (held) {
      ghost.style.left = atPos.x + 'px';
      ghost.style.top = atPos.y + 'px';
    }
  },
});

function pickByDrag(x0, y0) {
  const c = cellAt(x0, y0);
  if (!c) return null;

  cursor = c;

  const own = at(g, c.zone, c.cell).filter((p) => p.owner === g.active);
  if (!own.length) {
    render();
    return null;
  }

  const sp = selected != null ? byId(g, selected) : null;

  if (!sp || sp.zone !== c.zone || sp.cell !== c.cell) {
    selected = null;
    cycle = null;
    selectAt(c);
  }

  render();

  const p = byId(g, selected);
  if (!p) return null;

  ghost.innerHTML = tokenHtml(p);
  ghost.hidden = false;

  return { id: p.id };
}

function dropHeld() {
  const h = held;
  held = null;
  ghost.hidden = true;

  if (!h) return;

  const p = byId(g, selected);

  if (!p) {
    selected = null;
    render();
    return;
  }

  const c = atPos ? cellAt(atPos.x, atPos.y) : null;
  if (!c) {
    render();
    return;
  }

  cursor = c;

  if (p.zone === c.zone && p.cell === c.cell) {
    deselect();
    return;
  }

  tryMove(c.zone, c.cell);
}

// Кнопки страницы; вторая рука на экране не мешает клику.
let twoFingers = false;

addEventListener('touchstart', (e) => {
  twoFingers = e.touches.length > 1;
});

addEventListener('touchend', (e) => {
  const t = e.changedTouches[0];
  const b = twoFingers && e.target.closest('button:not(.kit-fs)');

  if (b && b.contains(document.elementFromPoint(t.clientX, t.clientY))) {
    if (e.cancelable) e.preventDefault();
    b.click();
  }
});

const onBtn = (id, fn) => $(id).addEventListener('click', () => {
  Kit.handled();
  fn();
});

onBtn('btnStart', () => {
  if (scene === 'title') startGame();
});

onBtn('btnAgain', () => {
  if (scene === 'over') startGame();
});

onBtn('btnPair', () => {
  if (scene === 'play') assignPairFromUi();
});

onBtn('btnEnd', () => {
  if (scene === 'play') doEndTurn();
});

function update() {
  if (scene === 'title') {
    if (I.pressed('start') || I.pressed('a')) startGame();
    return;
  }

  if (scene === 'over') {
    if (I.pressed('start') || I.pressed('restart')) startGame();
    return;
  }

  if (scene !== 'play') return;

  for (const d of ['left', 'right', 'up', 'down']) {
    if (I.pressed(d)) {
      cursor = stepCursor(cursor, d);
      Kit.haptic('light');
      render();
    }
  }

  if (I.pressed('start') || I.pressed('a')) pickOrPlace();
  if (I.pressed('birth')) assignPairFromUi();
  if (I.pressed('end')) doEndTurn();

  if (held && C.gesture.active === 0) dropHeld();
}

Kit.levels({
  count: 1,
  id: 'game-labyrinth',
  onLoad: () => startGame()
});

Kit.loop(update, () => {}, {
  onHide: () => {
    held = null;
    ghost.hidden = true;
    I.reset();
  }
});

window.__gameWorld = () => ({
  world: summary(g),
  objective: g.stats.born,
  health: 0,
  outcome: g.outcome
});

Kit.probe(() => ({ scene }), { kind: 'board' });
render();
