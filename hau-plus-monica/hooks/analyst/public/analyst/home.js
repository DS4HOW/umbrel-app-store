(() => {
  'use strict';
  const { nodes, edges } = JSON.parse(document.getElementById('data').textContent);
  const token = document.querySelector('meta[name=csrf-token]').content;
  const $ = (id) => document.getElementById(id);
  const el = (tag, cls, text) => {
    const e = document.createElement(tag);
    if (cls) e.className = cls;
    if (text != null) e.textContent = text;
    return e;
  };

  async function api(path, body, method) {
    const file = body instanceof FormData;
    const res = await fetch(path, {
      method: method || (body ? 'POST' : 'GET'),
      headers: { Accept: 'application/json', 'X-CSRF-TOKEN': token, ...(file ? {} : { 'Content-Type': 'application/json' }) },
      body: file ? body : body && JSON.stringify(body),
    });
    if (res.status === 419 || res.status === 401) throw new Error('로그인이 풀렸어요. 화면을 새로 고쳐 주세요.');
    if (res.status === 429) throw new Error('명령이 너무 빨라요. 1분 뒤에 다시 해 주세요.');
    if (res.status === 422) throw new Error(file ? '올릴 수 없는 사진이에요. JPG, PNG, WEBP 파일로 다시 골라 주세요.' : '저장할 수 없는 내용이에요. 이름과 날짜를 다시 확인해 주세요.');
    if (!res.ok) throw new Error('Monica에서 오류가 났어요. 저장되지 않았어요.');
    return res.json();
  }

  /* ---------- 관계도 배치 ---------- */
  const me = { id: 0, name: '나', self: true };
  const all = [me, ...nodes];
  const byId = new Map(all.map((n) => [n.id, n]));
  const links = edges.map((e) => ({ a: byId.get(e.a), b: byId.get(e.b), name: e.name }));
  const linkedToMe = new Set(links.filter((l) => l.a === me || l.b === me).map((l) => (l.a === me ? l.b : l.a)));
  for (const n of nodes) if (!n.partial && !linkedToMe.has(n)) links.push({ a: me, b: n, me: true });

  // 같은 태그끼리 이웃하게 원을 따라 놓고, 겹치지 않을 때까지 밀어낸다.
  function layout() {
    const people = nodes.filter((n) => !n.partial).sort((a, b) => (a.label || '힣').localeCompare(b.label || '힣', 'ko'));
    me.x = me.y = 0;
    let ring = 0, used = 0, room = 0;
    people.forEach((n, i) => {
      // 마지막 고리에 두어 명만 남으면 앞 고리에 함께 앉힌다.
      if (used >= room && (!ring || people.length - i > 2)) { ring += 1; used = 0; room = 8 + (ring - 1) * 9; }
      n.ring = ring; n.slot = used++;
    });
    const perRing = {};
    people.forEach((n) => { perRing[n.ring] = (perRing[n.ring] || 0) + 1; });
    people.forEach((n) => {
      const t = (n.slot / perRing[n.ring]) * Math.PI * 2 - 2.2 + n.ring * 0.4;
      n.x = Math.cos(t) * n.ring * 285;
      n.y = Math.sin(t) * n.ring * 176;
    });
    nodes.filter((n) => n.partial).forEach((n, i) => {
      const l = links.find((k) => k.a === n || k.b === n);
      const o = l ? (l.a === n ? l.b : l.a) : me;
      const t = Math.atan2(o.y || 0, o.x || 0) + ((i % 3) - 1) * 0.5;
      n.x = (o.x || 0) + Math.cos(t) * 150;
      n.y = (o.y || 0) + Math.sin(t) * 118;
    });
    const real = links.filter((l) => !l.me);
    for (let step = 0; step < 220; step++) {
      const cool = 1 - step / 220;
      for (const l of real) {
        const dx = l.b.x - l.a.x, dy = l.b.y - l.a.y, d = Math.hypot(dx, dy) || 1;
        const f = ((d - 200) / d) * 0.05 * cool;
        if (d > 200) {
          if (l.a !== me) { l.a.x += dx * f; l.a.y += dy * f; }
          if (l.b !== me) { l.b.x -= dx * f; l.b.y -= dy * f; }
        }
      }
      for (let i = 0; i < all.length; i++) for (let j = i + 1; j < all.length; j++) {
        const a = all[i], b = all[j];
        const ox = 142 - Math.abs(a.x - b.x), oy = 118 - Math.abs(a.y - b.y);
        if (ox <= 0 || oy <= 0) continue;
        const sideways = ox / 142 < oy / 118;
        const push = (sideways ? ox : oy) / 2;
        const sign = sideways ? Math.sign(b.x - a.x) || 1 : Math.sign(b.y - a.y) || 1;
        const key = sideways ? 'x' : 'y';
        if (a === me) b[key] += sign * push * 2;
        else if (b === me) a[key] -= sign * push * 2;
        else { a[key] -= sign * push; b[key] += sign * push; }
      }
    }
  }

  const graph = $('graph'), world = $('world'), main = document.querySelector('.an-main'), panel = $('person'), aside = document.querySelector('.an-ai');
  const booting = document.body.classList.contains('booting');
  try { sessionStorage.setItem('an-in', '1'); } catch { /* 저장이 막힌 브라우저 */ }
  const narrow = matchMedia('(max-width:900px)');
  let current = null, touched = false;

  // 연락한 지 오래될수록 호가 짧아진다. 석 달이면 사라진다.
  const fresh = (n) => (n.days == null ? 0 : Math.max(0, 1 - n.days / 90));
  function draw() {
    all.forEach((n, i) => {
      n.el = el(n.self ? 'div' : 'button', 'node' + (n.self ? ' self' : '') + (n.partial ? ' partial' : ''));
      n.dial = el('span', 'dial');
      n.dial.style.setProperty('--arc', Math.round(fresh(n) * 360) + 'deg');
      if (!n.self && !n.partial && (n.days == null || n.days > 30)) n.el.classList.add('far');
      n.el.append(n.dial, el('span', 'name', n.name));
      setFace(n, n.photo);
      if (!n.self) {
        n.el.type = 'button';
        if (n.label) n.el.append(el('small', '', n.label));
        n.el.title = n.days == null ? '연락 기록 없음' : n.days ? `마지막 연락 ${n.days}일 전` : '오늘 연락함';
        n.el.addEventListener('click', () => { if (!moved) select(n.id); });
        // 키보드로 옮겨 다닐 때 화면 밖 인물을 따라간다.
        n.el.addEventListener('focus', () => { graph.scrollTo(0, 0); if (n.el.matches(':focus-visible')) reveal(n); });
      }
      n.z = n.self ? 0 : ((i * 0.618) % 1) - 0.5; // 앞뒤 거리. 마우스를 움직이면 다르게 밀린다.
      world.append(n.el);
    });
  }
  function setFace(n, url) {
    n.photo = url;
    let f;
    if (url) { f = el('img'); f.src = url; f.alt = ''; f.draggable = false; } else f = el('i', '', [...n.name][0] || '?');
    n.dial.replaceChildren(f);
  }

  /* ---------- 카메라 ---------- */
  const view = { x: 0, y: 0, k: 1 }, goal = { x: 0, y: 0, k: 1 };
  // AI 창과 인물 파일에 가리지 않는 곳
  function clear() {
    const w = main.clientWidth, h = graph.clientHeight;
    if (narrow.matches) return { x: 0, y: 70, w, h: h - 80 };
    return { x: 0, y: 84, w: w - aside.offsetWidth, h: Math.max(160, h - 84 - panel.offsetHeight - 44) };
  }
  function fit(whole) {
    const xs = all.map((n) => n.x), ys = all.map((n) => n.y), c = clear();
    const x0 = Math.min(...xs) - 80, x1 = Math.max(...xs) + 80, y0 = Math.min(...ys) - 45, y1 = Math.max(...ys) + 65;
    goal.k = Math.max(0.2, Math.min(1.25, c.w / (x1 - x0), c.h / (y1 - y0)));
    goal.x = c.x + c.w / 2 - ((x0 + x1) / 2) * goal.k;
    goal.y = c.y + c.h / 2 - ((y0 + y1) / 2) * goal.k;
    // 인물이 많으면 글씨가 읽히는 크기로 고른 사람 주변부터 보여 준다.
    const n = byId.get(current) || me;
    if (whole !== true && goal.k < 0.62) { goal.k = 0.78; goal.x = c.x + c.w / 2 - n.x * goal.k; goal.y = c.y + c.h / 2 - n.y * goal.k; }
  }
  function reveal(n) {
    const c = clear(), x = goal.x + n.x * goal.k, y = goal.y + n.y * goal.k, m = 70;
    if (x < c.x + m || x > c.x + c.w - m) goal.x += c.x + c.w / 2 - x;
    if (y < c.y + m || y > c.y + c.h - m) goal.y += c.y + c.h / 2 - y;
    kick();
  }
  function zoom(f, cx = clear().w / 2, cy = clear().y + clear().h / 2) {
    const k = Math.max(0.2, Math.min(2.5, goal.k * f));
    goal.x = cx - ((cx - goal.x) * k) / goal.k; goal.y = cy - ((cy - goal.y) * k) / goal.k; goal.k = k;
    kick();
  }
  let moved = false;
  const fingers = new Map(), look = { x: 0, y: 0, tx: 0, ty: 0 };
  graph.addEventListener('pointerdown', (e) => { if (!fingers.size) moved = false; fingers.set(e.pointerId, [e.clientX, e.clientY]); });
  window.addEventListener('pointermove', (e) => {
    if (e.pointerType === 'mouse') { look.tx = e.clientX / innerWidth - 0.5; look.ty = e.clientY / innerHeight - 0.5; }
    const p = fingers.get(e.pointerId);
    if (!p) return;
    const dx = e.clientX - p[0], dy = e.clientY - p[1];
    if (!moved && Math.hypot(dx, dy) < 5) return;
    moved = touched = true;
    graph.classList.add('drag');
    if (fingers.size === 2) {
      const [q] = [...fingers].filter(([id]) => id !== e.pointerId).map(([, v]) => v);
      const r = graph.getBoundingClientRect();
      const was = Math.hypot(p[0] - q[0], p[1] - q[1]) || 1, now = Math.hypot(e.clientX - q[0], e.clientY - q[1]) || 1;
      zoom(now / was, (e.clientX + q[0]) / 2 - r.left, (e.clientY + q[1]) / 2 - r.top);
    } else { goal.x += dx; goal.y += dy; view.x += dx; view.y += dy; kick(); }
    fingers.set(e.pointerId, [e.clientX, e.clientY]);
  });
  for (const t of ['pointerup', 'pointercancel']) window.addEventListener(t, (e) => { fingers.delete(e.pointerId); if (!fingers.size) graph.classList.remove('drag'); });
  graph.addEventListener('wheel', (e) => {
    if (narrow.matches && !e.ctrlKey) return;
    e.preventDefault();
    touched = true;
    const r = graph.getBoundingClientRect();
    zoom(Math.exp(-e.deltaY * 0.0015), e.clientX - r.left, e.clientY - r.top);
  }, { passive: false });
  $('zoom-in').onclick = () => { touched = true; zoom(1.25); };
  $('zoom-out').onclick = () => { touched = true; zoom(0.8); };
  $('zoom-fit').onclick = () => { touched = false; fit(true); kick(); };
  // 화면이나 인물 파일의 크기가 바뀌면 다시 맞춘다. 직접 옮기거나 확대한 뒤에는 건드리지 않는다.
  const refit = new ResizeObserver(() => { if (!touched) fit(); kick(); });
  refit.observe(graph); refit.observe(panel);

  /* ---------- 그리기 ---------- */
  const ICE = '127,227,245', SIG = '255,107,61';
  const sky = FX.canvas($('sky'), () => kick());
  const born = performance.now() + (booting ? 2250 : 120);
  let locked = 0, dirty = true;
  const kick = () => { dirty = true; };
  const ease = (p) => 1 - Math.pow(1 - Math.max(0, Math.min(1, p)), 3);
  FX.onMotion.push(kick);
  // 선은 살짝 휘어 있다. p는 0(시작)부터 1(끝).
  function bend(l) {
    const mx = (l.a.sx + l.b.sx) / 2, my = (l.a.sy + l.b.sy) / 2, dx = l.b.sx - l.a.sx, dy = l.b.sy - l.a.sy, c = l.me ? 0.06 : 0.2;
    return [mx - dy * c, my + dx * c];
  }
  const along = (l, q, p) => [(1 - p) ** 2 * l.a.sx + 2 * p * (1 - p) * q[0] + p * p * l.b.sx, (1 - p) ** 2 * l.a.sy + 2 * p * (1 - p) * q[1] + p * p * l.b.sy];

  function paint(now) {
    const { g, w, h } = sky, still = FX.still, t = still ? 8 : now / 1000, k = view.k, m = Math.max(k, Math.min(0.95, k * 1.4)); // m은 인물 계기판의 화면 크기
    if (!w) return;
    g.clearRect(0, 0, w, h);
    const intro = still ? 1 : ease((now - born) / 1100), fly = still || !booting ? 1 : ease(now / 2400);
    const cx = view.x + me.x * k, cy = view.y + me.y * k;
    const R = Math.max(300, Math.min(w, h) * 0.46) * (0.6 + 0.4 * k) * (3 - 2 * fly);
    FX.globe(g, cx + look.x * -46, cy + look.y * -30, R, t * 0.07 + look.x * 0.35, 0.42 + look.y * 0.25, 0.85);

    // 기울어진 원판: 눈금 고리와 도는 탐지선
    g.save(); g.translate(cx, cy); g.scale(1, 0.62);
    g.lineWidth = 1;
    const rings = Math.max(1, ...nodes.map((n) => n.ring || 0));
    if (intro > 0) for (let r = 1; r <= rings; r++) {
      const q = r * 285 * k * intro, a = t * (r % 2 ? 0.03 : -0.02);
      g.strokeStyle = `rgba(${ICE},.2)`;
      g.beginPath(); g.arc(0, 0, q, 0, 7); g.stroke();
      g.strokeStyle = `rgba(${ICE},.4)`; g.beginPath();
      for (let i = 0; i < 72; i++) { const u = a + (i * Math.PI) / 36, o = q + (i % 6 ? 5 : 13); g.moveTo(Math.cos(u) * q, Math.sin(u) * q); g.lineTo(Math.cos(u) * o, Math.sin(u) * o); }
      g.stroke();
      g.strokeStyle = `rgba(${SIG},.75)`; g.lineWidth = 2; g.beginPath(); g.arc(0, 0, q + 20, -a * 9 + r, -a * 9 + r + 0.5); g.stroke(); g.lineWidth = 1;
    }
    const far = (rings * 285 + 60) * k * intro, beam = (t * 0.75) % (Math.PI * 2);
    if (!still && far > 1) {
      const c = g.createConicGradient(beam, 0, 0);
      c.addColorStop(0, `rgba(${ICE},0)`); c.addColorStop(0.8, `rgba(${ICE},0)`); c.addColorStop(1, `rgba(${ICE},.26)`);
      g.fillStyle = c; g.beginPath(); g.arc(0, 0, far, 0, 7); g.fill();
      g.strokeStyle = `rgba(${ICE},.7)`; g.beginPath(); g.moveTo(0, 0); g.lineTo(Math.cos(beam) * far, Math.sin(beam) * far); g.stroke();
    }
    g.restore();

    // 관계선과 그 위를 흐르는 신호
    for (const l of links) {
      const hot = l.a.id === current || l.b.id === current, q = bend(l), n = l.a === me ? l.b : l.a, f = l.me ? fresh(n) : 0.8;
      const quiet_ = l.me && f < 0.67;
      g.strokeStyle = hot ? `rgba(${SIG},${0.95 * intro})` : l.me ? `rgba(${ICE},${(0.1 + f * 0.16) * intro})` : `rgba(${ICE},${0.7 * intro})`;
      g.lineWidth = hot ? 2 : l.me ? 1 : 1.6;
      g.setLineDash(quiet_ && !hot ? [3, 7] : []);
      g.beginPath(); g.moveTo(l.a.sx, l.a.sy); g.quadraticCurveTo(q[0], q[1], l.b.sx, l.b.sy); g.stroke();
      if (still || (f <= 0 && !hot)) continue;
      const pace = hot ? 0.75 : 0.12 + f * 0.4, p = (t * pace + (l.seed ??= Math.random())) % 1;
      for (let i = 0; i < 7; i++) {
        const v = p - i * 0.018;
        if (v < 0) break;
        const [x, y] = along(l, q, v);
        g.fillStyle = `rgba(${hot ? SIG : ICE},${(1 - i / 7) * (hot ? 1 : 0.35 + f * 0.6) * intro})`;
        g.beginPath(); g.arc(x, y, (hot ? 3.2 : 2.4) * (1 - i / 9), 0, 7); g.fill();
      }
    }
    g.setLineDash([]);

    // 탐지선이 지나간 인물은 한 번 울린다.
    if (!still) for (const n of nodes) {
      const u = Math.atan2((n.sy - cy) / 0.62, n.sx - cx), gone = (((beam - u) % (Math.PI * 2)) + Math.PI * 2) % (Math.PI * 2);
      if (gone > 0.9) continue;
      g.strokeStyle = `rgba(${ICE},${(1 - gone / 0.9) * 0.8 * intro})`; g.lineWidth = 1.5;
      g.beginPath(); g.arc(n.sx, n.sy, (27 + gone * 26) * m, 0, 7); g.stroke();
    }

    // 조준: 네 꺾쇠가 좁혀 들어와 고정되고, 인물 파일까지 선이 이어진다.
    const n = byId.get(current);
    if (n && intro > 0.9) {
      const p = still ? 1 : ease((now - Math.max(locked, born + 900)) / 620), s = (44 + 150 * (1 - p)) * m, x = n.sx, y = n.sy;
      g.save(); g.translate(x, y); g.rotate((1 - p) * 1.6);
      g.strokeStyle = `rgba(${SIG},${p})`; g.lineWidth = 2.5; g.beginPath();
      for (const [i, j] of [[-1, -1], [1, -1], [1, 1], [-1, 1]]) { g.moveTo(i * s, j * s * 0.62); g.lineTo(i * s, j * s); g.lineTo(i * s * 0.62, j * s); }
      g.stroke(); g.restore();
      g.lineWidth = 1.5;
      for (const [r, a, v] of [[52, 1.2, 0.6], [58, 0.7, -0.9]]) { g.beginPath(); g.arc(x, y, r * m, t * v, t * v + a); g.stroke(); g.beginPath(); g.arc(x, y, r * m, t * v + Math.PI, t * v + Math.PI + a); g.stroke(); }
      if (!narrow.matches && panel.offsetHeight) {
        const tx = panel.offsetLeft + 60, ty = panel.offsetTop, sx = x - s, sy = y + s * 0.8, mid = Math.max(sy, ty - 34);
        if (sy < ty) {
          const run = still ? 1 : ease((now - Math.max(locked, born + 900) - 420) / 420);
          const pts = [[sx, sy], [Math.min(sx, tx + 40), mid], [tx, mid], [tx, ty]].filter((_, i) => i !== 1 || sx > tx + 40);
          const lens = pts.slice(1).map((q, i) => Math.hypot(q[0] - pts[i][0], q[1] - pts[i][1]));
          g.setLineDash([lens.reduce((a, b) => a + b, 0) * run, 1e5]);
          g.strokeStyle = `rgba(${SIG},.8)`; g.lineWidth = 1.2; g.beginPath(); pts.forEach((q, i) => g[i ? 'lineTo' : 'moveTo'](...q)); g.stroke(); g.setLineDash([]);
        }
      }
    }
  }

  function frame(now) {
    requestAnimationFrame(frame);
    if (document.hidden || (FX.still && !dirty)) return;
    dirty = false;
    const e = FX.still ? 1 : 0.1;
    for (const key of ['x', 'y', 'k']) view[key] += (goal[key] - view[key]) * e;
    if (FX.still) look.x = look.y = 0; else { look.x += (look.tx - look.x) * 0.05; look.y += (look.ty - look.y) * 0.05; }
    world.style.transform = `translate(${view.x}px,${view.y}px) scale(${view.k})`;
    // 멀리서 봐도 이름이 읽히도록 덜 줄인다.
    const size = Math.max(1, Math.min(1.4, 0.95 / view.k)).toFixed(3);
    all.forEach((n, i) => {
      // 처음에는 '나'에게서 한 명씩 튀어나온다.
      const p = FX.still || n.self ? 1 : ease((now - born - Math.min(i * 45, 900)) / 700);
      const x = n.x * p + look.x * n.z * -34, y = n.y * p + look.y * n.z * -24;
      n.sx = view.x + x * view.k; n.sy = view.y + y * view.k;
      const css = `translate(${x.toFixed(1)}px,${y.toFixed(1)}px) scale(${size})`;
      if (n.css !== css) { n.css = css; n.el.style.transform = css; }
      if (n.p !== p) { n.p = p; n.el.style.visibility = p > 0.02 ? '' : 'hidden'; }
    });
    paint(now);
    wave(now);
  }

  /* ---------- 선택한 인물 ---------- */
  function mark(id) {
    const near = new Set([id, 0]);
    for (const l of links) if (l.a.id === id || l.b.id === id) { near.add(l.a.id); near.add(l.b.id); }
    for (const n of all) { n.el.classList.toggle('on', n.id === id); n.el.classList.toggle('meh', !near.has(n.id)); n.el.classList.remove('alert'); }
    $('late')?.setAttribute('aria-pressed', 'false');
    locked = performance.now();
    if (touched) reveal(byId.get(id)); else fit();
    kick();
  }
  async function select(id) {
    current = id;
    if (byId.has(id)) mark(id);
    try {
      const p = await api('analyst/person/' + id);
      if (current === id) showPerson(p);
    } catch (e) { panel.replaceChildren(el('div', 'hint', e.message)); }
  }
  let shown = null;
  function showPerson(p) {
    const file = el('div', 'file' + (shown === p.id ? '' : ' new')), shot = el('div', 'shot'), info = el('div', 'info');
    if (p.photo) { const i = el('img'); i.src = p.photo; i.alt = p.name + ' 사진'; shot.append(i); } else shot.append(el('i', '', [...p.name][0] || '?'));
    const who = el('div', 'who'), name = el('b', '', p.name);
    who.append(name);
    if (p.label) who.append(el('span', '', p.label));
    const node = byId.get(p.id);
    if (node && node.photo !== p.photo) setFace(node, p.photo);
    const facts = el('div', 'facts'), values = [name];
    for (const [k, v] of [['마지막 연락', p.last || '기록 없음'], ['생일', p.birthday], ['직장', p.work], ['다음 알림', p.reminder], ['관계', p.relations.join(', ')]]) {
      if (!v) continue;
      const d = el('div'), b = el('span', '', v); d.append(el('small', '', k), b); facts.append(d); values.push(b);
    }
    info.append(who, facts);
    // 최근 1년 연락을 한 주에 막대 하나로 보여 준다. 오른쪽 끝이 이번 주다.
    const weeks = [...p.weeks].reverse(), top = Math.max(1, ...weeks), sum = weeks.reduce((a, b) => a + b, 0), sig = el('div', 'sig');
    sig.setAttribute('role', 'img'); sig.setAttribute('aria-label', `최근 1년 동안 연락 ${sum}번`);
    weeks.forEach((c, i) => { const b = el('i', c ? 'hit' : ''); if (c) b.style.height = 30 + (c / top) * 70 + '%'; b.style.setProperty('--i', i); sig.append(b); });
    const cap = el('div', 'sig-cap'); cap.append(el('span', '', '1년 전'), el('span', '', sum ? `최근 1년 연락 ${sum}번` : '최근 1년 연락 기록이 없어요'), el('span', '', '이번 주'));
    info.append(sig, cap);
    const more = el('div', 'more'), text = el('p');
    if (p.activity) text.append(el('span', '', p.activity.date + ' '), p.activity.text);
    if (p.activity && p.note) text.append(el('br'));
    if (p.note) text.append(el('span', '', '메모 '), p.note);
    const a = el('a', '', '기록 전체 보기'); a.href = p.url;
    more.append(text);
    if (p.canUpload) more.append(uploader(p));
    more.append(a);
    file.append(shot);
    if (p.photos.length > 1 || (p.photos.length && !p.photo)) file.append(gallery(p));
    file.append(info, more);
    panel.replaceChildren(file);
    if (shown !== p.id) { values.forEach((v) => FX.decode(v)); $('say').textContent = `${p.name} 파일을 열었어요`; }
    shown = p.id;
  }
  if ($('late')) $('late').onclick = (e) => {
    const on = e.currentTarget.getAttribute('aria-pressed') !== 'true';
    e.currentTarget.setAttribute('aria-pressed', on);
    for (const n of nodes) { const hit = on && n.el.classList.contains('far'); n.el.classList.toggle('alert', hit); n.el.classList.toggle('meh', on && !hit); }
    if (on) { touched = false; fit(true); kick(); } else if (byId.has(current)) mark(current);
  };
  const seek = (v) => nodes.filter((n) => v && n.name.replace(/\s/g, '').toLowerCase().includes(v.replace(/\s/g, '').toLowerCase()));
  $('find-text').addEventListener('input', (e) => {
    const v = e.target.value.trim(), hits = new Set(seek(v));
    if (!v) { if (byId.has(current)) mark(current); return; }
    for (const n of nodes) { n.el.classList.toggle('meh', !hits.has(n)); n.el.classList.remove('alert'); }
  });
  $('find').addEventListener('submit', (e) => { e.preventDefault(); const [n] = seek($('find-text').value.trim()); if (n) select(n.id); else $('say').textContent = '찾는 이름이 없어요'; });

  /* ---------- AI 파형 ---------- */
  const band = FX.canvas($('wave'), () => kick());
  let power = 0.3, want = 0.3;
  function wave(now) {
    const { g, w, h } = band, t = FX.still ? 3 : now / 1000;
    power += (want - power) * 0.07;
    g.clearRect(0, 0, w, h);
    for (let l = 0; l < 4; l++) {
      g.strokeStyle = l ? `rgba(${ICE},${0.5 - l * 0.12})` : want > 0.5 ? `rgb(${SIG})` : `rgb(${ICE})`;
      g.lineWidth = l ? 1 : 2; g.beginPath();
      for (let x = 0; x <= w; x += 3) {
        const u = x / w, env = Math.sin(u * Math.PI) ** 2;
        const y = Math.sin(u * 17 + t * (3 + l) + l) * 0.55 + Math.sin(u * 41 - t * (5 - l)) * 0.3 * power * 2 + Math.sin(u * 7 + t * 1.3 + l * 2) * 0.35;
        g[x ? 'lineTo' : 'moveTo'](x, h / 2 + y * env * h * 0.42 * (0.35 + power));
      }
      g.stroke();
    }
  }

  /* ---------- 사진 ---------- */
  // 올리기 전에 긴 쪽 1600px로 줄인다. 다시 그리면서 촬영 위치 같은 정보도 빠진다.
  async function shrink(file) {
    let bmp;
    try { bmp = await createImageBitmap(file, { imageOrientation: 'from-image' }); } catch { throw new Error(`${file.name}: 이 브라우저가 열 수 없는 사진이에요. JPG나 PNG로 바꿔서 올려 주세요.`); }
    const k = Math.min(1, 1600 / Math.max(bmp.width, bmp.height));
    const c = document.createElement('canvas');
    c.width = Math.max(1, Math.round(bmp.width * k)); c.height = Math.max(1, Math.round(bmp.height * k));
    const g = c.getContext('2d');
    g.fillStyle = '#fff'; g.fillRect(0, 0, c.width, c.height);
    g.drawImage(bmp, 0, 0, c.width, c.height);
    const blob = await new Promise((r) => c.toBlob(r, 'image/jpeg', 0.88));
    return new File([blob], file.name.replace(/\.[^.]*$/, '') + '.jpg', { type: 'image/jpeg' });
  }
  function uploader(p, onDone) {
    const label = el('label', 'upload'), input = el('input'), text = el('span', '', '사진 올리기');
    input.type = 'file'; input.accept = 'image/*'; input.multiple = true;
    input.addEventListener('change', async () => {
      const files = [...input.files];
      if (!files.length) return;
      input.disabled = true;
      let last = null, done = 0;
      const errors = [];
      for (const f of files) {
        text.textContent = `올리는 중 ${done + errors.length + 1}/${files.length}`;
        try {
          const body = new FormData();
          body.append('photo', await shrink(f));
          last = await api(`analyst/person/${p.id}/photo`, body);
          done++;
        } catch (e) { errors.push(e.message); }
      }
      input.disabled = false; input.value = '';
      text.textContent = '사진 올리기';
      if (last && current === p.id) showPerson(last);
      if (done && onDone) onDone(`사진 ${done}장을 저장했어요.`);
      for (const m of new Set(errors)) put(el('div', '', m));
    });
    label.append(input, text);
    return label;
  }
  function gallery(p) {
    const box = el('div', 'photos');
    for (const ph of p.photos) {
      const b = el('button', ph.face ? 'face' : ''), i = el('img');
      b.type = 'button'; b.title = ph.face ? '지금 대표 사진' : '대표 사진으로 쓰기';
      b.setAttribute('aria-label', b.title); b.disabled = ph.face;
      i.src = ph.url; i.alt = ''; i.loading = 'lazy';
      b.append(i);
      b.onclick = async () => {
        try { const r = await api(`analyst/person/${p.id}/photo/${ph.id}`, null, 'PUT'); if (current === p.id) showPerson(r); } catch (e) { put(el('div', '', e.message)); }
      };
      box.append(b);
    }
    return box;
  }

  /* ---------- 전용 AI ---------- */
  const log = $('log'), form = $('ask'), field = $('ask-text');
  const put = (e) => { log.append(e); log.scrollTop = log.scrollHeight; return e; };
  let busy = false;

  async function ask(text, picks = []) {
    if (busy) return;
    busy = true;
    form.querySelector('button').disabled = true;
    if (!picks.length) put(el('div', 'mine', text));
    want = 1;
    const wait = put(el('div', '', '확인하는 중이에요…'));
    const slow = setTimeout(() => { wait.textContent = 'AI가 생각하는 중이에요. 처음 부를 때는 더 걸려요…'; }, 6000);
    try {
      const r = await api('analyst/command', { text, picks });
      wait.remove();
      reply(r, text);
    } catch (e) { wait.textContent = e.message; }
    clearTimeout(slow);
    want = 0.3; power = Math.max(power, 0.7);
    busy = false;
    form.querySelector('button').disabled = false;
  }

  function rows(items, onPick) {
    const box = el('div');
    for (const it of items) {
      const act = onPick || it.person || it.example;
      const row = el(act ? 'button' : 'div', 'row');
      row.append(el('span', '', it.title));
      if (it.meta) row.append(el('span', '', it.meta));
      if (act) {
        row.type = 'button';
        row.onclick = () => {
          if (onPick) onPick(it, box);
          else if (it.example) { field.value = it.title; field.focus(); } else select(it.person);
        };
      }
      box.append(row);
    }
    return box;
  }

  function reply(r, text) {
    if (r.type === 'confirm') return confirmCard(r);
    const box = el('div');
    if (r.type === 'photo') {
      current = r.id;
      if (byId.has(r.id)) mark(r.id);
      showPerson(r);
      const card = el('div', 'card'), btns = el('div', 'btns');
      btns.append(uploader(r, (m) => { btns.replaceWith(el('div', '', m)); card.classList.add('off'); }));
      card.append(el('h3', '', '사진 추가'), el('dl', '', r.name), btns);
      return put(card);
    }
    if (r.type === 'person') {
      box.append(`${r.name}의 기록이에요. `);
      const bits = [['마지막 연락', r.last || '기록 없음'], ['생일', r.birthday], ['다음 알림', r.reminder]].filter((b) => b[1]);
      box.append(rows(bits.map(([title, meta]) => ({ title, meta }))));
      current = r.id;
      if (byId.has(r.id)) mark(r.id);
      showPerson(r);
    } else {
      box.append(el('div', '', r.text));
      if (r.type === 'choose') {
        box.append(rows(r.items, (it, list) => {
          list.querySelectorAll('button').forEach((b) => { b.disabled = true; });
          ask(text, [...(r.picks || []), it.id]);
        }));
      } else if (r.items) box.append(rows(r.items));
    }
    put(box);
  }

  function confirmCard(r) {
    const card = el('div', 'card'), dl = el('dl'), btns = el('div', 'btns');
    for (const [k, v] of r.rows) dl.append(el('dt', '', k), el('dd', '', v));
    const go = el('button', 'go', '저장'), no = el('button', '', '취소');
    go.type = no.type = 'button';
    const finish = (msg) => { btns.replaceWith(el('div', '', msg)); card.classList.add('off'); };
    no.onclick = () => finish('취소했어요. 저장된 것은 없어요.');
    go.onclick = async () => {
      go.disabled = no.disabled = true;
      try {
        const d = await api('analyst/execute', r.payload);
        finish(d.text);
        if (d.reload) setTimeout(() => location.reload(), 900);
        else if (d.person) select(d.person);
      } catch (e) {
        go.disabled = no.disabled = false;
        put(el('div', '', e.message));
      }
    };
    btns.append(go, no);
    card.append(el('h3', '', r.title), dl, btns);
    put(card);
  }

  form.addEventListener('submit', (e) => {
    e.preventDefault();
    const t = field.value.trim();
    if (!t || busy) return;
    field.value = '';
    ask(t);
  });

  // 아무 데나 누르거나 자판을 치면 접속 장면을 건너뛴다.
  if (booting) {
    const end = () => { document.body.classList.remove('booting'); };
    setTimeout(end, 3400);
    for (const t of ['pointerdown', 'keydown']) addEventListener(t, end, { once: true });
  }
  layout(); draw(); fit();
  Object.assign(view, goal);
  requestAnimationFrame(frame);
  reply({ type: 'list', text: '이렇게 말해 보세요.', items: ['한 달 넘게 연락 안 한 사람', '다가오는 알림', '도움말'].map((title) => ({ title, example: true })) });
  const first = nodes.filter((n) => !n.partial).sort((a, b) => (a.days ?? 1e9) - (b.days ?? 1e9))[0];
  if (first) select(first.id);
  else panel.append(el('div', 'hint', '"인물 추가: 홍길동"처럼 오른쪽에 적거나 왼쪽의 인물 추가를 누르면 여기에 나타나요.'));
})();
