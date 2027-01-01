// Объединённый файл игры «Лабиринт»
// board.js + rules.js + main.js
// Без import/export.

// ==================================================
// BOARD.JS — поле и связи
// ==================================================

const ZONE = {
  1: { name: 'Периферия', size: 16, range: 1, r: 171 },
  2: { name: 'Средний круг', size: 8, range: 2, r: 114 },
  3: { name: 'Ближний круг', size: 4, range: 3, r: 57 },
  4: { name: 'Центр', size: 1, range: 0, r: 0 },
};

const ZONES = [1, 2, 3, 4];
const CELL_UNITS = 48;

const ringDist = (zone, a, b) => {
  const n = ZONE[zone].size;
  const d = Math.abs(a - b);
  return Math.min(d, n - d);
};

// «Рядом» = та же или соседняя клетка той же зоны.
const near = (zone, a, b) =>
  zone === 4 ? a === b : ringDist(zone, a, b) <= 1;

// Связи между зонами.
function linksFrom(zone, cell) {
  if (zone === 1) {
    const s = Math.floor(cell / 4);

    return [
      { toZone: 2, toCell: 2 * s, kind: 'gate' },
      { toZone: 2, toCell: 2 * s + 1, kind: 'thread' },
    ];
  }

  if (zone === 2) {
    const s = Math.floor(cell / 2);

    return [
      { toZone: 3, toCell: Math.floor(cell / 2), kind: 'jump' },
      {
        toZone: 1,
        toCell: s,
        kind: cell % 2 === 0 ? 'gate' : 'thread'
      },
    ];
  }

  if (zone === 3) {
    return [
      { toZone: 4, toCell: 0, kind: 'jump' },
      { toZone: 2, toCell: 2 * cell, kind: 'jump' },
    ];
  }

  return [];
}

function linkKind(fromZone, fromCell, toZone, toCell) {
  const l = linksFrom(fromZone, fromCell)
    .find(x => x.toZone === toZone && x.toCell === toCell);

  return l ? l.kind : null;
}

// Шаг рамки стрелками.
function stepCursor({ zone, cell }, dir) {
  const n = ZONE[zone].size;

  if (dir === 'left' || dir === 'right') {
    if (n === 1) return { zone, cell };

    return {
      zone,
      cell: (cell + (dir === 'right' ? 1 : n - 1)) % n
    };
  }

  if (dir === 'up') {
    if (zone === 1) {
      return { zone: 2, cell: 2 * Math.floor(cell / 4) };
    }

    if (zone === 2) {
      return { zone: 3, cell: Math.floor(cell / 2) };
    }

    return { zone: 4, cell: 0 };
  }

  if (zone === 4) return { zone: 3, cell: 0 };
  if (zone === 3) return { zone: 2, cell: 2 * cell };
  if (zone === 2) return { zone: 1, cell: 4 * Math.floor(cell / 2) };

  return { zone: 1, cell };
}

// Клетки кольца в пределах дальности.
function ringTargets(zone, cell) {
  const n = ZONE[zone].size;
  const range = ZONE[zone].range;
  const out = [];

  for (let i = 0; i < n; i++) {
    if (i !== cell && ringDist(zone, cell, i) <= range) {
      out.push(i);
    }
  }

  return out;
}

// Угол клетки: 0 — верх, по часовой.
function cellAngle(zone, cell) {
  if (zone === 1) return (cell + 0.5) * 22.5;
  if (zone === 2) return (cell + 0.5) * 45;
  if (zone === 3) return (cell + 0.5) * 90;

  return 0;
}

const cellKey = (zone, cell) => zone + ':' + cell;


// ==================================================
// RULES.JS — игровые правила
// ==================================================

const SIDE = {
  1: { name: 'Алые', adj: 'Алых', acc: 'Алым' },
  2: { name: 'Синие', adj: 'Синих', acc: 'Синим' },
};

const RULE = {
  moves: 2,
  birthAt: 3,
  startAge: 18,
  maxAge: 36,
  pairGap: 7,
  ownToCross: 3
};

