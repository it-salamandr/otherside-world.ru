// Правила «Игры лабиринт»: участники, ход, рождение, вербовка, старение, победа. Без DOM.
import { ZONE, ringDist, near, linksFrom, linkKind, ringTargets } from './board.js';

export const SIDE = {
  1: { name: 'Алые', adj: 'Алых', acc: 'Алым' },
  2: { name: 'Синие', adj: 'Синих', acc: 'Синим' },
};
export const RULE = {
  moves: 2,
  birthAt: 3,
  startAge: 18,
  maxAge: 36,
  pairGap: 7,
  ownToCross: 3
};

export const START = [
  { owner: 1, sex: 'm', age: 18, zone: 1, cell: 0, name: 'Яр' },
  { owner: 1, sex: 'f', age: 18, zone: 1, cell: 1, name: 'Яна' },
  { owner: 2, sex: 'm', age: 18, zone: 1, cell: 8, name: 'Лад' },
  { owner: 2, sex: 'f', age: 18, zone: 1, cell: 9, name: 'Лада' },
];

export function createGame(rng = Math.random) {
  const g = {
    turn: 1, active: 1, moves: 0, moved: [], nextId: 1,
    participants: [], pairs: { 1: null, 2: null }, counter: { 1: 2, 2: 2 },
    stats: { born: 0, crossings: 0, recruits: 0, deaths: 0, departed: 0 },
    outcome: '', winner: 0, rng,
  };
  const ids = START.map((s) => {
    const p = { id: g.nextId++, owner: s.owner, sex: s.sex, age: s.age, zone: s.zone, cell: s.cell, name: s.name || '', fresh: false };
    g.participants.push(p);
    return p;
  });
  g.pairs[1] = { male: ids[0].id, female: ids[1].id };
  g.pairs[2] = { male: ids[2].id, female: ids[3].id };
  return g;
}

export const byId = (g, id) => g.participants.find((p) => p.id === id) || null;
export const at = (g, zone, cell) => g.participants.filter((p) => p.zone === zone && p.cell === cell);
export const ownInZone = (g, owner, zone) => g.participants.filter((p) => p.owner === owner && p.zone === zone).length;
export const hasForeign = (g, owner, zone) => g.participants.some((p) => p.owner !== owner && p.zone === zone);
export const sexSym = (sex) => `<span class="sex-symbol">${sex === 'm' ? '♂' : '♀'}</span>`;
export const label = (p) => (p.name ? p.name : sexSym(p.sex) + p.age);

export function summary(g) {
  const z = { 1: 0, 2: 0, 3: 0, 4: 0 };
  let ageSum = 0;
  for (const p of g.participants) { z[p.zone] += 1; ageSum += p.age; }
  return {
    turn: g.turn, active: g.active, moves: g.moves,
    born: g.stats.born, crossings: g.stats.crossings, recruits: g.stats.recruits,
    deaths: g.stats.deaths, departed: g.stats.departed,
    z1: z[1], z2: z[2], z3: z[3], center: z[4], ageSum,
  };
}

// Состояние пары игрока: своя (оба свои) или смешанная (один свой, один чужой, только в Z2).
export function pairInfo(g, owner, pair = g.pairs[owner]) {
  if (!pair) return { ok: false, why: 'пара не назначена' };
  const m = byId(g, pair.male);
  const f = byId(g, pair.female);
  if (!m || !f || m.id === f.id) return { ok: false, gone: true, why: 'нет участника' };
  if (m.sex !== 'm' || f.sex !== 'f') return { ok: false, why: 'нужны ♂ и ♀' };
  if (m.zone !== f.zone) return { ok: false, why: 'в разных зонах' };
  if (m.zone === 4) return { ok: false, why: 'в Центре нельзя' };
  if (!near(m.zone, m.cell, f.cell)) return { ok: false, why: 'далеко друг от друга' };
  if (Math.abs(m.age - f.age) > RULE.pairGap) return { ok: false, why: 'разница лет больше 7' };
  const ownM = m.owner === owner, ownF = f.owner === owner;
  if (ownM && ownF) return { ok: true, mixed: false, m, f, zone: m.zone };
  if (ownM !== ownF) {
    if (m.zone !== 2) return { ok: false, why: 'смешанная пара — только в Среднем круге' };
    return { ok: true, mixed: true, m, f, zone: m.zone };
  }
  return { ok: false, why: 'в паре чужие участники' };
}

