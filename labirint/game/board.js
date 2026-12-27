// Поле-паутина «Игры лабиринт»: зоны, клетки, связи, шаг рамки. Чистые данные, без DOM.
export const ZONE = {
  1: { name: 'Периферия', size: 16, range: 1, r: 171 },
  2: { name: 'Средний круг', size: 8, range: 2, r: 114 },
  3: { name: 'Ближний круг', size: 4, range: 3, r: 57 },
  4: { name: 'Центр', size: 1, range: 0, r: 0 },
};
export const ZONES = [1, 2, 3, 4];
export const CELL_UNITS = 48; // диаметр клетки в единицах поля 400x400 (12 %)

export const ringDist = (zone, a, b) => {
  const n = ZONE[zone].size;
  const d = Math.abs(a - b);
  return Math.min(d, n - d);
};

// «Рядом» = та же или соседняя по кольцу клетка той же зоны.
export const near = (zone, a, b) => (zone === 4 ? a === b : ringDist(zone, a, b) <= 1);

// Связи из клетки в другую зону: { toZone, toCell, kind: 'gate' | 'thread' | 'jump' }
export function linksFrom(zone, cell) {
  if (zone === 1) {
    const s = Math.floor(cell / 4);
    return [
      { toZone: 2, toCell: 2 * s, kind: 'gate' },
      { toZone: 2, toCell: 2 * s + 1, kind: 'thread' },
    ];
  }
  if (zone === 2) {
    const s = Math.floor(cell / 2); // сектор: клетки 2s и 2s+1
    return [
      { toZone: 3, toCell: Math.floor(cell / 2), kind: 'jump' },
      { toZone: 1, toCell: s, kind: cell % 2 === 0 ? 'gate' : 'thread' },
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

export function linkKind(fromZone, fromCell, toZone, toCell) {
  const l = linksFrom(fromZone, fromCell).find((x) => x.toZone === toZone && x.toCell === toCell);
  return l ? l.kind : null;
}

// Шаг рамки стрелками: Left/Right — сосед по кольцу, Up — внутрь, Down — наружу.
export function stepCursor({ zone, cell }, dir) {
  const n = ZONE[zone].size;
  if (dir === 'left' || dir === 'right') {
    if (n === 1) return { zone, cell };
    return { zone, cell: (cell + (dir === 'right' ? 1 : n - 1)) % n };
  }
  if (dir === 'up') {
    if (zone === 1) return { zone: 2, cell: 2 * Math.floor(cell / 4) };
    if (zone === 2) return { zone: 3, cell: Math.floor(cell / 2) };
    return { zone: 4, cell: 0 };
  }
  if (zone === 4) return { zone: 3, cell: 0 };
  if (zone === 3) return { zone: 2, cell: 2 * cell };
  if (zone === 2) return { zone: 1, cell: 4 * Math.floor(cell / 2) };
  return { zone: 1, cell };
}

// Клетки того же кольца в пределах дальности (без своей).
export function ringTargets(zone, cell) {
  const n = ZONE[zone].size;
  const range = ZONE[zone].range;
  const out = [];
  for (let i = 0; i < n; i++) if (i !== cell && ringDist(zone, cell, i) <= range) out.push(i);
  return out;
}

// Угол клетки в градусах: 0 — верх, по часовой.
export function cellAngle(zone, cell) {
  if (zone === 1) return (cell + 0.5) * 22.5;
  if (zone === 2) return (cell + 0.5) * 45;
  if (zone === 3) return (cell + 0.5) * 90;
  return 0;
}

export const cellKey = (zone, cell) => zone + ':' + cell;