const START = [
  { owner: 1, sex: 'm', age: 18, zone: 1, cell: 0, name: 'Яр' },
  { owner: 1, sex: 'f', age: 18, zone: 1, cell: 1, name: 'Яна' },
  { owner: 2, sex: 'm', age: 18, zone: 1, cell: 8, name: 'Лад' },
  { owner: 2, sex: 'f', age: 18, zone: 1, cell: 9, name: 'Лада' },
];

// Имена участников. Имя закрепляется за участником на всю игру.
const NAMES = {
  m: [
    'Яр', 'Лад', 'Мир', 'Рад', 'Дан', 'Лев', 'Бор', 'Рат',
    'Арий', 'Вадим', 'Милан', 'Роман', 'Тимур', 'Эмир', 'Алан',
    'Велес', 'Дарий', 'Елисей', 'Зорян', 'Илья', 'Клим', 'Марс',
    'Назар', 'Орион', 'Руслан', 'Савва', 'Тихон', 'Феликс', 'Яромир'
  ],
  f: [
    'Яна', 'Лада', 'Мира', 'Рада', 'Лея', 'Ася', 'Ника', 'Заря',
    'Алина', 'Арина', 'Веста', 'Дарья', 'Злата', 'Ирина', 'Лилия',
    'Майя', 'Милана', 'Надя', 'Олеся', 'Рада', 'София', 'Таисия',
    'Ульяна', 'Элина', 'Ярина', 'Агата', 'Вера', 'Ева', 'Кира'
  ]
};

function createParticipantName(g, sex) {
  const used = new Set(g.participants.map(p => p.name).filter(Boolean));
  const available = NAMES[sex].filter(name => !used.has(name));

  if (available.length) {
    return available[Math.floor(g.rng() * available.length)];
  }

  // Резерв на случай очень долгой партии: имя остаётся уникальным.
  let number = 2;
  let name = NAMES[sex][0] + number;

  while (used.has(name)) {
    number += 1;
    name = NAMES[sex][0] + number;
  }

  return name;
}

function createGame(rng = Math.random) {
  const g = {
    turn: 1,
    active: 1,
    moves: 0,
    moved: [],
    nextId: 1,
    participants: [],
    pairs: { 1: null, 2: null },
    counter: { 1: 2, 2: 2 },
    stats: {
      born: 0,
      crossings: 0,
      recruits: 0,
      deaths: 0,
      departed: 0
    },
    outcome: '',
    winner: 0,
    rng,
  };

  const ids = START.map(s => {
    const p = {
      id: g.nextId++,
      owner: s.owner,
      sex: s.sex,
      age: s.age,
      zone: s.zone,
      cell: s.cell,
      name: s.name || '',
      fresh: false
    };

    g.participants.push(p);
    return p;
  });

  g.pairs[1] = {
    male: ids[0].id,
    female: ids[1].id
  };

  g.pairs[2] = {
    male: ids[2].id,
    female: ids[3].id
  };

  return g;
}

const byId = (g, id) =>
  g.participants.find(p => p.id === id) || null;

const at = (g, zone, cell) =>
  g.participants.filter(p => p.zone === zone && p.cell === cell);

const ownInZone = (g, owner, zone) =>
  g.participants.filter(p => p.owner === owner && p.zone === zone).length;

const hasForeign = (g, owner, zone) =>
  g.participants.some(p => p.owner !== owner && p.zone === zone);

const sexSym = sex =>
  `<span class="sex-symbol">${sex === 'm' ? '♂' : '♀'}</span>`;

const label = p =>
  p.name
    ? `${p.name} (${ageText(p.age)})`
    : `${sexSym(p.sex)} (${ageText(p.age)})`;

function summary(g) {
  const z = { 1: 0, 2: 0, 3: 0, 4: 0 };
  let ageSum = 0;

  for (const p of g.participants) {
    z[p.zone] += 1;
    ageSum += p.age;
  }

  return {
    turn: g.turn,
    active: g.active,
    moves: g.moves,
    born: g.stats.born,
    crossings: g.stats.crossings,
    recruits: g.stats.recruits,
    deaths: g.stats.deaths,
    departed: g.stats.departed,
    z1: z[1],
    z2: z[2],
    z3: z[3],
    center: z[4],
    ageSum,
  };
}