// Можно ли сейчас двигать участника (свои, не в Центре, не ходил, лимит 2 движения за ход).
export function moveBlock(g, p) {
  if (!p) return 'Нет участника';
  if (p.owner !== g.active) return `Ходят только ${SIDE[g.active].name.toLowerCase()} участники`;
  if (p.zone === 4) return 'Из Центра хода нет';
  if (g.moved.includes(p.id)) return `${label(p)} уже ходил(а) в этот ход`;
  if (g.moved.length >= RULE.moves) return 'В этот ход уже сделано 2 движения — завершите ход';
  return '';
}

export function crossWhy(g, p) {
  const n = ownInZone(g, p.owner, p.zone);
  if (n < RULE.ownToCross) return `Смена зоны: нужно ${RULE.ownToCross} своих в «${ZONE[p.zone].name}» (сейчас ${n})`;
  if (!hasForeign(g, p.owner, p.zone)) return `Смена зоны: нужен чужой участник в «${ZONE[p.zone].name}»`;
  return '';
}
export const canCross = (g, p) => !crossWhy(g, p);

// Куда можно пойти выбранным участником (для подсветки целей).
export function legalTargets(g, id) {
  const p = byId(g, id);
  if (!p || moveBlock(g, p)) return [];
  const out = [];
  for (const c of ringTargets(p.zone, p.cell)) out.push({ zone: p.zone, cell: c, kind: 'ring' });
  const cross = canCross(g, p);
  for (const l of linksFrom(p.zone, p.cell)) {
    if (l.kind === 'thread') out.push({ zone: l.toZone, cell: l.toCell, kind: 'thread' });
    else if (cross) out.push({ zone: l.toZone, cell: l.toCell, kind: l.kind });
  }
  return out;
}

export function removeParticipant(g, p) {
  const i = g.participants.indexOf(p);
  if (i >= 0) g.participants.splice(i, 1);
  for (const o of [1, 2]) {
    const pr = g.pairs[o];
    if (pr && (pr.male === p.id || pr.female === p.id)) { g.pairs[o] = null; g.counter[o] = 0; }
  }
}

function finishMove(g, p) {
  g.moves += 1;
  g.moved.push(p.id);
  checkWin(g);
}

// Ход участника на клетку (та же зона — шаг по кольцу; другая — ворота, прыжок или нить-гибель).
export function moveTo(g, id, toZone, toCell) {
  if (g.outcome) return { ok: false, why: 'Партия окончена' };
  const p = byId(g, id);
  const block = moveBlock(g, p);
  if (block) return { ok: false, why: block };
  if (p.zone === toZone) {
    if (p.cell === toCell) return { ok: false, cancel: true };
    if (ringDist(p.zone, p.cell, toCell) > ZONE[p.zone].range) {
      return { ok: false, why: `Дальность хода в «${ZONE[p.zone].name}» — ${ZONE[p.zone].range}` };
    }
    p.cell = toCell;
    finishMove(g, p);
    return { ok: true, kind: 'ring', p };
  }
  const kind = linkKind(p.zone, p.cell, toZone, toCell);
  if (!kind) return { ok: false, why: 'Эти клетки не связаны' };
  if (kind === 'thread') {
    g.moves += 1;
    g.moved.push(p.id);
    removeParticipant(g, p);
    g.stats.deaths += 1;
    checkWin(g);
    return { ok: true, kind: 'thread', died: p };
  }
  if (!canCross(g, p)) return { ok: false, why: crossWhy(g, p) };
  p.zone = toZone;
  p.cell = toCell;
  g.stats.crossings += 1;
  finishMove(g, p);
  return { ok: true, kind, p };
}

