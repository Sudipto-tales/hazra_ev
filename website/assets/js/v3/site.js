/* ══════════════════════════════════════════════════════════════════
   v3/site.js — shared chrome behaviour for every public page
   header (dropdowns, mobile panel, hide-on-scroll), theme toggle,
   scroll progress, reveal-on-scroll, kicker scramble, cursor + magnetic
   buttons, footer wordmark. Everything is namespaced .hz-* / #hz*, so
   the legacy script.js (still loaded on secondary pages) never sees it.
   ══════════════════════════════════════════════════════════════════ */
(() => {
  'use strict';
  const $ = (s, r = document) => r.querySelector(s);
  const $$ = (s, r = document) => [...r.querySelectorAll(s)];
  const root = document.documentElement;
  const reduce = matchMedia('(prefers-reduced-motion:reduce)').matches;
  const fine = matchMedia('(hover:hover) and (pointer:fine)').matches;
  const mobileNav = matchMedia('(max-width:1180px)');
  root.classList.add('js');

  /* ── theme ── same 'theme' key as the legacy script, so the choice survives navigation */
  const setTheme = t => {
    root.dataset.theme = t;
    try { localStorage.setItem('theme', t); localStorage.removeItem('vm-theme'); } catch (e) {}
    const b = $('#hzTheme');
    if (b) b.setAttribute('aria-label', t === 'dark' ? 'Switch to light mode' : 'Switch to dark mode');
  };
  $('#hzTheme')?.addEventListener('click', e => {
    e.preventDefault(); e.stopPropagation();
    setTheme(root.dataset.theme === 'dark' ? 'light' : 'dark');
  });

  /* ── header ── */
  const nav = $('#hzNav');
  const burger = $('#hzBurger');
  const grps = $$('.hz-grp');
  /* the mobile drawer scrolls itself: keep Lenis (home page smooth-scroll) from
     hijacking wheel/touch over it, or opened submenus can't be scrolled into view */
  $('#hzLinks')?.setAttribute('data-lenis-prevent', '');
  const openGrp = (g, on) => { g.classList.toggle('open', on); $('button', g)?.setAttribute('aria-expanded', String(on)); };
  const closeGrps = except => grps.forEach(g => g !== except && openGrp(g, false));
  const setMenu = on => {
    nav?.classList.toggle('open', on);
    document.body.classList.toggle('hz-lock', on);
    if (burger) {
      burger.setAttribute('aria-expanded', String(on));
      burger.setAttribute('aria-label', on ? 'Close menu' : 'Open menu');
      burger.innerHTML = `<i data-lucide="${on ? 'x' : 'menu'}"></i>`;
      window.lucide?.createIcons();
    }
    if (!on) closeGrps();
  };
  grps.forEach(g => {
    const t = $('button', g);
    t?.addEventListener('click', e => { e.preventDefault(); e.stopPropagation(); const on = !g.classList.contains('open'); closeGrps(g); openGrp(g, on); });
    g.addEventListener('pointerenter', e => { if (e.pointerType !== 'mouse' || mobileNav.matches) return; closeGrps(g); openGrp(g, true); });
    g.addEventListener('pointerleave', e => { if (e.pointerType !== 'mouse' || mobileNav.matches) return; openGrp(g, false); });
  });
  burger?.addEventListener('click', e => { e.stopPropagation(); setMenu(!nav.classList.contains('open')); });
  document.addEventListener('click', e => { if (!e.target.closest('#hzNav')) { closeGrps(); if (nav?.classList.contains('open')) setMenu(false); } });
  document.addEventListener('keydown', e => { if (e.key === 'Escape') { closeGrps(); setMenu(false); } });
  $$('#hzLinks a').forEach(a => a.addEventListener('click', () => setMenu(false)));
  mobileNav.addEventListener('change', () => setMenu(false));

  /* ── scroll: progress bar, solid/hidden header ── */
  const sbar = $('#hzSbar');
  let lastY = scrollY;
  const onScroll = () => {
    const y = scrollY, docH = root.scrollHeight - innerHeight;
    sbar?.style.setProperty('--sp', docH > 0 ? (y / docH).toFixed(4) : 0);
    if (nav) {
      nav.classList.toggle('solid', y > 10);
      if (!nav.classList.contains('open') && !grps.some(g => g.classList.contains('open')))
        nav.classList.toggle('hide', y > lastY && y > 400);
      if (y < lastY) nav.classList.remove('hide');
    }
    lastY = y;
  };
  addEventListener('scroll', onScroll, { passive: true });
  onScroll();

  /* ── kicker scramble ── */
  const GLYPH = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789#%&';
  const scramble = el => {
    const node = [...el.childNodes].find(n => n.nodeType === 3 && n.textContent.trim());
    if (!node || reduce) return;
    const final = node.textContent; let f = 0; const total = final.length + 10;
    (function step() {
      node.textContent = final.split('').map((c, i) => c === ' ' ? ' ' : i < f - 10 ? c : (i < f ? GLYPH[Math.random() * GLYPH.length | 0] : c)).join('');
      if (++f <= total) setTimeout(step, 28); else node.textContent = final;
    })();
  };

  /* ── reveal observer ──
     clip / iris / rise start with zero visible area, so the observer
     would never see them — watch their parent instead. */
  const hooks = [];
  window.hzReveal = fn => hooks.push(fn);
  const proxy = new Map();
  const show = t => { t.classList.add('in'); if (t.matches('.scr')) scramble(t); hooks.forEach(h => h(t)); };
  if ('IntersectionObserver' in window && !reduce) {
    const io = new IntersectionObserver(es => es.forEach(e => {
      if (!e.isIntersecting) return;
      (proxy.get(e.target) || [e.target]).forEach(show);
      io.unobserve(e.target);
    }), { threshold: .12, rootMargin: '0px 0px -6% 0px' });
    window.hzObserve = el => {
      if (/clip|iris|rise/.test(el.dataset.anim || '')) { const p = el.parentElement; proxy.set(p, [...(proxy.get(p) || []), el]); io.observe(p); }
      else io.observe(el);
    };
  } else {
    window.hzObserve = show;
  }
  $$('[data-anim],.scr,[data-reveal]').forEach(el => window.hzObserve(el));

  /* ── footer wordmark letters ── */
  const mark = $('#hzMark');
  if (mark) mark.innerHTML = [...mark.textContent.trim()].map(c => `<span>${c}</span>`).join('');

  /* ── cursor + magnetic buttons (fine pointers only) ── */
  if (fine && !reduce) {
    root.classList.add('hz-fine');
    const cur = $('#hzCur'), ring = $('#hzRing');
    let mx = -100, my = -100, rx = mx, ry = my;
    addEventListener('mousemove', e => { mx = e.clientX; my = e.clientY; if (cur) cur.style.transform = `translate(${mx - 4}px,${my - 4}px)`; window.hzMouse = { x: mx, y: my }; }, { passive: true });
    document.addEventListener('mouseover', e => {
      if (!ring) return;
      const c = e.target.closest('[data-cursor]'), a = e.target.closest('a,button,[role=button]');
      ring.classList.toggle('big', !!c); ring.textContent = c ? c.dataset.cursor : ''; ring.classList.toggle('hov', !c && !!a);
    });
    $$('.mag').forEach(m => {
      m.addEventListener('mousemove', e => { const r = m.getBoundingClientRect(); m.style.transform = `translate(${(e.clientX - r.left - r.width / 2) * .25}px,${(e.clientY - r.top - r.height / 2) * .35}px)`; });
      m.addEventListener('mouseleave', () => { m.style.transform = ''; });
    });
    (function loop() {
      rx += (mx - rx) * .16; ry += (my - ry) * .16;
      if (ring) ring.style.transform = `translate(${rx}px,${ry}px) translate(-50%,-50%)`;
      requestAnimationFrame(loop);
    })();
  }

  window.lucide?.createIcons();
})();