function pairInfo(g, owner, pair = g.pairs[owner]) {
  if (!pair) {
    return { ok: false, why: 'пара не назначена' };
  }

  const m = byId(g, pair.male);
  const f = byId(g, pair.female);

  if (!m || !f || m.id === f.id) {
    return { ok: false, gone: true, why: 'нет участника' };
  }

  if (m.sex !== 'm' || f.sex !== 'f') {
    return { ok: false, why: 'нужны ♂ и ♀' };
  }

  if (m.zone !== f.zone) {
    return { ok: false, why: 'в разных зонах' };
  }

  if (m.zone === 4) {
    return { ok: false, why: 'в Центре нельзя' };
  }

  if (!near(m.zone, m.cell, f.cell)) {
    return { ok: false, why: 'далеко друг от друга' };
  }

  if (Math.abs(m.age - f.age) > RULE.pairGap) {
    return { ok: false, why: 'разница лет больше 7' };
  }

  const ownM = m.owner === owner;
  const ownF = f.owner === owner;

  if (ownM && ownF) {
    return {
      ok: true,
      mixed: false,
      m,
      f,
      zone: m.zone
    };
  }

  if (ownM !== ownF) {
    if (m.zone !== 2) {
      return {
        ok: false,
        why: 'смешанная пара — только в Среднем круге'
      };
    }

    return {
      ok: true,
      mixed: true,
      m,
      f,
      zone: m.zone
    };
  }

  return {
    ok: false,
    why: 'в паре чужие участники'
  };
}

function moveBlock(g, p) {
  if (!p) return 'Нет участника';

  if (p.owner !== g.active) {
    return `Ходят только ${SIDE[g.active].name.toLowerCase()} участники`;
  }

  if (p.zone === 4) return 'Из Центра хода нет';

  if (g.moved.includes(p.id)) {
    return `${label(p)} уже ходил(а) в этот ход`;
  }

  if (g.moved.length >= RULE.moves) {
    return 'В этот ход уже сделано 2 движения — завершите ход';
  }

  return '';
}

function crossWhy(g, p) {
  const n = ownInZone(g, p.owner, p.zone);

  if (n < RULE.ownToCross) {
    return `Смена зоны: нужно ${RULE.ownToCross} своих в «${ZONE[p.zone].name}» (сейчас ${n})`;
  }

  if (!hasForeign(g, p.owner, p.zone)) {
    return `Смена зоны: нужен чужой участник в «${ZONE[p.zone].name}»`;
  }

  return '';
}

const canCross = (g, p) => !crossWhy(g, p);

function legalTargets(g, id) {
  const p = byId(g, id);

  if (!p || moveBlock(g, p)) return [];

  const out = [];

  for (const c of ringTargets(p.zone, p.cell)) {
    out.push({
      zone: p.zone,
      cell: c,
      kind: 'ring'
    });
  }

  const cross = canCross(g, p);

  for (const l of linksFrom(p.zone, p.cell)) {
    if (l.kind === 'thread') {
      out.push({
        zone: l.toZone,
        cell: l.toCell,
        kind: 'thread'
      });
    } else if (cross) {
      out.push({
        zone: l.toZone,
        cell: l.toCell,
        kind: l.kind
      });
    }
  }

  return out;
}

function removeParticipant(g, p) {
  const i = g.participants.indexOf(p);

  if (i >= 0) {
    g.participants.splice(i, 1);
  }

  for (const o of [1, 2]) {
    const pr = g.pairs[o];

    if (pr && (pr.male === p.id || pr.female === p.id)) {
      g.pairs[o] = null;
      g.counter[o] = 0;
    }
  }
}

function finishMove(g, p) {
  g.moves += 1;
  g.moved.push(p.id);
  checkWin(g);
}

