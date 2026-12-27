// 모든 화면이 함께 쓰는 움직임: 시계, 글자 해독, 점으로 된 지구, 움직임 끄기
window.FX = (() => {
  'use strict';
  const root = document.documentElement;
  const saved = () => { try { return localStorage.getItem('an-motion'); } catch { return null; } };
  const quiet = matchMedia('(prefers-reduced-motion: reduce)');
  const fx = { still: saved() ? saved() === 'off' : quiet.matches, onMotion: [] };
  root.classList.toggle('still', fx.still);

  const two = (n) => String(n).padStart(2, '0');
  // 원래 화면들은 Vue가 메뉴를 다시 그리므로 요소를 매번 새로 찾는다.
  function tick() {
    const d = new Date();
    const c = document.querySelector('[data-clock]'), e = document.querySelector('[data-date]'), m = document.querySelector('[data-motion]');
    if (c) c.textContent = `${two(d.getHours())}:${two(d.getMinutes())}:${two(d.getSeconds())}`;
    if (e) e.textContent = d.toLocaleDateString('ko-KR', { month: 'long', day: 'numeric', weekday: 'long' });
    if (m) m.textContent = fx.still ? '움직임 켜기' : '움직임 끄기';
  }
  document.addEventListener('click', (e) => {
    if (!e.target.closest('[data-motion]')) return;
    fx.still = !fx.still;
    try { localStorage.setItem('an-motion', fx.still ? 'off' : 'on'); } catch { /* 저장이 막힌 브라우저 */ }
    root.classList.toggle('still', fx.still);
    tick();
    fx.onMotion.forEach((f) => f());
  });

  // 암호가 풀리듯 글자가 하나씩 제자리를 찾는다. 읽어 주는 프로그램에는 처음부터 원래 글을 준다.
  const POOL = '가나다라마바사아자차카타파하거너더러머버서어저처커터퍼허';
  fx.decode = (node, ms = 420) => {
    const text = node.textContent;
    if (fx.still || !text.trim() || text.length > 60) return;
    const run = document.createElement('span'), real = document.createElement('span');
    run.setAttribute('aria-hidden', 'true');
    real.className = 'an-sr'; real.textContent = text;
    node.replaceChildren(run, real);
    const t0 = performance.now(), chars = [...text];
    const step = (t) => {
      const p = Math.min(1, (t - t0) / ms), done = Math.floor(p * chars.length);
      if (!node.isConnected) return;
      if (p >= 1) { node.textContent = text; return; }
      run.textContent = chars.map((c, i) => (i < done || c === ' ' ? c : /[0-9]/.test(c) ? Math.floor(Math.random() * 10) : POOL[Math.floor(Math.random() * POOL.length)])).join('');
      requestAnimationFrame(step);
    };
    requestAnimationFrame(step);
  };

  // 화면 크기에 맞는 캔버스
  fx.canvas = (c, onSize) => {
    const g = c.getContext('2d'), s = { g, w: 0, h: 0 };
    new ResizeObserver(() => {
      const d = Math.min(devicePixelRatio || 1, 2);
      s.w = c.clientWidth; s.h = c.clientHeight;
      c.width = Math.max(1, s.w * d); c.height = Math.max(1, s.h * d);
      g.setTransform(d, 0, 0, d, 0, 0);
      if (onSize) onSize();
    }).observe(c);
    return s;
  };

  // 고르게 흩어진 점으로 된 구. 앞쪽 점은 밝고 뒤쪽은 어둡다.
  const dots = Array.from({ length: 760 }, (_, i) => {
    const y = 1 - (i / 759) * 2, r = Math.sqrt(1 - y * y), a = i * 2.399963;
    return [Math.cos(a) * r, y, Math.sin(a) * r];
  });
  fx.globe = (g, cx, cy, R, turn, tilt, power = 1) => {
    const ct = Math.cos(turn), st = Math.sin(turn), cl = Math.cos(tilt), sl = Math.sin(tilt);
    const spin = (x, y, z) => { const X = x * ct + z * st, Z = z * ct - x * st; return [X, y * cl - Z * sl, y * sl + Z * cl]; };
    g.fillStyle = '#7fe3f5';
    for (const [x, y, z] of dots) {
      const [X, Y, Z] = spin(x, y, z), s = Z > 0 ? 1.9 : 1.2;
      g.globalAlpha = (Z > 0 ? 0.24 + Z * 0.5 : 0.13) * power;
      g.fillRect(cx + X * R - s / 2, cy + Y * R - s / 2, s, s);
    }
    g.strokeStyle = '#7fe3f5'; g.lineWidth = 1;
    for (const lon of [0, 1, 2, 3]) {
      for (const front of [false, true]) {
        g.globalAlpha = (front ? 0.28 : 0.08) * power;
        g.beginPath();
        let pen = false;
        for (let i = 0; i <= 72; i++) {
          const b = (i / 72) * Math.PI * 2, a = (lon * Math.PI) / 4;
          const [X, Y, Z] = spin(Math.sin(b) * Math.cos(a), Math.cos(b), Math.sin(b) * Math.sin(a));
          if (Z > 0 === front) { g[pen ? 'lineTo' : 'moveTo'](cx + X * R, cy + Y * R); pen = true; } else pen = false;
        }
        g.stroke();
      }
    }
    g.globalAlpha = 1;
  };

  function start() {
    tick();
    setInterval(tick, 1000);
    // 로그인 화면 뒤에 도는 지구
    if (document.body.classList.contains('marketing')) {
      const c = document.createElement('canvas');
      c.className = 'an-globe'; c.setAttribute('aria-hidden', 'true');
      document.body.prepend(c);
      const t0 = performance.now();
      const draw = () => {
        if (!s.w) return;
        const t = (performance.now() - t0) / 1000, open = fx.still ? 1 : 1 - Math.pow(1 - Math.min(1, t / 1.6), 3);
        s.g.clearRect(0, 0, s.w, s.h);
        fx.globe(s.g, s.w / 2, s.h / 2, Math.max(260, Math.min(s.w, s.h) * 0.56) * (1.7 - 0.7 * open), t * 0.12, 0.38, open);
      };
      const s = fx.canvas(c, draw);
      const loop = () => { if (!fx.still && !document.hidden) draw(); requestAnimationFrame(loop); };
      requestAnimationFrame(loop);
    }
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
  return fx;
})();
