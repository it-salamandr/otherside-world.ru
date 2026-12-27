// game-kit 1.1.0: global Kit (controls presets, input, pad, twinStick, wheel, aim, halves, gesture, zones, guard, toast, loop, audio, sfx, fx, fx3d, tween, levels, probe v2).
// Classic script, no dependencies; API with signatures: SOURCE.txt beside this file. Page frame classes: kit.css.
(() => {
  'use strict';
  const TAU = Math.PI * 2, DPR_CAP = 2, STICK_R = 60, DEAD = 0.15, doc = document, root = doc.documentElement;
  const el = (tag, cls, parent) => { const e = doc.createElement(tag); e.className = cls; if (parent) parent.append(e); return e; };
  const store = (k, v) => { try { return v === undefined ? localStorage.getItem(k) : localStorage.setItem(k, v); } catch { return null; } };
  const clamp = (v, a, b) => Math.min(b, Math.max(a, v));
  const Kit = { version: '1.1.0', DPR_CAP, taps: 0, kind: null, touch: navigator.maxTouchPoints > 0 || matchMedia('(any-pointer: coarse)').matches };
  const inputs = [], claimers = new Map(), hovers = new Map(), owned = new Map(), worlds = new Set(), worldIds = new Set(), fx3ds = [];
  let pad = null, loop = null, twin = null, aimNow = null, levelsNow = null, touchHint = null, actNow = null, followNow = null, wheelNow = null, flickNow = null;
  if (Kit.touch) root.classList.add('kit-touch');
  // Host, once: Telegram Mini App (launch params), MAX mini app (WebAppData), else a plain browser (incl. TG/MAX in-app browsers).
  const arg = (k) => { try { return new URLSearchParams(location.hash.slice(1)).get(k); } catch { return null; } };
  const sess = (k) => { try { return sessionStorage.getItem(k); } catch { return null; } };
  const tgInit = (() => { try { return JSON.parse(sess('__telegram__initParams') || 'null') || {}; } catch { return {}; } })();
  const TG_VER = arg('tgWebAppVersion') || tgInit.tgWebAppVersion || null;
  const HOST = TG_VER ? 'tg' : arg('WebAppData') || sess('WebAppData') ? 'max' : 'web';
  const IOS = /iP(hone|ad|od)/.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
  const verGE = (v, w) => { const a = String(v).split('.'), b = w.split('.'); for (let i = 0; i < 2; i++) { const d = (+a[i] || 0) - (+b[i] || 0); if (d) return d > 0; } return true; };
  const inFrame = (() => { try { return window.parent !== window; } catch { return true; } })();
  let rid = 0;
  // Raw bridges (no SDK script): Telegram postEvent / iframe postMessage; MAX WebViewHandler / iframe postMessage (st.max.ru max-web-app.js).
  const send = (type, data = {}) => { try {
    if (HOST === 'tg') { const px = window.TelegramWebviewProxy; if (px?.postEvent) px.postEvent(type, JSON.stringify(data)); else if (inFrame) window.parent.postMessage(JSON.stringify({ eventType: type, eventData: data }), '*'); }
    if (HOST === 'max') { if (inFrame) window.parent.postMessage(JSON.stringify({ type, ...data }), '*'); else window.WebViewHandler?.postEvent(type, JSON.stringify(data)); }
  } catch { /* no bridge */ } };
  const maxReq = (type, data = {}) => send(type, { ...data, requestId: 'kit-' + ++rid });   // MAX request-style events carry a requestId
  const stageEl = () => doc.querySelector('.kit-stage') || doc.body;
  const rect = (r) => ({ x: Math.round(r.left), y: Math.round(r.top), w: Math.round(r.width), h: Math.round(r.height) });
  const stageRect = () => rect(stageEl().getBoundingClientRect());
  const inside = (r, x, y) => !!r && x >= r.x && x < r.x + r.w && y >= r.y && y < r.y + r.h;
  const shown = (n) => n.getClientRects().length > 0;
  // Raw offset / radius -> stick vector: length clamped to 1, 15 % dead zone, rescaled so the output never jumps.
  const deadzone = (x, y) => { const m = Math.hypot(x, y), out = m < DEAD ? 0 : (Math.min(m, 1) - DEAD) / (1 - DEAD); return m ? [x / m * out, y / m * out] : [0, 0]; };
  const capture = (e) => { try { e.target.setPointerCapture?.(e.pointerId); } catch { /* synthetic pointer */ } };
  // Probe `handled` counts input callbacks and Kit control handling for game-check G16.
  let handled = 0;
  const hit = (f) => f && ((...a) => { handled++; return f(...a); });
  Kit.handled = () => ++handled;   // own pointer/click handler of the game: call it once per handled input

  // ---- pointers: a kit control claims its pointer (pad, floating stick, aim); every other pointer is a WORLD tap
  // (Kit.taps, input 'any', gestures). UI = targets that are never world taps.
  const UI = 'button,a,input,select,textarea,.kit-pad,[data-kit-own]';
  const claim = (id, h) => owned.set(id, h || null);
  const releaseOwned = (id, event) => {
    const h = owned.get(id);
    owned.delete(id);
    h?.end?.(event);
  };
  addEventListener('pointerdown', (e) => {
    releaseOwned(e.pointerId); worldIds.delete(e.pointerId);
    if (e.button > 0 || e.target.closest?.(UI)) return;
    for (const c of claimers.values()) { const h = c(e); if (h) { claim(e.pointerId, h); e.preventDefault(); return; } }
  }, true);
  addEventListener('pointermove', (e) => { if (e.pointerType === 'mouse' && !owned.has(e.pointerId)) for (const h of hovers.values()) h(e); });
  addEventListener('pointermove', (e) => owned.get(e.pointerId)?.move?.(e), true);
  // The game removed the element under a held finger (event at the document): the stage takes the finger over, else it is let go.
  const adopt = (e) => { const s = stageEl(); try { s.setPointerCapture(e.pointerId); return s.hasPointerCapture(e.pointerId); } catch { return false; } };
  for (const ev of ['pointerup', 'pointercancel', 'lostpointercapture']) addEventListener(ev, (e) => {
    if (ev === 'lostpointercapture' && e.target === doc && owned.get(e.pointerId) && adopt(e)) return;
    releaseOwned(e.pointerId, e);
  }, true);
  addEventListener('pointerdown', (e) => {
    if (owned.has(e.pointerId) || e.button > 0 || e.target.closest?.(UI)) return;
    Kit.taps++; worldIds.add(e.pointerId);
    for (const w of worlds) w.down?.(e);
  });
  addEventListener('pointermove', (e) => { if (worldIds.has(e.pointerId)) for (const w of worlds) w.move?.(e); });
  for (const ev of ['pointerup', 'pointercancel']) addEventListener(ev, (e) => {
    if (worldIds.delete(e.pointerId)) for (const w of worlds) w.up?.(e, ev === 'pointercancel');
  });

  // ---- input: actions from keys, pad and code share one state; pressed/released last until the next loop step
  Kit.KEYS = {
    left: ['ArrowLeft', 'KeyA'], right: ['ArrowRight', 'KeyD'], up: ['ArrowUp', 'KeyW'], down: ['ArrowDown', 'KeyS'],
    a: ['Space'], b: ['KeyX', 'ShiftLeft'], start: ['Enter'], pause: ['KeyP', 'Escape'], restart: ['KeyR'], mute: ['KeyM'],
  };
  const FINGER = /^(f?tap|pad|half|gesture|flick)/;   // press sources that are touches: another finger is another press, another key is not
  Kit.input = (map = Kit.KEYS) => {
    const src = {}, down = new Set(), up = new Set(), codes = {}, ax = { x: 0, y: 0 };
    for (const a in map) for (const c of [].concat(map[a])) (codes[c] ||= []).push(a);
    const I = {
      stick: { x: 0, y: 0 },
      set(a, on, from = 'code') {
        const s = src[a] ||= new Set(), was = s.size > 0, fresh = !was || (FINGER.test(from) && !s.has(from));
        if (on) s.add(from); else s.delete(from);
        if (on && fresh) down.add(a); else if (was && !s.size) up.add(a);
      },
      held: (a) => !!src[a]?.size,
      pressed: (a) => down.has(a),
      released: (a) => up.has(a),
      // Analog direction: the stick when it is off centre, else left/right/up/down, length <= 1.
      axis() {
        ax.x = I.stick.x; ax.y = I.stick.y;
        if (!ax.x && !ax.y) {
          ax.x = I.held('right') - I.held('left'); ax.y = I.held('down') - I.held('up');
          const m = Math.hypot(ax.x, ax.y);
          if (m > 1) { ax.x /= m; ax.y /= m; }
        }
        return ax;
      },
      flush() { down.clear(); up.clear(); },
      reset() {
        for (const a in src) if (src[a].size) { src[a].clear(); up.add(a); }
        I.stick.x = I.stick.y = 0;
      },
    };
    // Enter/Space on a visible button or link reached by Tab or focus(): a fresh press is its own click (`native`), autorepeat never
    // clicks, a key held from the game stays a game key there (its keyup releases it). On one focused by a tap: game keys.
    let tapped = null, native = null;
    const own = (e) => /^(Enter|NumpadEnter|Space)$/.test(e.code) && e.target !== tapped && /^(BUTTON|A)$/.test(e.target.tagName) && e.target.getClientRects().length > 0;
    const key = (e, on) => {
      if (/^(INPUT|TEXTAREA|SELECT)$/.test(e.target.tagName) || (on && (e.metaKey || e.ctrlKey || e.altKey))) return;
      if (e.code === native) { if (!on) native = null; else if (e.repeat) e.preventDefault(); return; }
      if (on && !e.repeat && own(e)) { native = e.code; return; }
      const acts = codes[e.code] || [];
      if (acts.length || own(e)) e.preventDefault();
      if (on && e.repeat) return;
      if (on && !/^(Tab|ShiftLeft|ShiftRight|CapsLock)$/.test(e.code)) down.add('any');   // Shift of Shift+Tab never starts a game
      for (const a of acts) I.set(a, on, e.code);
    };
    addEventListener('keydown', (e) => key(e, true));
    addEventListener('keyup', (e) => key(e, false));
    addEventListener('pointerdown', (e) => { tapped = e.target.closest?.('button,a') || null; });
    worlds.add({ down: () => down.add('any') });   // 1.0.0 bug fixed: stick/aim/pad pointers are no 'any'
    addEventListener('focusin', (e) => { if (e.target !== tapped) tapped = null; });
    addEventListener('blur', () => { native = null; I.reset(); });
    inputs.push(I);
    return I;
  };
  // Stick vector -> input.stick + left/right/up/down past 0.4 (pad stick and floating stick alike).
  const steer = (input, x, y) => {
    input.stick.x = x; input.stick.y = y;
    input.set('left', x < -0.4, 'stick'); input.set('right', x > 0.4, 'stick');
    input.set('up', y < -0.4, 'stick'); input.set('down', y > 0.4, 'stick');
  };

  // ---- pad: stick left, button grid right; mode 'below' = block under the stage (phone landscape: beside it),
  // 'overlay' = over the stage's bottom corners (only the controls take touches)
  Kit.pad = ({ input, stick = 'xy', buttons = [], show = false, parent, mode = 'below', haptic = false, size, hand } = {}) => {
    pad?.off();
    const over = mode === 'overlay';
    const box = el('div', 'kit-pad' + (over ? ' kit-overlay' : '') + (show ? ' kit-show' : '') + (size ? ' kit-size-' + size : ''), parent || (over ? stageEl() : doc.querySelector('.kit-game') || doc.body));
    const sides = [el('div', 'kit-side', box), el('div', 'kit-side', box)], btns = [], drops = [];
    // Captured pointers: stick and buttons work together, a finger sliding off keeps its hold. The stick has one finger (`one`),
    // buttons and the ← → bar take every finger: two thumbs may drum on them.
    const grab = (node, start, end, move, one) => {
      const ids = new Set();
      node.addEventListener('pointerdown', (e) => {
        const id = e.pointerId;
        if (one && ids.size) return;
        ids.add(id); claim(id); handled++;
        try { node.setPointerCapture(id); } catch { /* synthetic pointer */ }
        node.classList.add('is-down'); e.preventDefault(); start(e);
      });
      if (move) node.addEventListener('pointermove', (e) => { if (ids.has(e.pointerId)) move(e); });
      const stop = (id) => { if (!ids.delete(id)) return; if (!ids.size) node.classList.remove('is-down'); end(id); };
      for (const ev of ['pointerup', 'pointercancel', 'lostpointercapture']) node.addEventListener(ev, (e) => stop(e.pointerId));
      drops.push(() => { for (const id of [...ids]) stop(id); });
    };
    let base = null, arrows = null;
    // stick 'lr': one ← → bar, the half under the finger holds left / right (a sliding finger swaps), constant speed.
    if (stick === 'lr') {
      arrows = el('div', 'kit-arrows', sides[0]); sides[0].classList.add('kit-has-arrows');
      el('i', 'kit-arr kit-arr-l', arrows); el('i', 'kit-arr kit-arr-r', arrows);
      const under = new Map();   // finger -> its half, the newest one counts
      let side = null;
      const hold = (s) => {
        if (s === side) return;
        if (side) input.set(side, false, 'arrows');
        if ((side = s)) input.set(s, true, 'arrows');
        arrows.classList.toggle('is-l', s === 'left'); arrows.classList.toggle('is-r', s === 'right');
      };
      const put = (e) => { const r = arrows.getBoundingClientRect(); under.set(e.pointerId, e.clientX < r.left + r.width / 2 ? 'left' : 'right'); hold([...under.values()].pop()); };
      grab(arrows, put, (id) => { under.delete(id); hold([...under.values()].pop() ?? null); }, put);
    } else if (stick) {
      base = el('div', 'kit-stick', sides[0]); sides[0].classList.add('kit-has-stick');
      const knob = el('i', 'kit-knob', base);
      let R = STICK_R;
      const put = (x, y) => { steer(input, x, y); knob.style.transform = `translate(${x * R}px, ${y * R}px)`; };
      const lean = (e) => {
        const r = base.getBoundingClientRect();
        R = r.width / 2;
        put(...deadzone((e.clientX - r.left - R) / R, stick === 'x' ? 0 : (e.clientY - r.top - r.height / 2) / R));
      };
      grab(base, lean, () => put(0, 0), lean, true);
    }
    buttons.forEach((b, i) => {
      const o = typeof b === 'string' ? { a: b } : b, label = String(o.label ?? o.a);
      const tone = o.tone === 'accent' || o.tone === 'danger' ? ' kit-tone-' + o.tone : '';
      const node = el('button', 'kit-btn' + (label.length > 2 ? ' kit-long' : '') + tone, sides[o.side === 'left' && !stick ? 0 : 1]);
      node.type = 'button'; node.dataset.a = o.a; node.dataset.kitBtn = label;
      if (o.icon) { const ic = el('span', 'kit-ico', node); ic.textContent = String(o.icon); ic.setAttribute('aria-hidden', 'true'); }
      el('span', 'kit-lab', node).textContent = label;
      grab(node, (e) => { input.set(o.a, true, `pad${i}-${e.pointerId}`); if (haptic) Kit.haptic('light'); }, (id) => input.set(o.a, false, `pad${i}-${id}`));
      btns.push(node);
    });
    // A px width of the game's own css wins over the button size; without a box the value reads as written ('auto', '100%', '44px').
    box.style.display = 'none';
    for (const n of btns) n.classList.toggle('kit-own', getComputedStyle(n).width.endsWith('px'));
    box.style.display = '';
    for (const s of sides) { const n = s.children.length; s.style.setProperty('--kit-cols', n < 2 ? 1 : n < 5 ? 2 : 3); }
    let now = 'right';
    pad = {
      el: box, stick: base, arrows, buttons: btns, mode,
      // 'left' = buttons left, stick right; a held control lets go before it moves.
      hand(side) { if (side === now) return; now = side; for (const f of drops) f(); box.append(sides[side === 'left' ? 0 : 1]); },
      off() { for (const f of drops) f(); box.remove(); },   // a removed node gets no pointerup: let go first
      // Probe `touch`: a finger held here moves the hero left, back from where the check's keys took it; null = pad hidden.
      hint() {
        const t = base || arrows || btns.find((b) => b.dataset.a === 'left') || btns[0];
        if (!t || !t.offsetWidth) return null;
        const r = t.getBoundingClientRect();
        return { x: Math.round(r.left + r.width * (base ? 0.16 : arrows ? 0.25 : 0.5)), y: Math.round(r.top + r.height / 2) };
      },
      // Union of the visible controls (screen CSS px), null when hidden.
      rect() {
        const rs = [base, arrows, ...btns].filter((n) => n && shown(n)).map((n) => n.getBoundingClientRect());
        if (!rs.length) return null;
        const l = Math.min(...rs.map((r) => r.left)), t = Math.min(...rs.map((r) => r.top));
        return rect({ left: l, top: t, width: Math.max(...rs.map((r) => r.right)) - l, height: Math.max(...rs.map((r) => r.bottom)) - t });
      },
    };
    pad.hand(hand === 'left' ? 'left' : 'right');
    return pad;
  };

  const AIM_DEFAULTS = { preset: 'direct', hand: 'right', sensitivity: 1 };
  const NO_AIM = Object.freeze({ x: 0, y: 0, len: 0 });
  const aimValues = (value, defaults) => {
    const sensitivity = value?.sensitivity;
    return Object.freeze({
      preset: value?.preset === 'direct' || value?.preset === 'relative' ? value.preset : defaults.preset,
      hand: value?.hand === 'left' || value?.hand === 'right' ? value.hand : defaults.hand,
      sensitivity: Number.isFinite(sensitivity) && sensitivity >= 0.5 && sensitivity <= 2 ? sensitivity : defaults.sensitivity,
    });
  };
  const aimPreferences = (options, preset, cancel) => {
    const id = options?.id, key = typeof id === 'string' && /^[a-z0-9][a-z0-9_-]{0,62}$/.test(id) ? `${id}-aim-controls` : null;
    const defaults = aimValues(options?.defaults, { ...AIM_DEFAULTS, preset });
    let saved = null;
    if (key) try { saved = JSON.parse(store(key)); } catch { /* broken local preference */ }
    let value = aimValues(saved, defaults);
    const keep = (next) => {
      value = next; cancel();
      if (key) store(key, JSON.stringify(value));
      return value;
    };
    return { get value() { return value; }, set: (patch) => keep(aimValues({ ...value, ...patch }, defaults)), reset: () => keep(defaults) };
  };

  // ---- aim: direct CSS-point tracking, or a touch vector measured from the first press
  Kit.aim = ({ zone, pointerZone, preferences, when, onStart, onMove, onEnd, onCancel, key = 'aim' } = {}) => {
    const polled = !onStart && !onMove && !onEnd && !onCancel;
    onStart = hit(onStart); onMove = hit(onMove); onEnd = hit(onEnd); onCancel = hit(onCancel);
    const box = () => (typeof zone === 'function' ? zone() : rect((typeof zone === 'string' ? doc.querySelector(zone) : zone || stageEl()).getBoundingClientRect()));
    const pointerBox = (e) => pointerZone ? pointerZone(e) : box();
    let origin = null, direction = NO_AIM;
    const A = {
      x: 0, y: 0, active: false, has: false, show: false, touch: false, id: null, rect: box, mode: 'direct', firing: false,
      direction: () => direction,
      point() { if (A.has) return { x: A.x, y: A.y }; const r = box(); return { x: r.x + r.w / 2, y: r.y + r.h / 2 }; },
      view: (V) => { const p = A.point(); return V.toView(p.x, p.y); },
      // Unit vector + distance from a screen point (e.g. V.toScreen of the hero) to the aim point.
      from(x, y) { const p = A.point(), dx = p.x - x, dy = p.y - y, l = Math.hypot(dx, dy); return { x: l ? dx / l : 0, y: l ? dy / l : 0, len: l }; },
    };
    const set = (e) => {
      A.x = e.clientX; A.y = e.clientY; A.has = true; A.touch = e.pointerType !== 'mouse';
      const prefs = preferences?.();
      A.mode = origin && A.touch && prefs?.preset === 'relative' ? 'relative' : 'direct';
      if (A.mode === 'relative') {
        const scale = prefs.sensitivity / STICK_R;
        const [x, y] = deadzone((A.x - origin.x) * scale, (A.y - origin.y) * scale);
        const len = Math.hypot(x, y);
        direction = len ? { x: x / len, y: y / len, len } : NO_AIM;
      }
      A.firing = A.active && (A.mode === 'direct' || direction.len > 0);
      A.show = A.firing || !A.touch;
      if (polled && A.firing && !origin.counted) {
        origin.counted = true;
        handled++;
      }
    };
    claimers.set(key, (e) => {
      if (A.id !== null || (when && !when()) || !inside(pointerBox(e), e.clientX, e.clientY)) return null;
      origin = { x: e.clientX, y: e.clientY, counted: false };
      A.id = e.pointerId; A.active = true; set(e); capture(e); onStart?.(A, e);
      return { move: (ev) => { set(ev); onMove?.(A, ev); }, end: (ev) => {
        origin = null; direction = NO_AIM;
        A.id = null; A.active = A.firing = false; A.show = !A.touch;
        (ev?.type === 'pointerup' ? onEnd : onCancel)?.(A, ev);
      } };
    });
    hovers.set(key, (e) => { if (A.id === null && inside(pointerBox(e), e.clientX, e.clientY)) { set(e); onMove?.(A, e); } });
    return (aimNow = A);
  };

  // ---- twinStick: independent floating move and aim pointers
  Kit.twinStick = ({ input, aim = true, split = 0.5, top = 0, radius = STICK_R, show = false, mouse: byMouse = true, when,
    onAim, onRelease, onCancel, preferences, relativeTop = 0.5 } = {}) => {
    twin?.off();
    const stage = stageEl(), full = () => rect(stage.getBoundingClientRect());
    const low = Number.isFinite(relativeTop) ? clamp(relativeTop, 0, 0.75) : 0.5;
    const box = (moving, mouse = false) => {
      const r = full(), prefs = mouse ? AIM_DEFAULTS : preferences?.() ?? AIM_DEFAULTS;
      const moveOnLeft = prefs.hand === 'right', left = moving === moveOnLeft;
      const heightCut = moving ? top : prefs.preset === 'relative' ? low : 0;
      const moveWidth = Math.round(r.w * split), cut = Math.round(r.h * heightCut);
      const boundary = moveOnLeft ? moveWidth : r.w - moveWidth;
      return { x: r.x + (left ? 0 : boundary), y: r.y + cut, w: left ? boundary : r.w - boundary, h: r.h - cut };
    };
    const size = radius * 2, base = el('div', 'kit-float kit-idle' + (show ? ' kit-show' : ''), stage), knob = el('i', 'kit-knob', base);
    base.style.width = base.style.height = size + 'px';
    const M = { x: 0, y: 0, ox: 0, oy: 0, active: false, id: null };
    const ghost = (mouse) => {
      const r = box(true, mouse), edge = Math.min(r.w / 2, size * 0.75 + 12);
      const x = !mouse && preferences?.().hand === 'left' ? r.w - edge : edge;
      return { x: r.x + x, y: r.y + r.h - size * 0.75 - 12 };
    };
    const place = (cx, cy) => { const s = stage.getBoundingClientRect(); base.style.transform = `translate(${cx - s.left - size / 2}px, ${cy - s.top - size / 2}px)`; };
    const put = (x, y) => { M.x = x; M.y = y; steer(input, x, y); knob.style.transform = `translate(${x * radius}px, ${y * radius}px)`; };
    const idle = () => { const g = ghost(); place(g.x, g.y); base.classList.add('kit-idle'); };
    claimers.set('twin', (e) => {
      const mouse = e.pointerType === 'mouse';
      if (M.id !== null || (mouse && !byMouse) || (when && !when()) || !inside(box(true, mouse), e.clientX, e.clientY)) return null;
      // A touch on the idle ghost keeps its centre (a held finger steers at once), elsewhere the stick appears under the thumb.
      const g = ghost(mouse), onGhost = Math.hypot(e.clientX - g.x, e.clientY - g.y) <= size / 2;
      M.id = e.pointerId; M.active = true; M.ox = onGhost ? g.x : e.clientX; M.oy = onGhost ? g.y : e.clientY; handled++;
      base.classList.remove('kit-idle', 'kit-off'); place(M.ox, M.oy); capture(e);
      const move = (ev) => {
        let dx = ev.clientX - M.ox, dy = ev.clientY - M.oy;
        const m = Math.hypot(dx, dy);
        if (m > radius) { M.ox = ev.clientX - dx / m * radius; M.oy = ev.clientY - dy / m * radius; place(M.ox, M.oy); dx = dx / m * radius; dy = dy / m * radius; }
        put(...deadzone(dx / radius, dy / radius));
      };
      move(e);
      return { move, end: () => { M.id = null; M.active = false; put(0, 0); idle(); } };
    });
    if (!aim) { claimers.delete('twin-aim'); hovers.delete('twin-aim'); }
    const aimZone = () => box(false);
    const A = aim ? Kit.aim({ zone: aimZone, pointerZone: (e) => box(false, e.pointerType === 'mouse'), preferences,
      when, onStart: onAim, onMove: onAim, onEnd: onRelease, onCancel, key: 'twin-aim' }) : null;
    let bounds = full();
    const resize = window.ResizeObserver && new ResizeObserver(() => T.layout());
    const T = twin = {
      el: base, move: M, aim: A, zones: () => ({ pad: box(true), aim: A ? aimZone() : null }),
      hint() {
        if (!shown(base)) return null;
        const g = ghost(), offset = preferences?.().hand === 'left' ? size * 0.34 : -size * 0.34;
        return { x: Math.round(g.x + offset), y: Math.round(g.y) };
      },
      cancel() { releaseOwned(M.id); releaseOwned(A?.id); idle(); },
      off() { T.cancel(); resize?.disconnect(); base.remove(); },
      layout(force = false) {
        const next = full(), changed = next.x !== bounds.x || next.y !== bounds.y || next.w !== bounds.w || next.h !== bounds.h;
        bounds = next;
        if (force || changed) T.cancel();
      },
      sync() {
        let off = false;
        try { off = !!when && !when(); } catch { /* game state not built yet */ }
        if (off && (M.active || A?.active)) T.cancel();
        base.classList.toggle('kit-off', off);
      },
    };
    resize?.observe(stage);
    Kit.zones();
    idle(); twin.sync();
    return twin;
  };
  const cancelAim = () => { if (twin) twin.cancel(); else releaseOwned(aimNow?.id); };
  for (const event of ['blur', 'pagehide']) addEventListener(event, cancelAim);
  const cancelField = () => { followNow?.cancel(); actNow?.cancel(); wheelNow?.cancel(); };
  for (const event of ['blur', 'pagehide']) addEventListener(event, cancelField);

  // ---- gesture: world pointers only -> tap / swipe / drag with direction and velocity (CSS px, px/s)
  const gestureOf = ({ el: area, tap, swipe, drag, end, slop = 10, minSwipe = 30, minSpeed = 300, maxTap = 300 } = {}) => {
    const live = new Map(), G = { last: null, active: 0 };
    const dirOf = (dx, dy) => (Math.abs(dx) >= Math.abs(dy) ? (dx >= 0 ? 'right' : 'left') : (dy >= 0 ? 'down' : 'up'));
    const info = (p, e) => {
      const now = e.timeStamp, s = p.trail.find((q) => now - q.t <= 100) || p.trail[p.trail.length - 1], dt = Math.max(now - s.t, 1) / 1000;
      const vx = (e.clientX - s.x) / dt, vy = (e.clientY - s.y) / dt, dx = e.clientX - p.x0, dy = e.clientY - p.y0;
      return { id: e.pointerId, x: e.clientX, y: e.clientY, x0: p.x0, y0: p.y0, dx, dy, vx, vy, speed: Math.hypot(vx, vy), dir: dirOf(dx, dy), ms: now - p.t0 };
    };
    const W = {
      down(e) {
        if (area && !area.contains(e.target)) return;
        live.set(e.pointerId, { x0: e.clientX, y0: e.clientY, t0: e.timeStamp, dragging: false, trail: [{ x: e.clientX, y: e.clientY, t: e.timeStamp }] });
        G.active = live.size;
      },
      move(e) {
        const p = live.get(e.pointerId);
        if (!p) return;
        p.trail.push({ x: e.clientX, y: e.clientY, t: e.timeStamp });
        if (p.trail.length > 8) p.trail.shift();
        if (!p.dragging && Math.hypot(e.clientX - p.x0, e.clientY - p.y0) >= slop) p.dragging = true;
        if (!p.dragging) return;
        const g = info(p, e);
        drag?.(G.last = { type: 'drag', ...g });
        // Swipe fires DURING the move (runner lanes feel instant), once per touch.
        if (swipe && !p.swiped && Math.hypot(g.dx, g.dy) >= minSwipe && g.speed >= minSpeed) { p.swiped = true; swipe(G.last = { type: 'swipe', ...g }); }
      },
      up(e, cancel) {
        const p = live.get(e.pointerId);
        if (!p) return;
        live.delete(e.pointerId); G.active = live.size;
        if (cancel || p.swiped) return;
        const g = info(p, e), dist = Math.hypot(g.dx, g.dy);
        if (dist < slop && g.ms <= maxTap) tap?.(G.last = { type: 'tap', ...g });
        else if (dist >= minSwipe && g.speed >= minSpeed) swipe?.(G.last = { type: 'swipe', ...g });
        else if (p.dragging) end?.(G.last = { type: 'end', ...g });
      },
    };
    worlds.add(W);
    G.off = () => worlds.delete(W);
    return G;
  };
  Kit.gesture = (o = {}) => gestureOf({ ...o, tap: hit(o.tap), swipe: hit(o.swipe), drag: hit(o.drag), end: hit(o.end) });

  // ---- zones: thumb zones of the viewport + the kit's control rects (screen CSS px), recomputed on resize/rotate
  const Z = { thumbL: null, thumbR: null, landscape: false, aim: null, pad: null, hud: [], btn: [], fs: null }, zoneFns = new Map();
  let zoneRaf = 0, zoneOn = false;
  const label = (n) => (n.dataset.kitBtn || n.getAttribute('aria-label') || n.textContent || '').trim().replace(/\s+/g, ' ');
  const compute = () => {
    const W = innerWidth, H = innerHeight, land = W > H;
    Z.landscape = land;
    Z.thumbL = land ? rect({ left: 0, top: H * 0.3, width: W * 0.3, height: H * 0.7 }) : rect({ left: 0, top: H * 0.6, width: W * 0.5, height: H * 0.4 });
    Z.thumbR = { ...Z.thumbL, x: W - Z.thumbL.x - Z.thumbL.w };
    const tz = twin?.zones();
    Z.aim = tz?.aim || (aimNow ? aimNow.rect() : null);
    Z.pad = tz?.pad || pad?.rect() || null;
    Z.hud = [...doc.querySelectorAll('.kit-hud,[data-kit-hud]')].filter(shown).map((n) => rect(n.getBoundingClientRect()));
    Z.btn = [...doc.querySelectorAll('.kit-game button:not(.kit-fs),[data-kit-btn]')].filter(shown).map((n) => ({ label: label(n), rect: rect(n.getBoundingClientRect()) }));
    const fb = doc.querySelector('.kit-fs');
    Z.fs = fb && shown(fb) ? rect(fb.getBoundingClientRect()) : null;
    return Z;
  };
  const changed = (event) => {
    const rotated = event?.type === 'orientationchange' || event?.type === 'change';
    if (twin) twin.layout(rotated);
    else if (rotated || event?.type === 'resize') cancelAim();
    cancelAnimationFrame(zoneRaf); zoneRaf = requestAnimationFrame(() => { compute(); for (const f of zoneFns.values()) f(Z); });
  };
  // Kit.zones(onChange?) -> Z, fresh; onChange(Z) after every resize/rotate.
  Kit.zones = (fn) => {
    if (fn) zoneFns.set(fn, fn);
    if (!zoneOn) {
      zoneOn = true;
      addEventListener('resize', changed); addEventListener('orientationchange', changed);
      screen.orientation?.addEventListener?.('change', changed);
      if (window.ResizeObserver) new ResizeObserver(changed).observe(root);
    }
    return compute();
  };

  // ---- suppress: no context menu, long-press callout, text selection, double-tap or pinch zoom (form fields keep theirs). Double-tap
  // zoom is off by `touch-action` in kit.css: a cancelled touchend would swallow the click of every second quick tap
  let quiet = false;
  Kit.suppress = () => {
    if (quiet) return;
    quiet = true; root.classList.add('kit-suppress'); Kit.guard();   // swipe-to-close off: Kit.guard host setup
    const field = (e) => !!e.target.closest?.('input,textarea,select,[contenteditable]');
    for (const ev of ['contextmenu', 'selectstart', 'dragstart']) addEventListener(ev, (e) => { if (!field(e)) e.preventDefault(); });
    addEventListener('touchmove', (e) => { if (e.touches.length > 1 && e.cancelable) e.preventDefault(); }, { passive: false });
    // A window (.kit-over) that opens under a finger never gets the click of that press; keys, code and presses in the window pass.
    let outside = false;
    addEventListener('pointerdown', (e) => { outside = !e.target.closest?.('.kit-over'); }, true);
    addEventListener('click', (e) => {
      const stray = outside && e.isTrusted && e.detail > 0 && e.target.closest?.('.kit-over');
      outside = false;
      if (stray) { e.preventDefault(); e.stopImmediatePropagation(); }
    }, true);
    for (const ev of ['gesturestart', 'gesturechange', 'dblclick']) addEventListener(ev, (e) => e.preventDefault(), { passive: false });
    addEventListener('wheel', (e) => { if (e.ctrlKey) e.preventDefault(); }, { passive: false });
  };

  // ---- toast: one short status line over the game; never takes touches, never pauses
  let toastEl = null, toastT = 0;
  Kit.toast = (text, ms = 2000) => {
    if (!toastEl) { toastEl = el('div', 'kit-toast', doc.querySelector('.kit-game') || doc.body); toastEl.setAttribute('role', 'status'); }
    toastEl.textContent = text; toastEl.classList.add('kit-on');
    clearTimeout(toastT); toastT = setTimeout(() => { toastEl.classList.remove('kit-on'); toastEl.textContent = ''; }, ms);
    return toastEl;
  };

  // ---- guard: an edge swipe / back keeps the game (toast «Ещё раз — выход», the next back within 2 s leaves), fullscreen corner button
  const BACK_MS = 2000, BACK_TEXT = 'Ещё раз — выход', FS_IN = 'M4 9V4h5M15 4h5v5M20 15v5h-5M9 20H4v-5', FS_OUT = 'M9 4v5H4M20 9h-5V4M15 20v-5h5M4 15h5v5';
  const GS = { on: false, host: HOST, fs: false, armed: false, orientation: null, button: true, back: true };
  // Launched fullscreen (Telegram launch param): the first icon tap exits.
  let warnAt = -1e9, fsBtn = null, fsOn = HOST === 'tg' && !!(arg('tgWebAppFullscreen') || tgInit.tgWebAppFullscreen), fsDown = null, watcher = null;
  let hostDone = false, startQueued = false;
  // Back on TG/MAX: first press warns, a second within BACK_MS closes the mini app.
  const backPressed = (close) => { const t = performance.now(); if (t - warnAt < BACK_MS) { send(close); return; } warnAt = t; Kit.toast(BACK_TEXT, BACK_MS); };
  // Web: a popped guard entry or a fired CloseWatcher warns once; it re-arms on the next tap, so the next back leaves.
  const leaveTry = () => { GS.armed = false; warnAt = performance.now(); Kit.toast(BACK_TEXT, BACK_MS); };
  const useHistory = HOST === 'web' && (IOS || !window.CloseWatcher);
  const arm = () => {
    if (!GS.on || GS.armed || HOST !== 'web') return;
    if (!useHistory) { try { watcher = new CloseWatcher(); watcher.onclose = () => { watcher = null; leaveTry(); }; GS.armed = true; } catch { /* no activation */ } return; }
    if (!history.state?.kitGuard) history.pushState({ kitGuard: 1 }, '');
    GS.armed = true;
  };
  const fsCan = () => (HOST === 'tg' ? verGE(TG_VER, '8.0') : HOST === 'web' && !!(doc.fullscreenEnabled || doc.webkitFullscreenEnabled));
  const fsEl = () => doc.fullscreenElement || doc.webkitFullscreenElement || null;
  const fsPaint = () => {
    if (!fsBtn) return;
    fsBtn.classList.toggle('kit-fs-x', fsOn); fsBtn.querySelector('path').setAttribute('d', fsOn ? FS_OUT : FS_IN);
    fsBtn.setAttribute('aria-label', fsOn ? 'Выйти из полноэкранного режима' : 'На весь экран');
  };
  const fsToggle = () => {
    if (HOST === 'tg') return send(fsOn ? 'web_app_exit_fullscreen' : 'web_app_request_fullscreen');
    try {
      if (fsEl()) return (doc.exitFullscreen || doc.webkitExitFullscreen)?.call(doc)?.catch?.(() => {});
      (root.requestFullscreen ? root.requestFullscreen({ navigationUI: 'hide' }) : root.webkitRequestFullscreen?.())?.catch?.(() => {});
    } catch { /* refused */ }
  };
  const fsChange = () => {
    fsOn = !!fsEl(); fsPaint();   // leaving fullscreen (Esc, system back) is no leave attempt
    if (fsOn && GS.orientation) screen.orientation?.lock?.(GS.orientation)?.catch?.(() => {});
  };
  const fsMake = () => {
    if (fsBtn || !GS.button || !fsCan()) return;
    fsBtn = el('button', 'kit-fs', doc.querySelector('.kit-game') || doc.body); fsBtn.type = 'button';
    fsBtn.innerHTML = '<svg viewBox="0 0 24 24" aria-hidden="true"><path fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg>';
    // One tap = down + up on the button, finger still, no game pointer held; never a world tap.
    fsBtn.addEventListener('pointerdown', (e) => { e.stopPropagation(); fsDown = owned.size || worldIds.size ? null : { id: e.pointerId, x: e.clientX, y: e.clientY }; });
    fsBtn.addEventListener('pointerup', (e) => {
      e.stopPropagation();
      const d = fsDown; fsDown = null;
      if (d && d.id === e.pointerId && Math.hypot(e.clientX - d.x, e.clientY - d.y) < 12 && !owned.size && !worldIds.size) fsToggle();
    });
    fsBtn.addEventListener('pointercancel', () => { fsDown = null; });
    fsBtn.addEventListener('click', (e) => { e.stopPropagation(); if (e.detail === 0) fsToggle(); });   // keyboard Enter/Space
    root.classList.add('kit-fs-on'); GS.fs = true; fsPaint(); Kit.zones();
  };
  const fsDrop = () => { fsBtn?.remove(); fsBtn = null; GS.fs = false; root.classList.remove('kit-fs-on'); };
  const inset = (s, c) => { for (const k of ['top', 'right', 'bottom', 'left']) root.style.setProperty('--kit-inset-' + k, ((+s?.[k] || 0) + (+c?.[k] || 0)) + 'px'); };
  // Back guard on/off: TG/MAX closing confirmation + Back button, web arming (history entry or CloseWatcher on the next tap).
  const backSet = (on) => {
    if (on === GS.on) return;
    GS.on = on; root.classList.toggle('kit-guard', on);
    if (HOST === 'tg') { send('web_app_setup_closing_behavior', { need_confirmation: on }); send('web_app_setup_back_button', { is_visible: on }); GS.armed = on; }
    if (HOST === 'max') { send('WebAppSetupClosingBehavior', { needConfirmation: on }); send('WebAppSetupBackButton', { isVisible: on }); GS.armed = on; }
    if (HOST === 'web') { if (!on) { watcher?.destroy?.(); watcher = null; GS.armed = false; } else if (useHistory && history.state?.kitGuard) GS.armed = true; }
  };
  const hostSetup = () => {
    if (hostDone) return;
    hostDone = true;
    if (HOST === 'tg') {
      const T = window.Telegram ||= {}, W = T.WebView ||= {}, prev = W.receiveEvent;
      let safe = null, content = null;
      const on = (type, d) => {
        if (type === 'back_button_pressed' && GS.on) backPressed('web_app_close');
        if (type === 'fullscreen_changed') { fsOn = !!d?.is_fullscreen; fsPaint(); }
        if (type === 'fullscreen_failed') { if (d?.error === 'ALREADY_FULLSCREEN') { fsOn = true; fsPaint(); } else if (d?.error === 'UNSUPPORTED') fsDrop(); }
        if (type === 'safe_area_changed') { safe = d; inset(safe, content); }
        if (type === 'content_safe_area_changed') { content = d; inset(safe, content); }
      };
      W.receiveEvent = (type, d) => { try { on(type, d); } catch { /* bad payload */ } return prev?.call(W, type, d); };
      addEventListener('message', (e) => { let m = null; try { m = JSON.parse(e.data); } catch { return; } if (inFrame && e.source === window.parent && m?.eventType) on(m.eventType, m.eventData); });
      if (verGE(TG_VER, '7.7')) send('web_app_setup_swipe_behavior', { allow_vertical_swipe: false });
      backSet(GS.back);
      if (verGE(TG_VER, '8.0')) { send('web_app_request_safe_area'); send('web_app_request_content_safe_area'); }
    }
    if (HOST === 'max') {
      // MAX native answers through window.WebApp.sendEvent(type, json) (max-web-app.js); chained when the SDK is loaded.
      const W = window.WebApp ||= {}, prev = W.sendEvent;
      const on = (type) => { if (type === 'WebAppBackButtonPressed' && GS.on) backPressed('WebAppClose'); };
      W.sendEvent = function (type, json) { try { on(type); } catch { /* bad payload */ } return prev?.call(this, type, json); };
      addEventListener('message', (e) => { let m = null; if (!/^https:\/\/.*\.(?:max|oneme)\.ru$/.test(e.origin)) return; try { m = JSON.parse(e.data); } catch { return; } if (m?.type) on(m.type); });
      maxReq('WebAppSetupSwipesBehavior', { allowVerticalSwipes: false });
      backSet(GS.back);
    }
    if (HOST === 'web') {
      backSet(GS.back);   // reload on the guard entry: armed
      addEventListener('popstate', () => { if (!useHistory || !GS.on) return; if (history.state?.kitGuard) GS.armed = true; else leaveTry(); });
    }
    // The next tap re-arms (user activation: Chrome keeps the entry, CloseWatcher may cancel); the fullscreen button never does.
    addEventListener('pointerdown', (e) => { if (!e.target.closest?.('.kit-fs')) arm(); }, true);
    // iOS edge swipe: a touch starting within 20 px of a side edge is held by the page (buttons, fields, menus keep theirs).
    if (IOS) addEventListener('touchstart', (e) => {
      const t = e.touches[0];
      if (!GS.on || !t || !e.cancelable || (t.clientX >= 20 && t.clientX <= innerWidth - 20)) return;
      if (e.target.closest?.('.kit-game') && !e.target.closest('button,a,input,select,textarea,label,[contenteditable],.kit-over')) e.preventDefault();
    }, { passive: false });
    for (const ev of ['fullscreenchange', 'webkitfullscreenchange']) doc.addEventListener(ev, fsChange);
  };
  // Kit.guard(opts?) -> state: on by default; host setup waits for DOMContentLoaded, so a top-level game call sets opts first.
  // opts {back = true, fullscreenButton = true, orientation: 'portrait' | 'landscape'}; back: false later turns the guard off.
  Kit.guard = ({ back, fullscreenButton, orientation } = {}) => {
    if (back !== undefined) GS.back = !!back;
    if (fullscreenButton !== undefined) GS.button = !!fullscreenButton;
    if (orientation !== undefined) GS.orientation = orientation || null;
    if (hostDone) backSet(GS.back);
    else if (!startQueued) { startQueued = true; if (doc.readyState === 'loading') doc.addEventListener('DOMContentLoaded', hostSetup, { once: true }); else setTimeout(hostSetup, 0); }
    if (!GS.button) fsDrop();
    else if (doc.readyState === 'loading') doc.addEventListener('DOMContentLoaded', fsMake, { once: true });
    else fsMake();
    return GS;
  };

  // ---- haptic: Telegram / MAX HapticFeedback (SDK, else the raw bridge), else navigator.vibrate; off switch remembered
  const VIBE = { light: 10, soft: 10, select: 5, medium: 20, rigid: 25, heavy: 35, success: [15, 60, 15], warning: [30, 60, 30], error: [40, 50, 40, 50, 40] };
  const H = Kit.haptic = (kind = 'light') => {
    if (H.off) return false;
    try {
      const tg = window.Telegram?.WebApp?.HapticFeedback || window.WebApp?.HapticFeedback;   // Telegram, else MAX
      if (tg && typeof kind === 'string') {
        if (/^(success|warning|error)$/.test(kind) && tg.notificationOccurred) tg.notificationOccurred(kind);
        else if (kind === 'select' && tg.selectionChanged) tg.selectionChanged();
        else tg.impactOccurred(/^(light|medium|heavy|rigid|soft)$/.test(kind) ? kind : 'light');
        return true;
      }
      if (HOST !== 'web' && typeof kind === 'string') {
        const note = /^(success|warning|error)$/.test(kind), sel = kind === 'select', style = /^(light|medium|heavy|rigid|soft)$/.test(kind) ? kind : 'light';
        if (HOST === 'tg') send('web_app_trigger_haptic_feedback', note ? { type: 'notification', notification_type: kind } : sel ? { type: 'selection_change' } : { type: 'impact', impact_style: style });
        else if (note) maxReq('WebAppHapticFeedbackNotification', { notificationType: kind, disableVibrationFallback: false });
        else if (sel) maxReq('WebAppHapticFeedbackSelectionChange', { disableVibrationFallback: false });
        else maxReq('WebAppHapticFeedbackImpact', { impactStyle: style, disableVibrationFallback: false });
        return true;
      }
      return !!navigator.vibrate?.(typeof kind === 'number' ? kind : VIBE[kind] ?? 10);
    } catch { return false; }
  };
  H.off = store('kit-haptic') === '0';
  H.set = (on) => { H.off = !on; store('kit-haptic', on ? '1' : '0'); return !!on; };

  // ---- tween + ease: numeric props of any object toward `to` over dur seconds; the loop ticks them (game time)
  const tweens = new Set();
  const E = Kit.ease = {
    linear: (t) => t, inQuad: (t) => t * t, outQuad: (t) => t * (2 - t), inOutQuad: (t) => (t < 0.5 ? 2 * t * t : 1 - 2 * (1 - t) * (1 - t)),
    outCubic: (t) => 1 - (1 - t) ** 3, inOutCubic: (t) => (t < 0.5 ? 4 * t ** 3 : 1 - (2 - 2 * t) ** 3 / 2), inOutSine: (t) => (1 - Math.cos(Math.PI * t)) / 2,
    outBack: (t) => 1 + 2.70158 * (t - 1) ** 3 + 1.70158 * (t - 1) ** 2,
    outElastic: (t) => (t <= 0 || t >= 1 ? t : 2 ** (-10 * t) * Math.sin((t * 10 - 0.75) * TAU / 3) + 1),
    outBounce: (t) => { const n = 7.5625, d = 2.75; return t < 1 / d ? n * t * t : t < 2 / d ? n * (t -= 1.5 / d) * t + 0.75 : t < 2.5 / d ? n * (t -= 2.25 / d) * t + 0.9375 : n * (t -= 2.625 / d) * t + 0.984375; },
  };
  Kit.tween = (obj, to, dur = 0.3, { ease = 'outQuad', delay = 0, done } = {}) => {
    for (const t of tweens) if (t.obj === obj) for (const k in to) delete t.to[k];   // a newer tween takes over its props
    const T = { obj, to: { ...to }, from: null, t: -delay, dur: Math.max(dur, 1e-3), f: typeof ease === 'function' ? ease : E[ease] || E.linear, done,
      stop(finish) { tweens.delete(T); if (finish) { for (const k in T.to) obj[k] = T.to[k]; T.done?.(obj); } } };
    tweens.add(T);
    return T;
  };
  Kit.tween.tick = (dt) => {
    for (const T of tweens) {
      if ((T.t += dt) < 0) continue;
      if (!T.from) { T.from = {}; for (const k in T.to) T.from[k] = +T.obj[k] || 0; }
      const k = Math.min(T.t / T.dur, 1), v = T.f(k);
      for (const p in T.to) T.obj[p] = T.from[p] + (T.to[p] - T.from[p]) * v;
      if (k >= 1) T.stop(true);
    }
  };
  Kit.tween.clear = () => tweens.clear();

  // ---- loop: fixed step, dt clamped to 0.1 s, asleep while the tab is hidden, freeze = hit-stop
  Kit.loop = (update, draw, { step = 1 / 60, onHide } = {}) => {
    loop?.stop();
    let acc = 0, last = 0, raf = 0;
    const frame = (t) => {
      raf = requestAnimationFrame(frame);
      const dt = Math.min(Math.max(t - last, 0) / 1000, 0.1), frozen = L.hold > 0;
      last = t;
      Kit.fx.tick(dt, frozen); twin?.sync(); wheelNow?.sync();
      if (!frozen) { Kit.tween.tick(dt * L.speed); for (const p of fx3ds) p.tick(dt * L.speed); }
      if (frozen) L.hold -= dt;
      else for (acc += dt * L.speed; acc >= step; acc -= step) { update(step); L.time += step; for (const i of inputs) i.flush(); }
      draw(acc / step);
    };
    const L = loop = {
      time: 0, speed: 1, hold: 0, live: false, onHide, draw,
      freeze(sec) { L.hold = Math.max(L.hold, sec); },
      wake() { if (!raf && L.live && !doc.hidden) { last = performance.now(); raf = requestAnimationFrame(frame); } },
      sleep() { cancelAnimationFrame(raf); raf = 0; },
      start() { L.live = true; L.wake(); return L; },
      stop() { L.live = false; L.sleep(); },
    };
    return L.start();
  };
  doc.addEventListener('visibilitychange', () => {
    const c = Kit.audio.ctx;
    if (!doc.hidden) { if (c && c.state !== 'running') c.resume()?.catch(() => {}); loop?.wake(); return; }
    cancelAim(); cancelField();
    for (const i of inputs) i.reset();
    if (c && c.state === 'running') c.suspend();
    if (loop?.live) { loop.sleep(); loop.onHide?.(); }
  });

  // ---- audio: context starts on the first tap or key; blip = one oscillator or noise burst; ZzFX passes through
  const A = Kit.audio = { ctx: null, muted: store('kit-mute') === '1' };
  const binds = [];
  let master = null, hiss = null;
  A.unlock = () => {
    const AC = window.AudioContext || window.webkitAudioContext;
    if (!A.ctx && AC) {
      A.ctx = typeof zzfxX === 'undefined' ? new AC() : zzfxX;
      master = A.ctx.createGain(); master.connect(A.ctx.destination);
      A.mute(A.muted);
      decode();
    }
    if (A.ctx && A.ctx.state !== 'running' && !doc.hidden) A.ctx.resume()?.catch(() => {});
  };
  for (const ev of ['pointerdown', 'touchend', 'keydown']) addEventListener(ev, A.unlock, { capture: true, passive: true });
  const live = () => A.ctx && !A.muted && A.ctx.state === 'running';
  // type: sine | square | sawtooth | triangle | noise (f0 -> f1 is then the low-pass sweep).
  A.blip = (f0 = 440, f1 = f0, dur = 0.1, type = 'square', vol = 0.2) => {
    if (!live()) return;
    const c = A.ctx, t = c.currentTime, g = c.createGain();
    let n, f;
    if (type === 'noise') {
      if (!hiss) { hiss = c.createBuffer(1, c.sampleRate, c.sampleRate); const d = hiss.getChannelData(0); for (let i = 0; i < d.length; i++) d[i] = Math.random() * 2 - 1; }
      n = c.createBufferSource(); n.buffer = hiss;
      f = c.createBiquadFilter(); f.type = 'lowpass'; n.connect(f); f.connect(g); f = f.frequency;
    } else { n = c.createOscillator(); n.type = type; n.connect(g); f = n.frequency; }
    f.setValueAtTime(f0, t); f.exponentialRampToValueAtTime(Math.max(20, f1), t + dur);
    g.gain.setValueAtTime(vol, t); g.gain.exponentialRampToValueAtTime(0.001, t + dur);
    g.connect(master); n.start(t); n.stop(t + dur + 0.02);
  };
  // Same arguments as zzfx(); without vendor/zzfx-1.4.0 loaded it falls back to one blip.
  A.zzfx = (...p) => {
    if (!live()) return;
    if (typeof zzfx === 'function') zzfx(...p); else A.blip(p[2] || 220, p[2] || 220, 0.12, 'square', 0.15);
  };
  A.mute = (on = !A.muted) => {
    A.muted = !!on;
    if (master) master.gain.value = on ? 0 : 1;
    if (typeof zzfxV !== 'undefined') zzfxV = on ? 0 : 0.3;
    store('kit-mute', on ? '1' : '0');
    for (const paint of binds) paint();
    return A.muted;
  };
  A.bind = (node, on = 'Звук', off = 'Без звука') => {
    const paint = () => { node.textContent = A.muted ? off : on; node.setAttribute('aria-pressed', String(!A.muted)); };
    node.addEventListener('click', () => A.mute());
    binds.push(paint); paint();
  };

  // ---- sfx: sound files of the app's vendor/ dir, decoded once after the first tap; <= voices at once, pitch jitter; a synth
  // blip of the same role plays until a file is ready (or when it failed)
  const SYNTH = { click: [600, 600, 0.04], tick: [1000, 1000, 0.03], confirm: [520, 1040, 0.2, 'sine'], error: [220, 110, 0.2], drop: [300, 150, 0.1, 'triangle'],
    jump: [300, 700, 0.15], shoot: [900, 200, 0.08], hit: [400, 60, 0.12, 'noise'], hurt: [180, 60, 0.3, 'sawtooth'], coin: [990, 1480, 0.1],
    pickup: [400, 1200, 0.25], slice: [3000, 400, 0.12, 'noise'], explosion: [800, 40, 0.5, 'noise'], win: [440, 1320, 0.6, 'triangle'], lose: [520, 90, 0.7, 'triangle'] };
  const bufs = {}, raw = {}, voices = {};
  function decode() {
    if (!A.ctx) return;
    for (const n in raw) { const b = raw[n]; delete raw[n]; A.ctx.decodeAudioData(b).then((d) => { bufs[n] = d; }, () => {}); }
  }
  const SFX = Kit.sfx = (name, { vol = 1, max = 4, jitter = 0.05, loop = false } = {}) => {
    if (!live()) return null;
    const b = bufs[name];
    if (!b) { const [f0, f1, d, type = 'square'] = SYNTH[name] || SYNTH.click; A.blip(f0, f1, d, type, 0.2 * vol); return null; }
    if ((voices[name] || 0) >= max) return null;
    const c = A.ctx, src = c.createBufferSource(), g = c.createGain();
    src.buffer = b; src.playbackRate.value = loop ? 1 : 1 + (Math.random() * 2 - 1) * jitter; g.gain.value = vol;
    // AAC priming samples click at the seam: loop inside a 50 ms margin.
    if (loop) { src.loop = true; src.loopStart = Math.min(0.05, b.duration / 4); src.loopEnd = b.duration - src.loopStart; }
    src.connect(g); g.connect(master); voices[name] = (voices[name] || 0) + 1;
    src.onended = () => { voices[name]--; };
    src.start();
    return { stop() { try { src.stop(); } catch { /* ended */ } } };
  };
  SFX.load = (dir, names, ext = '.m4a') => {
    for (const n of names) fetch(`${dir.replace(/\/$/, '')}/${n}${ext}`).then((r) => (r.ok ? r.arrayBuffer() : Promise.reject(r.status))).then((b) => { raw[n] = b; decode(); }, () => {});
  };
  SFX.ready = (name) => !!bufs[name];

  // ---- fx: pooled particles and floating texts (2D), shake offset sx/sy, freeze; the loop ticks it
  const parts = Array.from({ length: 256 }, () => ({ life: 0 })), texts = Array.from({ length: 16 }, () => ({ life: 0 }));
  let pi = 0, ti = 0, shMag = 0, shDur = 0, shT = 0;
  const F = Kit.fx = { sx: 0, sy: 0, pixel: false };
  F.burst = (x, y, { n = 10, color = '#fff', speed = 120, life = 0.5, size = 3, gravity = 300, angle = 0, spread = TAU } = {}) => {
    for (let i = 0; i < n; i++) {
      const p = parts[pi = (pi + 1) % parts.length], a = angle + (Math.random() - 0.5) * spread, v = speed * (0.4 + Math.random() * 0.6);
      p.x = x; p.y = y; p.vx = Math.cos(a) * v; p.vy = Math.sin(a) * v;
      p.g = gravity; p.size = size; p.color = color; p.life = p.max = life * (0.6 + Math.random() * 0.4);
    }
  };
  F.text = (x, y, str, { color = '#fff', size = 14, life = 0.8, rise = 40 } = {}) => {
    Object.assign(texts[ti = (ti + 1) % texts.length], { x, y, str: String(str), color, size, rise, life, max: life });
  };
  // Phone-sized: at most 8 px, 0.3 s; none under prefers-reduced-motion.
  const still = matchMedia('(prefers-reduced-motion: reduce)');
  F.shake = (mag = 6, dur = 0.25) => { if (still.matches) return; shMag = Math.max(shT > 0 ? shMag : 0, Math.min(mag, 8)); shDur = shT = Math.min(dur, 0.3); };
  F.freeze = (sec = 0.08) => loop?.freeze(sec);
  F.clear = () => { for (const p of parts) p.life = 0; for (const t of texts) t.life = 0; shT = F.sx = F.sy = 0; };
  F.tick = (dt, frozen) => {
    shT -= dt;
    const k = shT > 0 ? shMag * shT / shDur : 0;
    F.sx = (Math.random() * 2 - 1) * k; F.sy = (Math.random() * 2 - 1) * k;
    if (frozen) return;
    for (const p of parts) if (p.life > 0) { p.life -= dt; p.vy += p.g * dt; p.x += p.vx * dt; p.y += p.vy * dt; }
    for (const t of texts) if (t.life > 0) { t.life -= dt; t.y -= t.rise * dt; }
  };
  // Call inside the world transform, after the sprites.
  F.draw = (ctx) => {
    const snap = F.pixel ? Math.round : (v) => v;
    ctx.save();
    for (const p of parts) if (p.life > 0) {
      const s = F.pixel ? p.size : p.size * (0.4 + 0.6 * p.life / p.max);
      ctx.globalAlpha = Math.min(1, 2 * p.life / p.max); ctx.fillStyle = p.color;
      ctx.fillRect(snap(p.x - s / 2), snap(p.y - s / 2), s, s);
    }
    ctx.textAlign = 'center'; ctx.lineJoin = 'round';
    for (const t of texts) if (t.life > 0) {
      ctx.globalAlpha = Math.min(1, 3 * t.life / t.max);
      ctx.font = `700 ${t.size}px system-ui, sans-serif`;
      ctx.lineWidth = t.size / 5; ctx.strokeStyle = 'rgba(0, 0, 0, 0.55)'; ctx.strokeText(t.str, snap(t.x), snap(t.y));
      ctx.fillStyle = t.color; ctx.fillText(t.str, snap(t.x), snap(t.y));
    }
    ctx.restore();
  };

  // ---- fx3d (Three.js): one THREE.Points pool of round soft dots (generated canvas texture), RGBA vertex colours fading out;
  // THREE absent -> same API, does nothing
  Kit.fx3d = (scene, { THREE = window.THREE, max = 512, size = 0.25, additive = false } = {}) => {
    const P = { ok: false, points: null, burst() {}, tick() {}, clear() {}, dispose() {} };
    if (!THREE?.Points || !scene) return P;
    const pos = new Float32Array(max * 3), col = new Float32Array(max * 4), vel = new Float32Array(max * 3), rgb = new Float32Array(max * 3);
    const life = new Float32Array(max), span = new Float32Array(max), grav = new Float32Array(max), c = new THREE.Color();
    const geo = new THREE.BufferGeometry();
    geo.setAttribute('position', new THREE.BufferAttribute(pos, 3)); geo.setAttribute('color', new THREE.BufferAttribute(col, 4));
    const dot = doc.createElement('canvas');
    dot.width = dot.height = 64;
    const d2 = dot.getContext('2d'), grad = d2.createRadialGradient(32, 32, 0, 32, 32, 32);
    grad.addColorStop(0, '#fff'); grad.addColorStop(0.6, '#fff'); grad.addColorStop(1, 'rgba(255, 255, 255, 0)');
    d2.fillStyle = grad; d2.fillRect(0, 0, 64, 64);
    const map = THREE.CanvasTexture ? new THREE.CanvasTexture(dot) : null;
    const mat = new THREE.PointsMaterial({ size, map, alphaTest: 0.02, vertexColors: true, transparent: true, depthWrite: false, blending: additive ? THREE.AdditiveBlending : THREE.NormalBlending });
    const pts = new THREE.Points(geo, mat);
    let i0 = 0;
    pts.frustumCulled = false; scene.add(pts);
    Object.assign(P, {
      ok: true, points: pts,
      burst(at, { n = 16, color = '#ffffff', speed = 4, life: L = 0.6, gravity = 9 } = {}) {
        c.set(color);
        for (let k = 0; k < n; k++) {
          const i = i0 = (i0 + 1) % max, u = Math.random() * 2 - 1, a = Math.random() * TAU, s = Math.sqrt(1 - u * u), v = speed * (0.4 + Math.random() * 0.6);
          pos.set([at.x, at.y, at.z], i * 3); vel.set([s * Math.cos(a) * v, u * v, s * Math.sin(a) * v], i * 3); rgb.set([c.r, c.g, c.b], i * 3);
          life[i] = span[i] = L * (0.6 + Math.random() * 0.4); grav[i] = gravity;
        }
      },
      tick(dt) {
        for (let i = 0; i < max; i++) {
          if (life[i] <= 0) { col[i * 4 + 3] = 0; continue; }
          life[i] -= dt; vel[i * 3 + 1] -= grav[i] * dt;
          for (let j = 0; j < 3; j++) { pos[i * 3 + j] += vel[i * 3 + j] * dt; col[i * 4 + j] = rgb[i * 3 + j]; }
          col[i * 4 + 3] = Math.max(0, life[i] / span[i]);
        }
        geo.attributes.position.needsUpdate = geo.attributes.color.needsUpdate = true;
      },
      clear() { life.fill(0); },
      dispose() { scene.remove(pts); geo.dispose(); mat.dispose(); map?.dispose(); fx3ds.splice(fx3ds.indexOf(P), 1); },
    });
    fx3ds.push(P);
    return P;
  };

  // ---- best: this player's record, bp.storage (state.js, when loaded) + localStorage mirror, the higher copy wins
  const cloudOf = (key) => (v) => { const bs = window.bp?.storage; try { return v === undefined ? bs?.getItem(key) ?? null : bs?.setItem(key, v); } catch { return null; } };
  Kit.best = (id) => {
    const key = id + '-best', cloud = cloudOf(key);
    const keep = () => { store(key, String(B.value)); cloud(String(B.value)); };
    const B = {
      value: Number(store(key)) || 0,
      submit(score) { if (!(score > B.value)) return false; B.value = score; keep(); return true; },
    };
    window.bp?.storage?.ready?.then(() => { B.value = Math.max(B.value, Number(cloud()) || 0); keep(); }).catch(() => {});
    return B;
  };

  // ---- progress: unlocked level + stars + best per level; bp.storage + localStorage mirror, per field the higher copy wins
  Kit.progress = (id, count = 1) => {
    const key = id + '-progress', cloud = cloudOf(key);
    const P = { count, unlocked: 1, stars: Array(count).fill(0), best: Array(count).fill(0) };
    const merge = (s) => {
      let o = null;
      try { o = JSON.parse(s); } catch { /* absent or broken */ }
      if (!o || typeof o !== 'object') return;
      P.unlocked = clamp(Math.max(P.unlocked, o.u | 0), 1, count);
      for (let i = 0; i < count; i++) { P.stars[i] = Math.max(P.stars[i], o.s?.[i] | 0); P.best[i] = Math.max(P.best[i], +o.b?.[i] || 0); }
    };
    const save = () => { const s = JSON.stringify({ u: P.unlocked, s: P.stars, b: P.best }); store(key, s); cloud(s); };
    Object.assign(P, {
      open: (n) => n >= 1 && n <= P.unlocked,
      // Level n won: keeps the higher stars/score, unlocks n + 1; -> {stars: new star record?, unlocked: a new level opened?}.
      done(n, stars = 0, score = 0) {
        const i = clamp(n, 1, count) - 1, gain = stars > P.stars[i], was = P.unlocked;
        P.stars[i] = Math.max(P.stars[i], stars); P.best[i] = Math.max(P.best[i], score);
        P.unlocked = clamp(Math.max(P.unlocked, n + 1), 1, count); save();
        return { stars: gain, unlocked: P.unlocked > was };
      },
      total: () => P.stars.reduce((a, b) => a + b, 0),
      reset() { P.unlocked = 1; P.stars.fill(0); P.best.fill(0); save(); },
    });
    merge(store(key));
    window.bp?.storage?.ready?.then(() => { merge(cloud()); save(); }).catch(() => {});
    return P;
  };
  // ---- levels: current level + progress; onLoad(n, Lv) builds level n and starts play; window.__gameTest.setLevel(n) for game-check
  Kit.levels = ({ count, id = 'game', start = 1, onLoad } = {}) => {
    const Lv = {
      n: clamp(start, 1, count), count, progress: Kit.progress(id, count),
      go(n) { Lv.n = clamp(Math.round(n) || 1, 1, count); onLoad?.(Lv.n, Lv); return Lv.n; },
      next: () => (Lv.n < count ? Lv.go(Lv.n + 1) : 0),
      restart: () => Lv.go(Lv.n),
      win: (stars, score) => Lv.progress.done(Lv.n, stars, score),
    };
    window.__gameTest = Object.assign(window.__gameTest || {}, { setLevel: (n) => Lv.go(n) });
    return (levelsNow = Lv);
  };

  // ---- halves: hold the left / right half of the stage = action left / right (both = none); drive's default touch
  // A held finger follows the midline: sliding across it swaps the held action (pointer stays captured).
  Kit.halves = ({ input, acts = ['left', 'right'], when } = {}) => {
    const half = (i) => () => { const r = stageRect(), w = Math.round(r.w / 2); return { x: r.x + i * w, y: r.y, w: i ? r.w - w : w, h: r.h }; };
    const zones = [half(0), half(1)];
    zones.forEach((z, i) => claimers.set('half' + i, (e) => {
      if ((when && !when()) || !inside(z(), e.clientX, e.clientY)) return null;
      const tag = 'half' + e.pointerId;
      let side = i;
      input.set(acts[side], true, tag); capture(e); handled++;
      return {
        move: (ev) => {
          const s = ev.clientX < zones[1]().x ? 0 : 1;
          if (s !== side) { input.set(acts[side], false, tag); input.set(acts[(side = s)], true, tag); handled++; }
        },
        end: () => input.set(acts[side], false, tag),
      };
    }));
    touchHint = () => { const r = zones[0](); return { x: Math.round(r.x + r.w / 2), y: Math.round(r.y + r.h * 0.75) }; };
    return { zones };
  };

  // ---- controls: one call per game wires its touch scheme + suppress + probe kind; a second call replaces the first
  const PRESET = { hero: 'hero', platformer: 'hero', topdown: 'topdown', explore: 'topdown', drive: 'drive', steer: 'steer', racing: 'steer', runner: 'runner', aim: 'aim', twinStick: 'aim',
    'aim-relative': 'aim-relative', shooter: 'aim', turret: 'turret', slice: 'slice', grid: 'grid', match3: 'grid', puzzle: 'grid', board: 'board', cards: 'board', quiz: 'quiz',
    jumper: 'jumper', follow: 'follow' };
  const KIND_OF = { topdown: 'hero', steer: 'drive', runner: 'drive', turret: 'aim', 'aim-relative': 'aim', jumper: 'hero', follow: 'hero' };
  const shut = (when) => { const v = when ? when() : true; return v !== undefined && !v; };   // menus: false, null, 0; nothing returned = play
  // A stage press that may act: not a menu (.kit-over), inside the stage, when() not shut.
  const onStage = (e, when) => !shut(when) && !e.target.closest?.('.kit-over') && inside(stageRect(), e.clientX, e.clientY);
  // tapAct: a WORLD finger on the stage holds `act` while down (hold = higher jump, fingers independent); owned pointers never.
  const tapActOf = (input, act, when) => {
    const ids = new Set(), off = (id) => input.set(act, false, 'tap' + id);
    const W = {
      down(e) { if (!onStage(e, when)) return; ids.add(e.pointerId); input.set(act, true, 'tap' + e.pointerId); handled++; },
      up(e) { if (ids.delete(e.pointerId)) off(e.pointerId); },
    };
    worlds.add(W);
    return { act, cancel() { for (const id of ids) off(id); ids.clear(); }, off() { worlds.delete(W); this.cancel(); } };
  };
  // follow: the newest stage finger leads (screen CSS px), a lifted leader hands over to the finger still down; `has` stays after
  // a tap. act: a 2nd finger holds it, a lone still tap (< 180 ms, < 10 px) pulses it and keeps the old target.
  const followOf = (input, when, act) => {
    const downs = new Map(), holds = new Set();
    const F = { active: false, has: false, x: 0, y: 0, view: (V) => V.toView(F.x, F.y), clear() { F.has = false; } };
    const lead = () => { const last = [...downs.values()].pop(); F.active = !!last; if (last) { F.x = last.x; F.y = last.y; F.has = true; } };
    claimers.set('follow', (e) => {
      if (!onStage(e, when)) return null;
      capture(e); handled++;
      if (act && downs.size) { const tag = 'tap' + e.pointerId; holds.add(e.pointerId); input.set(act, true, tag); return { end: () => { holds.delete(e.pointerId); input.set(act, false, tag); } }; }
      const d = { x: e.clientX, y: e.clientY, x0: e.clientX, y0: e.clientY, t0: e.timeStamp, far: false, prev: { has: F.has, x: F.x, y: F.y } };
      downs.set(e.pointerId, d); lead();
      return {
        move: (ev) => { d.x = ev.clientX; d.y = ev.clientY; d.far ||= Math.hypot(d.x - d.x0, d.y - d.y0) >= 10; if ([...downs.values()].pop() === d) lead(); },
        end: (ev) => {
          downs.delete(e.pointerId); lead();
          if (act && !downs.size && ev?.type === 'pointerup' && !d.far && ev.timeStamp - d.t0 < 180) {
            Object.assign(F, d.prev); input.set(act, true, 'ftap'); input.set(act, false, 'ftap');
          }
        },
      };
    });
    followNow = { cancel() { for (const id of [...downs.keys(), ...holds]) releaseOwned(id); } };
    return F;
  };
  // ---- wheel (steer): finger offset from the stage middle -> steering, a 2nd finger holds `act` (none: it waits for the wheel); a
  // phone on its side: a first touch in the left third (hand 'left': the right one) steers from a strip under that thumb
  const wheelOf = (input, { when, act, show, left, sens, quick, dead = 0.08, curve = 1.3, lag = 0.07, back = 0.1, ramp = 0.22 }) => {
    const stage = stageEl(), box = el('div', 'kit-wheel' + (show ? ' kit-show' : ''), stage), dot = el('i', '', box), fingers = new Map();
    let id = null, cx = 0, R = 1, v = 0, key = '';
    const geo = (x, mouse) => {
      const r = stageRect(), wide = r.w > r.h * 1.2, thumb = wide && !mouse && (left ? x > r.x + r.w * 2 / 3 : x < r.x + r.w / 3);
      // The whole strip stays inside its third: a first touch on it never steers from the screen centre.
      const base = clamp(r.w * 0.11, 70, 100), reach = thumb ? clamp(base / sens, 40, Math.min(120, Math.max(base, (r.w / 3 - 28) / 2))) : clamp(clamp(r.w * 0.36, 100, 160) / sens, 50, r.w / 2 - 20);
      return { r, reach, mid: thumb ? (left ? r.x + r.w - reach - 28 : r.x + reach + 28) : r.x + r.w / 2, key: `${r.x} ${r.w} ${wide}` };
    };
    const rest = () => geo(left ? Infinity : -Infinity, !Kit.touch);   // where the next thumb (else the mouse) steers
    const shape = (d) => { const m = Math.min(Math.abs(d), 1); return m < dead ? 0 : Math.sign(d) * ((m - dead) / (1 - dead)) ** (1 + (curve - 1) / sens); };
    // The line: 20 px over the stage bottom, else over the buttons.
    const place = (g, on) => {
      const p = pad?.rect(), under = p && p.x < g.mid + g.reach + 8 && p.x + p.w > g.mid - g.reach - 8;
      cx = g.mid; R = g.reach; key = g.key;
      box.style.width = R * 2 + 'px'; box.style.bottom = (under ? Math.max(20, g.r.y + g.r.h - p.y + 16) : 20) + 'px';
      box.style.transform = `translateX(${cx - R - g.r.x}px)`; box.classList.toggle('is-down', on);
    };
    const straight = () => { id = null; steer(input, 0, 0); dot.style.transform = ''; place(rest(), false); };
    // With flicks named a finger acts once it is none: 80 ms down and not running (the 1st: up or down), 250 ms anyway.
    const settle = (f, ms) => {
      const dx = Math.abs(f.x - f.x0), dy = Math.abs(f.y - f.y0), runs = Math.max(dx, dy) >= 10 && (!f.first || dy > dx);
      if (f.on ||= !quick || ms >= 250 || (ms >= 80 && !runs)) f.go();
    };
    const lead = (f) => { f.first = true; id = f.id; place(geo(f.x, f.mouse), true); };
    claimers.set('wheel', (e) => {
      if (!onStage(e, when)) return null;
      const tag = 'tap' + e.pointerId;
      const f = { id: e.pointerId, first: false, mouse: e.pointerType === 'mouse', x0: e.clientX, y0: e.clientY, x: e.clientX, y: e.clientY, age: 0, on: false, go() {
        if (!f.first) { if (act) input.set(act, true, tag); return; }
        const d = clamp((f.x - cx) / R, -1, 1);
        steer(input, shape(d), 0); dot.style.transform = `translateX(${d * R}px)`;
      } };
      capture(e); handled++; fingers.set(e.pointerId, f);
      if (id === null) lead(f);
      settle(f, 0);
      return { move: (ev) => { f.x = ev.clientX; f.y = ev.clientY; settle(f, ev.timeStamp - e.timeStamp); },
        end: () => {
          fingers.delete(e.pointerId);
          if (!f.first) { if (act) input.set(act, false, tag); return; }
          straight();
          const next = !act && [...fingers.values()].pop();   // no second action: the newest finger still down takes the wheel
          if (next) { lead(next); settle(next, next.age); }
        } };
    });
    const W = {
      el: box, get id() { return id; }, get active() { return id !== null; }, get value() { return v; },
      // Once per update -> the smoothed wheel -1..1; released = straight in `back` s, no tail.
      step(dt = 1 / 60) {
        for (const f of fingers.values()) if (!f.on) settle(f, f.age += dt * 1000);
        const want = input.stick.x || input.held('right') - input.held('left');
        if (id !== null || input.stick.x) v += (want - v) * (1 - Math.exp(-dt / lag));
        else { const d = dt / (want && want * v >= 0 ? ramp : back); v += clamp(want - v, -d, d); }
        if (Math.abs(want - v) < 1e-3) v = want;
        return v;
      },
      // Probe `touch`: 70 % of the reach toward the far side from the player.
      hint(pl) {
        const g = rest(), side = pl && pl.x < g.r.x + g.r.w / 2 ? 1 : -1;
        return { x: Math.round(g.mid + side * g.reach * 0.7), y: Math.round(g.r.y + g.r.h * 0.72) };
      },
      cancel() { const ids = [...fingers.keys()]; fingers.clear(); for (const p of ids) releaseOwned(p); v = 0; },
      off() { W.cancel(); resize.disconnect(); box.remove(); },
      sync() {
        let off = false;
        try { off = shut(when); } catch { /* game state not built yet */ }
        if (off && fingers.size) W.cancel();
        box.classList.toggle('kit-off', off);
      },
    };
    // Turned phone: a held finger lets go of its stale centre.
    const resize = new ResizeObserver(() => { if (rest().key !== key) W.cancel(); if (id === null) place(rest(), false); });
    straight(); W.sync(); resize.observe(stage);
    return W;
  };
  // ---- flicks: a quick stroke (>= 40 px, <= 250 ms) or a double tap on the field -> pressed(action) for one step. It only watches,
  // the scheme keeps its finger; the steering finger of `steer` flicks up and down without lifting, sideways it steers.
  const flicksOf = (input, g, when) => {
    const live = new Map();
    let last = null;
    const fire = (a) => { if (!a) return; handled++; input.set(a, true, 'flick'); input.set(a, false, 'flick'); };
    const far = (e, p) => ({ dx: e.clientX - p.x, dy: e.clientY - p.y, ms: e.timeStamp - p.t });
    const at = (e) => ({ x: e.clientX, y: e.clientY, t: e.timeStamp });
    return {
      pointerdown(e) { if (!(e.button > 0) && !e.target.closest?.(UI) && onStage(e, when)) live.set(e.pointerId, { ...at(e), lead: wheelNow?.id === e.pointerId, trail: [at(e)], done: false, way: 0, t1: 0 }); },
      // The steering finger: >= 40 px within 150 ms. It counts once, its way back (300 ms) never; a finger that rested starts anew.
      pointermove(e) {
        const p = live.get(e.pointerId);
        if (!p) return;
        const T = p.trail, now = at(e);
        if (now.t - T[T.length - 1].t > 150) p.done = false;
        T.push(now);
        while (T[1] && now.t - T[1].t > 150) T.shift();   // one older point stays: where the stroke began
        p.lead = wheelNow?.id === e.pointerId;
        if (!p.lead || shut(when)) return;
        const { dx, dy } = far(e, T[0]), up = Math.abs(dy), way = Math.sign(dy);
        if (up < 10) p.done = false;
        else if (!p.done && up >= 40 && up > 2 * Math.abs(dx)) {
          p.done = true;
          if (way !== -p.way || now.t - p.t1 > 300) { p.way = way; p.t1 = now.t; fire(way < 0 ? g.up : g.down); }
        }
      },
      pointerup(e) {
        const p = live.get(e.pointerId);
        live.delete(e.pointerId);
        if (!p || p.way || e.timeStamp - p.t > 250 || shut(when)) return;
        const { dx, dy } = far(e, p), m = Math.hypot(dx, dy), side = Math.abs(dx) > Math.abs(dy);
        if (m >= 40) { if (!(side && p.lead)) fire(side ? (dx < 0 ? g.left : g.right) : dy < 0 ? g.up : g.down); return; }
        if (m >= 10) return;
        const b = last && far(e, last);
        if (b && b.ms <= 350 && Math.hypot(b.dx, b.dy) < 40) { last = null; fire(g.double); } else last = at(e);
      },
      pointercancel(e) { live.delete(e.pointerId); },
    };
  };
  for (const ev of ['pointerdown', 'pointermove', 'pointerup', 'pointercancel']) addEventListener(ev, (e) => flickNow?.[ev](e), true);
  let ctl = null;
  Kit.controls = (name, o = {}) => {
    const p = PRESET[name];
    if (!p) throw new Error(`Kit.controls: ${name} unknown (${Object.keys(PRESET).join('|')})`);
    ctl?.gesture?.off(); actNow?.off(); wheelNow?.off(); pad?.off(); twin?.off();
    for (const id of [...owned.keys()]) releaseOwned(id);   // a finger still down belongs to nobody until it lifts
    claimers.clear(); hovers.clear(); pad = twin = aimNow = touchHint = actNow = followNow = wheelNow = flickNow = null;
    const I = o.input || ctl?.input || Kit.input();
    const C = ctl = { kind: KIND_OF[p] || p, preset: p, input: I, pad: null, twin: null, aim: null, halves: null, gesture: null };
    Kit.kind = C.kind; Kit.suppress();
    const g = o.gestures || {}, quick = !!(g.up || g.down || g.left || g.right || g.double), left = o.hand === 'left', sens = clamp(+o.sens || 1, 0.5, 2);
    const radius = { s: 45, l: 75 }[o.size] ?? STICK_R;
    // A pad scheme draws its stick or arrows; every other one only the asked `buttons`: small, over the bottom corner of the stage.
    const own = { hero: ['x', [{ a: 'a', label: 'Прыжок' }]], jumper: ['lr', []], drive: o.stick && ['x', []] }[p], buttons = o.buttons ?? own?.[1] ?? [];
    if (own || buttons.length) {
      C.pad = Kit.pad({ input: I, stick: own ? o.stick ?? own[0] : false, buttons, mode: own ? o.mode : o.mode ?? 'overlay', show: o.show, haptic: o.haptic, size: own ? o.size : o.size ?? 'm', hand: o.hand });
      if (!own) { C.pad.soft = true; C.pad.el.classList.add('kit-soft'); }
    }
    const pulse = (a) => { I.set(a, true, 'gesture'); I.set(a, false, 'gesture'); };   // pressed(a) for one step
    let tap = hit(o.tap), swipe = hit(o.swipe);
    const act = o.tapAct ?? g.second ?? (p === 'jumper' ? 'a' : null);
    if (p === 'follow') {
      C.follow = followOf(I, o.when, act);
      // Probe `touch`: a stage point on the far side from the hero (x 0.2 / 0.8, y 0.6 of the stage).
      touchHint = (pl) => { const r = stageRect(), far = !pl || pl.x < r.x + r.w / 2 ? 0.8 : 0.2; return { x: Math.round(r.x + r.w * far), y: Math.round(r.y + r.h * 0.6) }; };
    }
    if (quick) flickNow = flicksOf(I, g, o.when);
    if (act && p === 'follow') actNow = { act, cancel() {}, off() {} };
    else if (act && (p === 'hero' || p === 'jumper' || p === 'topdown' || (p === 'drive' && o.stick))) actNow = C.act = tapActOf(I, act, o.when);
    else if (act && p !== 'steer') console.warn(`Kit.controls: tapAct works with hero | jumper | follow | topdown | explore | steer | drive + stick, ignored for ${name}`);
    if (p === 'steer') { C.wheel = wheelNow = wheelOf(I, { ...o.wheel, when: o.when, act, show: o.show, left, sens, quick }); C.cancel = () => C.wheel.cancel(); }
    if (p === 'topdown') {
      const look = name === 'explore';   // stick on the left half, `drag` = camera on the rest (a mouse drags anywhere)
      C.twin = Kit.twinStick({ input: I, aim: false, split: o.split ?? (look ? 0.5 : 1), top: o.top ?? (look ? 0.25 : 0.4), mouse: !look, radius, show: o.show, when: o.when,
        preferences: () => ({ ...AIM_DEFAULTS, hand: left ? 'left' : 'right' }) });
    }
    if (p === 'drive' && !o.stick) C.halves = Kit.halves({ input: I, when: o.when });
    if (p === 'aim' || p === 'aim-relative') {
      C.cancel = () => C.twin?.cancel();
      const pref = o.aimPreferences, sideOf = () => C.pad?.hand(C.preferences.value.hand);   // the buttons follow the player's hand
      C.preferences = aimPreferences({ ...pref, defaults: { hand: o.hand, sensitivity: o.sens, ...pref?.defaults } }, p === 'aim-relative' ? 'relative' : 'direct', () => { C.cancel(); sideOf(); });
      sideOf();
      C.twin = Kit.twinStick({ input: I, radius, show: o.show, when: o.when, onAim: o.onAim, onRelease: o.onRelease, onCancel: o.onCancel,
        preferences: () => C.preferences.value, relativeTop: o.relativeTop });
      C.aim = C.twin.aim;
    }
    if (p === 'turret') {
      C.aim = Kit.aim({ when: o.when, onStart: o.onAim, onMove: o.onAim, onEnd: o.onRelease, onCancel: o.onCancel });
      C.cancel = () => releaseOwned(C.aim.id);
    }
    if (p === 'runner') {
      const t = tap, sw = swipe;
      swipe = (g) => { pulse(g.dir); sw?.(g); };
      tap = (g) => { const r = stageEl().getBoundingClientRect(), f = (g.x - r.left) / r.width; pulse(f < 1 / 3 ? 'left' : f > 2 / 3 ? 'right' : 'up'); t?.(g); };
    }
    // explore: `sens` scales the way of a camera drag
    const turn = (f) => (f && name === 'explore' ? (m) => f({ ...m, dx: m.dx * sens, dy: m.dy * sens }) : f);
    // grid/board: a slow still press (<= 500 ms) is still a tap
    const cells = p === 'grid' || p === 'board';
    if (tap || swipe || o.drag || o.end) C.gesture = gestureOf({ el: stageEl(), tap, swipe, drag: hit(turn(o.drag)), end: hit(turn(o.end)), slop: cells ? 12 : 10, maxTap: o.maxTap ?? (cells ? 500 : 300) });
    Kit.zones();
    return C;
  };

  // probe bodies (game-check G22): only well-formed {id, x, y}, at most 64 (what game-check samples)
  const probeBodies = (list) => {
    const out = [];
    for (let i = 0; i < list.length && out.length < 64; i++) {
      const b = list[i], id = b?.id;
      if ((typeof id === 'string' || Number.isFinite(id)) && Number.isFinite(b.x) && Number.isFinite(b.y)) out.push({ id, x: b.x, y: b.y });
    }
    return out;
  };
  // ---- probe v2 (game-check): fn() -> {scene, kind?, motion?, player?, touch?, aim?, level?, bodies?}; kind from fn, opts or Kit.controls
  Kit.probe = (fn, { kind } = {}) => (window.__gameProbe = () => {
    const s = fn() || {}, p = s.player, k = s.kind || kind || Kit.kind;
    // What moves the player, never a button beside a field scheme.
    const t = s.touch || wheelNow?.hint(p) || twin?.hint() || (pad?.stick || pad?.arrows ? pad.hint() : null) || touchHint?.(p) || (pad?.soft ? null : pad?.hint());
    const out = { v: k ? 2 : 1, scene: s.scene };
    if (k) out.kind = k;
    out.motion = s.motion || 'input';
    out.player = p ? { x: p.x, y: p.y } : null;
    if (p && p.size > 0) out.player.size = p.size;
    if (t) out.touch = { x: t.x, y: t.y };
    const a = s.aim || aimNow?.point();
    if (a) out.aim = { x: a.x, y: a.y };
    out.taps = Kit.taps; out.handled = handled;
    const lv = s.level || levelsNow;
    if (lv) out.level = { n: lv.n, count: lv.count };
    if (Array.isArray(s.bodies)) out.bodies = probeBodies(s.bodies);
    const z = compute(), zones = {};
    if (z.aim) zones.aim = z.aim;
    if (z.pad) zones.pad = z.pad;
    zones.hud = z.hud; zones.btn = z.btn;
    if (z.fs) zones.fs = z.fs;
    if ((actNow && !twin) || wheelNow) zones[actNow ? 'act' : 'steer'] = stageRect();
    out.zones = zones;
    out.guard = { on: GS.on, host: HOST, fs: !!z.fs, armed: GS.armed };
    return out;
  });

  // ---- fit2d: canvas fills its parent at device resolution (DPR capped at 2), drawn in VW x VH units; pixel = integer scale
  // A second call on the same canvas updates that view (size, options) and returns it: one observer per canvas, ever.
  const views = new WeakMap();
  Kit.fit2d = (canvas, VW, VH, { pixel = false, onResize } = {}) => {
    if (views.has(canvas)) return views.get(canvas).set(VW, VH, { pixel, onResize });
    const ctx = canvas.getContext('2d'), box = canvas.parentElement;
    let dirty = false;
    const V = {
      canvas, ctx, w: VW, h: VH, scale: 1, css: 1,
      // First call of every draw: restores the unit transform, then fills or clears.
      clear(color) {
        ctx.setTransform(V.scale, 0, 0, V.scale, 0, 0); ctx.imageSmoothingEnabled = !pixel;
        if (color) { ctx.fillStyle = color; ctx.fillRect(0, 0, VW, VH); } else ctx.clearRect(0, 0, VW, VH);
      },
      toScreen(x, y, size) {
        const r = canvas.getBoundingClientRect(), o = { x: r.left + x * V.css, y: r.top + y * V.css };
        if (size) o.size = size * V.css;
        return o;
      },
      toView(clientX, clientY) { const r = canvas.getBoundingClientRect(); return { x: (clientX - r.left) / V.css, y: (clientY - r.top) / V.css }; },
      resize() {
        const dpr = Math.min(window.devicePixelRatio || 1, DPR_CAP), aw = box.clientWidth || innerWidth, ah = box.clientHeight || innerHeight;
        let s = Math.min(aw * dpr / VW, ah * dpr / VH);
        if (pixel && s >= 1) s = Math.floor(s);
        const W = Math.round(VW * s), H = Math.round(VH * s);
        V.scale = s; V.css = s / dpr;
        canvas.style.width = W / dpr + 'px'; canvas.style.height = H / dpr + 'px';
        if (!dirty && canvas.width === W && canvas.height === H) return;
        dirty = false; canvas.width = W; canvas.height = H;
        V.clear(); onResize?.(V); loop?.draw(1);
      },
      set(w, h, o) {
        VW = V.w = w; VH = V.h = h; pixel = o.pixel; onResize = o.onResize; dirty = true;
        canvas.style.imageRendering = pixel ? 'pixelated' : ''; F.pixel = pixel;
        V.resize();
        return V;
      },
    };
    views.set(canvas, V);
    canvas.style.imageRendering = pixel ? 'pixelated' : '';
    F.pixel = pixel;
    new ResizeObserver(V.resize).observe(box);
    addEventListener('resize', V.resize);
    V.resize();
    return V;
  };

  // ---- fit3d (Three.js): fills the parent, portrait widens the FOV to keep the square's side view, ratio drops when slow
  Kit.fit3d = (renderer, camera, { fov = camera.fov, maxRatio = DPR_CAP } = {}) => {
    const canvas = renderer.domElement, box = canvas.parentElement, rad = Math.PI / 360;
    let prev = 0, slow = 0;
    const V = {
      canvas, ratio: Math.min(window.devicePixelRatio || 1, maxRatio),
      resize() {
        const w = box.clientWidth || innerWidth, h = box.clientHeight || innerHeight, a = w / h;
        camera.aspect = a;
        camera.fov = a >= 1 ? fov : Math.min(Math.atan(Math.tan(fov * rad) / a) / rad, 110);
        camera.updateProjectionMatrix();
        renderer.setPixelRatio(V.ratio); renderer.setSize(w, h);
      },
      // Once a frame: 1 s of frames under 45/s lowers the pixel ratio by 0.25, never under 1.
      tick() {
        const t = performance.now(), dt = (t - prev) / 1000;
        prev = t;
        if (dt > 0.2 || dt < 1 / 45) { slow = 0; return; }
        if ((slow += dt) > 1 && V.ratio > 1) { V.ratio = Math.max(1, V.ratio - 0.25); slow = 0; V.resize(); }
      },
      toScreen(vec3, size) {
        const p = vec3.clone().project(camera), r = canvas.getBoundingClientRect();
        const o = { x: r.left + (p.x + 1) / 2 * r.width, y: r.top + (1 - p.y) / 2 * r.height };
        if (size) o.size = size;
        return o;
      },
    };
    new ResizeObserver(V.resize).observe(box);
    addEventListener('resize', V.resize);
    V.resize();
    return V;
  };

  Kit.guard();
  window.Kit = Kit;
})();