function moveTo(g, id, toZone, toCell) {
  if (g.outcome) {
    return { ok: false, why: 'Партия окончена' };
  }

  const p = byId(g, id);
  const block = moveBlock(g, p);

  if (block) {
    return { ok: false, why: block };
  }

  if (p.zone === toZone) {
    if (p.cell === toCell) {
      return { ok: false, cancel: true };
    }

    if (ringDist(p.zone, p.cell, toCell) > ZONE[p.zone].range) {
      return {
        ok: false,
        why: `Дальность хода в «${ZONE[p.zone].name}» — ${ZONE[p.zone].range}`
      };
    }

    p.cell = toCell;
    finishMove(g, p);

    return { ok: true, kind: 'ring', p };
  }

  const kind = linkKind(p.zone, p.cell, toZone, toCell);

  if (!kind) {
    return { ok: false, why: 'Эти клетки не связаны' };
  }

  if (kind === 'thread') {
    g.moves += 1;
    g.moved.push(p.id);

    removeParticipant(g, p);

    g.stats.deaths += 1;
    checkWin(g);

    return {
      ok: true,
      kind: 'thread',
      died: p
    };
  }

  if (!canCross(g, p)) {
    return {
      ok: false,
      why: crossWhy(g, p)
    };
  }

  p.zone = toZone;
  p.cell = toCell;

  g.stats.crossings += 1;

  finishMove(g, p);

  return { ok: true, kind, p };
}

function assignPair(g, id) {
  if (g.outcome) {
    return { ok: false, why: 'Партия окончена' };
  }

  const p = byId(g, id);

  if (!p) {
    return {
      ok: false,
      why: 'Сначала выберите своего участника'
    };
  }

  if (p.owner !== g.active) {
    return {
      ok: false,
      why: 'Пара — только из своих участников'
    };
  }

  if (p.zone === 4) {
    return {
      ok: false,
      why: 'В Центре пара не нужна'
    };
  }

  const cands = g.participants.filter(q =>
    q.id !== p.id &&
    q.sex !== p.sex &&
    q.zone === p.zone &&
    near(p.zone, p.cell, q.cell) &&
    Math.abs(q.age - p.age) <= RULE.pairGap
  );

  if (!cands.length) {
    return {
      ok: false,
      why: 'Рядом нет подходящего участника для пары: нужен участник другого пола с разницей в возрасте не более 7 лет'
    };
  }

  const own = cands.filter(q => q.owner === p.owner);

  const pool = own.length
    ? own
    : p.zone === 2
      ? cands.filter(q => q.owner !== p.owner)
      : [];

  if (!pool.length) {
    return {
      ok: false,
      why: 'Смешанная пара — только в Среднем круге'
    };
  }

  pool.sort((a, b) =>
    Math.abs(a.age - p.age) - Math.abs(b.age - p.age) ||
    a.id - b.id
  );

  const mate = pool[0];

  const m = p.sex === 'm' ? p : mate;
  const f = p.sex === 'm' ? mate : p;

  const cur = g.pairs[g.active];

  if (cur && cur.male === m.id && cur.female === f.id) {
    return {
      ok: false,
      why: 'Этот участник уже назначен в пару'
    };
  }

  g.pairs[g.active] = {
    male: m.id,
    female: f.id
  };

  g.counter[g.active] = 0;

  return {
    ok: true,
    mixed: m.owner !== f.owner,
    m,
    f
  };
}

function checkWin(g) {
  if (g.outcome) return g.outcome;

  for (const owner of [1, 2]) {
    const ms = g.participants.filter(
      p => p.owner === owner && p.zone === 4 && p.sex === 'm'
    );

    const fs = g.participants.filter(
      p => p.owner === owner && p.zone === 4 && p.sex === 'f'
    );

    for (const m of ms) {
      for (const f of fs) {
        if (Math.abs(m.age - f.age) <= RULE.pairGap) {
          g.outcome = 'win';
          g.winner = owner;
          return g.outcome;
        }
      }
    }
  }

  return g.outcome;
}