// Назначить пару выбранному участнику: сосед с минимальной |Δвозраст| (свои — везде, смешанная — только в Z2).
export function assignPair(g, id) {
  if (g.outcome) return { ok: false, why: 'Партия окончена' };
  const p = byId(g, id);
  if (!p) return { ok: false, why: 'Сначала выберите своего участника' };
  if (p.owner !== g.active) return { ok: false, why: 'Пара — только из своих участников' };
  if (p.zone === 4) return { ok: false, why: 'В Центре пара не нужна' };
  const cands = g.participants.filter((q) => q.id !== p.id && q.sex !== p.sex && q.zone === p.zone
    && near(p.zone, p.cell, q.cell) && Math.abs(q.age - p.age) <= RULE.pairGap);
  if (!cands.length) return { ok: false, why: 'Рядом нет подходящего участника для пары: нужен участник другого пола с разницей в возрасте не более 7 лет' };
  const own = cands.filter((q) => q.owner === p.owner);
  const pool = own.length ? own : p.zone === 2 ? cands.filter((q) => q.owner !== p.owner) : [];
  if (!pool.length) return { ok: false, why: 'Смешанная пара — только в Среднем круге' };
  pool.sort((a, b) => Math.abs(a.age - p.age) - Math.abs(b.age - p.age) || a.id - b.id);
  const mate = pool[0];
  const m = p.sex === 'm' ? p : mate;
  const f = p.sex === 'm' ? mate : p;
  const cur = g.pairs[g.active];
  if (cur && cur.male === m.id && cur.female === f.id) return { ok: false, why: 'Этот участник уже назначен в пару' };
  g.pairs[g.active] = { male: m.id, female: f.id };
  g.counter[g.active] = 0;
  return { ok: true, mixed: m.owner !== f.owner, m, f };
}

// Победа: свои ♂ и ♀ в Центре с |Δвозраст| ≤ 7 (после хода и конца хода).
export function checkWin(g) {
  if (g.outcome) return g.outcome;

  for (const owner of [1, 2]) {
    const ms = g.participants.filter(
      (p) => p.owner === owner && p.zone === 4 && p.sex === 'm'
    );
    const fs = g.participants.filter(
      (p) => p.owner === owner && p.zone === 4 && p.sex === 'f'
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
    if (parentCells.some((pc) => near(zone, c, pc))) continue;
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
    if (info.gone) { g.pairs[owner] = null; g.counter[owner] = 0; ev.push({ t: 'pairEnd', owner }); }
    else { g.counter[owner] = 0; }
    return;
  }
  const { m, f, zone } = info;
  const blocked = g.participants.some((q) => q.id !== m.id && q.id !== f.id && q.zone === zone
    && (near(zone, q.cell, m.cell) || near(zone, q.cell, f.cell)));
  if (blocked) {
    const had = g.counter[owner] > 0;
    g.counter[owner] = 0;
    if (had) ev.push({ t: 'pairBreak', owner, m, f });
    return;
  }
  g.counter[owner] = Math.min(RULE.birthAt, g.counter[owner] + 1);
  if (g.counter[owner] < RULE.birthAt) return;
  const cell = birthCell(g, zone, [m.cell, f.cell]);
  if (cell < 0) { ev.push({ t: 'birthWait', owner }); return; }
  const sex = g.rng() < 0.5 ? 'm' : 'f';
  let childOwner = owner;
  if (info.mixed) childOwner = g.rng() < 0.5 ? m.owner : f.owner;
  const kid = { id: g.nextId++, owner: childOwner, sex, age: RULE.startAge, zone, cell, name: '', fresh: true };
  g.participants.push(kid);
  g.stats.born += 1;
  g.counter[owner] = 0;
  ev.push({ t: 'birth', owner: childOwner, by: owner, kid, mixed: info.mixed });
}

function recruitPhase(g, ev, owner) {
  const hasNear = g.participants.some((p) => p.owner === owner && (p.zone === 3 || p.zone === 4));
  if (!hasNear) return;
  const z3 = g.participants.filter((p) => p.zone === 3);
  const take = [];
  for (const t of z3) {
    if (t.owner === owner) continue;
    const mine = z3.filter((p) => p.owner === owner && near(3, p.cell, t.cell)).length;
    const theirs = z3.filter((p) => p.owner === t.owner && p.id !== t.id && near(3, p.cell, t.cell)).length;
    if (mine >= theirs + 1) take.push(t);
  }
  for (const t of take) {
    const from = t.owner;
    t.owner = owner;
    g.stats.recruits += 1;
    ev.push({ t: 'recruit', owner, from, p: t });
  }
}

function agingPhase(g, ev, owner) {
  const gone = [];
  for (const p of g.participants) {
    if (p.owner !== owner || p.zone === 4 || p.fresh) continue;
    p.age += 1;
    if (p.age >= RULE.maxAge) gone.push(p);
  }
  for (const p of gone) {
    removeParticipant(g, p);
    g.stats.departed += 1;
    ev.push({ t: 'depart', owner, p });
  }
  for (const p of g.participants) p.fresh = false;
}

// Конец хода: рождение → вербовка → старение → победа → смена игрока.
export function endTurn(g) {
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