function birthCell(g, zone, parentCells) {
  const n = ZONE[zone].size;
  const from = Math.max(...parentCells);

  for (let step = 1; step < n; step++) {
    const c = (from + step) % n;

    if (parentCells.some(pc => near(zone, c, pc))) continue;
    if (at(g, zone, c).length) continue;

    return c;
  }

  return -1;
}

function birthPhase(g, ev, owner) {
  const pair = g.pairs[owner];

  if (!pair) return;

  const info = pairInfo(g, owner, pair);

  if (!info.ok) {
    if (info.gone) {
      g.pairs[owner] = null;
      g.counter[owner] = 0;

      ev.push({
        t: 'pairEnd',
        owner
      });
    } else {
      g.counter[owner] = 0;
    }

    return;
  }

  const { m, f, zone } = info;

  const blocked = g.participants.some(q =>
    q.owner !== owner &&
    q.id !== m.id &&
    q.id !== f.id &&
    q.zone === zone &&
    (
      near(zone, q.cell, m.cell) ||
      near(zone, q.cell, f.cell)
    )
  );

  if (blocked) {
    const had = g.counter[owner] > 0;

    g.counter[owner] = 0;

    if (had) {
      ev.push({
        t: 'pairBreak',
        owner,
        m,
        f
      });
    }

    return;
  }

  g.counter[owner] = Math.min(
    RULE.birthAt,
    g.counter[owner] + 1
  );

  if (g.counter[owner] < RULE.birthAt) return;

  const cell = birthCell(g, zone, [m.cell, f.cell]);

  if (cell < 0) {
    ev.push({
      t: 'birthWait',
      owner
    });

    return;
  }

  const sex = g.rng() < 0.5 ? 'm' : 'f';

  let childOwner = owner;

  if (info.mixed) {
    childOwner = g.rng() < 0.5 ? m.owner : f.owner;
  }

  const kid = {
    id: g.nextId++,
    owner: childOwner,
    sex,
    age: RULE.startAge,
    zone,
    cell,
    name: createParticipantName(g, sex),
    fresh: true
  };

  g.participants.push(kid);
  g.stats.born += 1;
  g.counter[owner] = 0;

  ev.push({
    t: 'birth',
    owner: childOwner,
    by: owner,
    kid,
    mixed: info.mixed
  });
}

function recruitPhase(g, ev, owner) {
  const hasNear = g.participants.some(
    p => p.owner === owner && (p.zone === 3 || p.zone === 4)
  );

  if (!hasNear) return;

  const z3 = g.participants.filter(p => p.zone === 3);
  const take = [];

  for (const t of z3) {
    if (t.owner === owner) continue;

    const mine = z3.filter(
      p => p.owner === owner && near(3, p.cell, t.cell)
    ).length;

    const theirs = z3.filter(
      p => p.owner === t.owner &&
        p.id !== t.id &&
        near(3, p.cell, t.cell)
    ).length;

    if (mine >= theirs + 1) {
      take.push(t);
    }
  }

  for (const t of take) {
    const from = t.owner;

    t.owner = owner;
    g.stats.recruits += 1;

    ev.push({
      t: 'recruit',
      owner,
      from,
      p: t
    });
  }
}

function agingPhase(g, ev, owner) {
  const gone = [];

  for (const p of g.participants) {
    if (p.owner !== owner || p.zone === 4 || p.fresh) continue;

    p.age += 1;

    if (p.age >= RULE.maxAge) {
      gone.push(p);
    }
  }

  for (const p of gone) {
    removeParticipant(g, p);
    g.stats.departed += 1;

    ev.push({
      t: 'depart',
      owner,
      p
    });
  }

  for (const p of g.participants) {
    p.fresh = false;
  }
}

// Конец хода: рождение → вербовка → старение → победа → смена игрока.
function endTurn(g) {
  if (g.outcome) return [];

  const ev = [];
  const owner = g.active;

  birthPhase(g, ev, owner);
  recruitPhase(g, ev, owner);
  agingPhase(g, ev, owner);

  checkWin(g);

  if (!g.outcome) {
    g.active = owner === 1 ? 2 : 1;
    g.turn += 1;
    g.moves = 0;
    g.moved = [];
  }

  return ev;
}

// ==================================================
// MAIN.JS — интерфейс и отрисовка
// ==================================================

const $ = id => document.getElementById(id);
const boardEl = $('board');
const ghost = $('ghost');

let g = createGame();
let scene = 'title';
let cursor = { zone: 1, cell: 0 };
let selected = null;
let cycle = null;
let logs = [];
let held = null;
let atPos = null;

// ---------- согласование по полу ----------
function sexText(p, male, female) {
  return p.sex === 'm' ? male : female;
}

// ---------- поле: паутина и клетки ----------
const f1 = n => n.toFixed(1);

function polar(r, deg) {
  const a = (deg * Math.PI) / 180;

  return [
    200 + r * Math.sin(a),
    200 - r * Math.cos(a)
  ];
}

function thread(parts, r1, r2, deg) {
  const [x1, y1] = polar(r1, deg);
  const [x2, y2] = polar(r2, deg);

  parts.push(
    `<line x1="${f1(x1)}" y1="${f1(y1)}" x2="${f1(x2)}" y2="${f1(y2)}" class="thread"/>`
  );

  const rm = (r1 + r2) / 2;

  for (const t of [-2.2, 2.2]) {
    const [tx, ty] = polar(rm, deg + t);

    parts.push(
      `<circle cx="${f1(tx)}" cy="${f1(ty)}" r="1.4" class="tick"/>`
    );
  }
}

function webSvg() {
  const p = [];

  for (let k = 0; k < 8; k++) {
    const [x1, y1] = polar(24, k * 45);
    const [x2, y2] = polar(171, k * 45);

    p.push(
      `<line x1="${f1(x1)}" y1="${f1(y1)}" x2="${f1(x2)}" y2="${f1(y2)}" class="spoke"/>`
    );
  }

  p.push(
    '<circle cx="200" cy="200" r="171" class="band z1"/><circle cx="200" cy="200" r="114" class="band z2"/><circle cx="200" cy="200" r="57" class="band z3"/>'
  );

  p.push(
    '<circle cx="200" cy="200" r="171" class="ring"/><circle cx="200" cy="200" r="114" class="ring"/><circle cx="200" cy="200" r="57" class="ring"/>'
  );

  p.push(
    '<circle cx="200" cy="200" r="24" class="ctr"/>'
  );

  for (let s = 0; s < 4; s++) {
    thread(p, 24, 33, cellAngle(3, s));
  }

  for (let j = 0; j < 8; j++) {
    thread(p, 81, 90, cellAngle(2, j));
  }

  for (let s = 0; s < 4; s++) {
    const [gx1, gy1] = polar(138, cellAngle(2, 2 * s));
    const [gx2, gy2] = polar(147, cellAngle(2, 2 * s));

    p.push(
      `<line x1="${f1(gx1)}" y1="${f1(gy1)}" x2="${f1(gx2)}" y2="${f1(gy2)}" class="gate"/>`
    );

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

      el.style.left =
        (50 + rr * Math.sin(ang)).toFixed(2) + '%';

      el.style.top =
        (50 - rr * Math.cos(ang)).toFixed(2) + '%';

      el.innerHTML = '<div class="tokens"></div>';

      boardEl.appendChild(el);
      cells.set(z + ':' + c, el);
    }
  }
}

const wrapEl = document.querySelector('.board-wrap');

function fitBoard() {
  const w = wrapEl.clientWidth;
  const h = wrapEl.clientHeight;

  if (!w || !h) return;

  const s = Math.max(
    160,
    Math.round(Math.min(w, h, 620))
  );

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
      : pr.female === p.id
        ? g.counter[o] >= 2
        : false;

    if (hit) {
      return g.counter[o] >= 3 ? 'ready' : 'home';
    }
  }

  return '';
}

function tokenHtml(p) {
  const home = homeOf(p);

  const pairOwners = [1, 2].filter(owner => {
    const pair = g.pairs[owner];
    return pair && (pair.male === p.id || pair.female === p.id);
  });

  let pairClass = '';

  if (pairOwners.length === 1) {
    pairClass = ` pair-s${pairOwners[0]}`;
  } else if (pairOwners.length === 2) {
    pairClass = ' pair-both';
  }

  return `<span class="tk s${p.owner}${pairClass}${p.id === selected ? ' sel' : ''}${p.fresh ? ' fresh' : ''}" title="${p.name || 'Без имени'}, ${ageText(p.age)}"><span class="tk-name">${p.name || '—'}</span>
<span class="tk-info">
  <span class="tk-age">${p.age}</span>
  <span class="tk-sex">${p.sex === 'm' ? '♂' : '♀'}</span>
</span>`
    + `${home ? `<b class="home${home === 'ready' ? ' ready' : ''}">⌂</b>` : ''}</span>`;
}

function render() {
  $('hudTurn').innerHTML = `Ход ${g.turn}`;
  $('hudActiveName').innerHTML = SIDE[g.active].name;

  $('hudActive').querySelector('.dot').className =
    'dot s' + g.active;

  $('hudPop').innerHTML = g.participants.length;
  $('hudBorn').innerHTML = g.stats.born;
  $('hudRecr').innerHTML = g.stats.recruits;

  document.querySelector('.kit-hud')
    .classList.toggle('hud-off', scene !== 'play');

  const pr = g.pairs[g.active];

  if (!pr) {
    $('pairLine').innerHTML =
      '<span class="dim">Пара не назначена: выберите участника и нажмите «Пара» (B)</span>';
  } else {
    const info = pairInfo(g, g.active, pr);
    const m = byId(g, pr.male);
    const f = byId(g, pr.female);

    let status = '';
    let statusClass = 'pair-status';

    if (!info.ok) {
      status = `Новый участник невозможен — ${info.why}`;
      statusClass += ' blocked';

    } else if (info.zone === 3) {
      status = 'Новый участник невозможен — ближний круг';
      statusClass += ' blocked';

    } else {
      const { zone } = info;

      const blocked = g.participants.some(q =>
        q.owner !== g.active &&
        q.id !== m.id &&
        q.id !== f.id &&
        q.zone === zone &&
        (
          near(zone, q.cell, m.cell) ||
          near(zone, q.cell, f.cell)
        )
      );

      if (blocked) {
        status = 'Новый участник невозможен — рядом посторонний';
        statusClass += ' blocked';

      } else {
        const steps = RULE.birthAt - g.counter[g.active];

        if (steps <= 0 && birthCell(g, zone, [m.cell, f.cell]) < 0) {
          status = 'Новый участник невозможен — нет свободного места';
          statusClass += ' blocked';

        } else {
          const word = steps === 1 ? 'ход' : 'хода';
          status = `До нового участника ${steps} ${word}`;
        }
      }
    }

    $('pairLine').innerHTML = `
  <div class="pair-card s${g.active}">
    <div class="pair-heading">
      <span class="pair-team">
        Пара ${SIDE[g.active].adj}
      </span>
      <span class="pair-status ${statusClass.includes('blocked') ? 'blocked' : ''}">
        ${status}
      </span>
    </div>

    <div class="pair-bond">
  <span class="pair-member">
    ${m ? `${m.name} (${ageText(m.age)})` : '—'}
  </span>
  <span class="pair-heart">♥</span>
  <span class="pair-member">
    ${f ? `${f.name} (${ageText(f.age)})` : '—'}
  </span>
</div>

    ${info.ok && info.mixed
      ? '<div class="pair-mixed">Смешанная пара</div>'
      : ''}
  </div>
`;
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
	  
	        el.className =
  `cell z${z}${list.length >= 3 ? ' many' : ''}${cursor.zone === z && cursor.cell === c ? ' cursor' : ''}`;

      const k = tm.get(z + ':' + c);

      if (k) {
        el.classList.add('target', k);
        el.dataset.target = k;
      } else {
        delete el.dataset.target;
      }

      el.firstElementChild.innerHTML =
        list.map(tokenHtml).join('');
    }
  }

  $('log').innerHTML =
    logs.map(s => `<li>${s}</li>`).join('');

  $('title').hidden = scene !== 'title';
  $('win').hidden = scene !== 'over';
}

function pushLog(text) {
  logs.unshift(text);

  if (logs.length > 200) {
    logs.length = 200;
  }
}

function ageText(age) {
  const n = age % 100;
  const last = age % 10;

  if (n >= 11 && n <= 14) return `${age} лет`;
  if (last === 1) return `${age} год`;
  if (last >= 2 && last <= 4) return `${age} года`;

  return `${age} лет`;
}

// ---------- выбор и ход ----------
function cellAt(x, y) {
  const el = document.elementFromPoint(x, y);

  const c = el && el.closest
    ? el.closest('.cell')
    : null;

  return c
    ? {
        zone: +c.dataset.zone,
        cell: +c.dataset.cell
      }
    : null;
}

function deselect() {
  selected = null;
  cycle = null;
  ghost.hidden = true;

  render();
}

function selectAt(c) {
  const list = at(g, c.zone, c.cell)
    .filter(p => p.owner === g.active);

  if (!list.length) {
    selected = null;
    cycle = null;
    return;
  }

  const same =
    cycle &&
    cycle.zone === c.zone &&
    cycle.cell === c.cell;

  const i = same
    ? (cycle.i + 1) % list.length
    : 0;

  cycle = {
    zone: c.zone,
    cell: c.cell,
    i
  };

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

      pushLog(
        `Ход ${g.turn} · ${SIDE[g.active].name}: ${label(p)} ${entered} на нить и ${died}`
      );

      Kit.toast(`${label(p)} ${died} на нити`, 2000);
      Kit.sfx('hurt');
      Kit.haptic('heavy');

    } else {
      const what =
        res.kind === 'ring'
          ? 'шаг по кольцу'
          : res.kind === 'gate'
            ? 'через ворота'
            : 'прыжок';

      pushLog(
        `Ход ${g.turn} · ${SIDE[g.active].name}: ${label(p)} — ${what} → ${ZONE[zone].name}`
      );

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
    const own = at(g, cursor.zone, cursor.cell)
      .filter(p => p.owner === g.active);

    id = own.length ? own[0].id : null;
  }

  if (id == null) {
    Kit.toast('Сначала выберите своего участника', 2000);
    Kit.sfx('error');
    return;
  }

  const res = assignPair(g, id);

  if (res.ok) {
    Kit.toast(
  `Пара ${SIDE[g.active].adj}: ${label(res.m)} ♥ ${label(res.f)}${res.mixed ? ' (смешанная)' : ''}`,
  2200
);

    Kit.sfx('confirm');
    Kit.haptic('light');

    pushLog(
  `Ход ${g.turn} · ${SIDE[g.active].name}: назначена пара ${label(res.m)} ♥ ${label(res.f)}`
);

  } else {
    Kit.toast(res.why, 5200);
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
  const kind = sexText(e.kid, 'новый участник', 'новая участница');

  pushLog(
    `Ход ${turnNo} · ${SIDE[by].name}: ${action} ${kind} ${label(e.kid)} (${ZONE[e.kid.zone].name})${e.mixed ? ', жребий' : ''}`
  );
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
    Kit.toast(`${SIDE[b.owner].name}: ${action} ${label(b.kid)}`, 2200);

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

const I = Kit.input({
  ...Kit.KEYS,
  end: ['KeyE'],
  birth: ['KeyB']
});

const C = Kit.controls('board', {
  input: I,
  maxTap: 3000,

  tap: (ev) => {
    if (scene === 'play' && !held) tapAt(ev.x, ev.y);
  },

  drag: (ev) => {
    if (scene !== 'play') return;

    if (!held) held = pickByDrag(ev.x0, ev.y0);

    atPos = {
      x: ev.x,
      y: ev.y - (Kit.touch ? 40 : 0)
    };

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