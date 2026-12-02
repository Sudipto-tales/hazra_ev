/* ══════════════════════════════════════════════════════════════════
   v3/pages.js — motion for every secondary page (not home)
   Runs after v3/site.js. Pure progressive enhancement: the markup is
   untouched server-side, so without JS every page still reads fine.

     1. stage    — first hero becomes a framed stage + motion-graphics
                   layer (orbs, flowing energy lines, streaks, sparks,
                   spinning badge), breadcrumb, word-rise title
     2. ribbon   — tilted marquee under the stage
     3. cards    — pointer spotlight + gradient edge (delegated, so
                   cards rendered later by page scripts get it too)
     4. reveals  — staggered entrance for headings, cards and images,
                   done with WAAPI so no lingering transform fights
                   the cards' own hover states
     5. counters — stat numbers count up once in view
     6. magnet   — buttons lean towards the pointer
   ══════════════════════════════════════════════════════════════════ */
(() => {
  'use strict';
  const $ = (s, r = document) => r.querySelector(s);
  const $$ = (s, r = document) => [...r.querySelectorAll(s)];
  const reduce = matchMedia('(prefers-reduced-motion:reduce)').matches;
  const fine = matchMedia('(hover:hover) and (pointer:fine)').matches;
  const body = document.body;
  if (!body.classList.contains('hz-legacy')) return;

  /* ── 1. STAGE ─────────────────────────────────────────────── */
  const DARK = ['.hero', '.gal-hero', '.dl-hero'];
  const PHOTO = ['.bl-banner', '.car-banner', '.ct-hero', '.fx-hero', '.story-hero'];
  const LIGHT = ['.bd-hero', '.wf-hero', '.wp-hero', '.pl-show', '#hero', '.car-hero'];
  const isChrome = el => el.closest('#hzNav,.hz-foot,.hz-dock');
  const find = list => list.map(s => $$(s).find(el => !isChrome(el))).filter(Boolean)[0];
  let stage = null, kind = '';
  const firstOf = el => !stage || (stage.compareDocumentPosition(el) & Node.DOCUMENT_POSITION_PRECEDING);
  for (const [k, list] of [['dark', DARK], ['photo', PHOTO], ['light', LIGHT]]) {
    const el = find(list);
    if (el && firstOf(el)) { stage = el; kind = k; }
  }

  /* legal pages have no hero: lift eyebrow + h1 + date line into one */
  const legal = $('.legal-page');
  if (!stage && legal) {
    const s = document.createElement('section');
    s.className = 'hero';
    const h1 = $('h1', legal);
    [$('.legal-eyebrow', legal), h1, h1?.nextElementSibling?.tagName === 'P' ? h1.nextElementSibling : null]
      .filter(Boolean).forEach(n => s.appendChild(n));
    legal.parentNode.insertBefore(s, legal);
    stage = s; kind = 'dark';
  }

  const pageName = () => {
    const h = $('h1', stage || document);
    const t = (document.title.split(/\s[|—–-]\s/)[0] || h?.textContent || '').trim();
    return t.length > 34 ? t.slice(0, 32) + '…' : t;
  };

  const fxLayer = () => {
    const sparks = Array.from({ length: 14 }, () =>
      `<i class="hz-fx__spark" style="--x:${(Math.random() * 100).toFixed(1)}%;--t:${(7 + Math.random() * 7).toFixed(1)}s;--dl:-${(Math.random() * 12).toFixed(1)}s;--dx:${(Math.random() * 120 - 60) | 0}px"></i>`).join('');
    // three "roads" sweeping up from the bottom edge — rails, a dashed
    // current, and a bright pulse that travels the curve
    const roads = [
      'M-20 590 C 260 520, 420 360, 620 330 S 980 250, 1220 120',
      'M-20 520 C 200 470, 520 470, 700 380 S 1000 220, 1220 230',
      'M-20 600 C 380 600, 560 520, 820 470 S 1100 420, 1220 360'
    ];
    const paths = roads.map(d => `<path class="rail" d="${d}"/><path class="flow" d="${d}"/><path class="pulse" d="${d}"/>`).join('');
    return `<div class="hz-fx" aria-hidden="true">
      <i class="hz-fx__orb hz-fx__orb--a"></i><i class="hz-fx__orb hz-fx__orb--b"></i><i class="hz-fx__orb hz-fx__orb--c"></i>
      <i class="hz-fx__grid"></i>
      <div><i class="hz-fx__streak"></i><i class="hz-fx__streak"></i><i class="hz-fx__streak"></i></div>
      <svg class="hz-fx__lines" viewBox="0 0 1200 600" preserveAspectRatio="none">
        <defs><linearGradient id="hzHeat" x1="0" x2="1"><stop offset="0" stop-color="#a41fbf" stop-opacity=".2"/><stop offset=".45" stop-color="#f0532b"/><stop offset="1" stop-color="#f7941d"/></linearGradient></defs>
        ${paths}
      </svg>
      ${sparks}
      <i class="hz-fx__grain"></i>
      <div class="hz-fx__badge"><svg viewBox="0 0 120 120"><defs><path id="hzBadgeC" d="M60 60 m-46 0 a46 46 0 1 1 92 0 a46 46 0 1 1 -92 0"/></defs><text><textPath href="#hzBadgeC" textLength="286" lengthAdjust="spacing">Hazra · Electric · Follow elegant ·</textPath></text></svg><b><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M13 2 3 14h9l-1 8 10-12h-9l1-8z"/></svg></b></div>
    </div>`;
  };

  /* split a plain-text title into rising words; the last word turns
     serif-italic in the heat gradient — the home hero's "elegant" move */
  const splitTitle = h1 => {
    if (!h1 || h1.querySelector('span,em,b,strong,i,a') || h1.dataset.split) return;
    const lines = h1.innerHTML.split(/<br\s*\/?>/i).map(l => l.replace(/<[^>]+>/g, '').trim()).filter(Boolean);
    const words = lines.map(l => l.split(/\s+/));
    const total = words.flat().length;
    if (!total) return;
    h1.setAttribute('aria-label', lines.join(' '));
    let n = 0;
    h1.innerHTML = words.map((ws, li) => ws.map(w => {
      const i = n++;
      const it = total > 1 && i === total - 1;
      return `<span class="hz-w${it ? ' hz-it' : ''}" aria-hidden="true" style="--wi:${i}"><span>${w}</span></span>`;
    }).join(' ') + (li < words.length - 1 ? '<br>' : '')).join('');
    h1.dataset.split = '1';
  };

  if (stage) {
    stage.classList.add('hz-stage', `hz-stage--${kind}`);
    // content sits above the fx layer; only lift children that are in
    // normal flow — absolute bg/veil/glow layers keep their own stacking
    [...stage.children].forEach(c => {
      if (c.getAttribute('aria-hidden') !== 'true' && getComputedStyle(c).position === 'static') c.classList.add('hz-lift');
    });
    if (kind !== 'light') stage.classList.add('hz-stage--frame');
    if (!reduce || kind !== 'light') stage.insertAdjacentHTML('afterbegin', fxLayer());
    const crumb = document.createElement('nav');
    crumb.className = 'hz-crumb';
    crumb.setAttribute('aria-label', 'Breadcrumb');
    const home = $('meta[name="app-base"]')?.content || '/';
    crumb.innerHTML = `<a href="${home}index">Home</a><i></i><b></b>`;
    $('b', crumb).textContent = pageName();
    stage.appendChild(crumb);
    if (kind === 'dark') splitTitle($('h1', stage));
    requestAnimationFrame(() => requestAnimationFrame(() => body.classList.add('hz-ready')));

    // pointer parallax on the orbs
    const fx = $('.hz-fx', stage);
    if (fx && fine && !reduce) {
      stage.addEventListener('pointermove', e => {
        const r = stage.getBoundingClientRect();
        fx.style.setProperty('--px', ((e.clientX - r.left) / r.width - .5).toFixed(3));
        fx.style.setProperty('--py', ((e.clientY - r.top) / r.height - .5).toFixed(3));
      });
    }
    // pause the layer when it scrolls away
    if (fx && 'IntersectionObserver' in window) {
      new IntersectionObserver(([e]) => fx.style.display = e.isIntersecting ? '' : 'none').observe(stage);
    }
  }

  /* ── 2. RIBBON ────────────────────────────────────────────── */
  const RIBBONS = {
    'battery-use': ['Charge smart', 'Park in shade', 'Ride gentle', 'Service on time', 'Longer life', 'More range'],
    'dealership-enquiry': ['Partner with Hazra', 'Pan-India network', 'Training & support', 'Marketing kits', 'Service backed'],
    'become-a-dealer': ['Partner with Hazra', 'Pan-India network', 'Training & support', 'Marketing kits', 'Service backed'],
    'news': ['Newsroom', 'Launches', 'Dealer openings', 'Community', 'Press releases'],
    'gallery': ['Rider meets', 'Deliveries', 'Showrooms', 'Happy owners', 'On the road'],
    'contact': ['Sales', 'Service', 'Dealership', 'Warranty', 'We reply fast'],
    'dealer-locator': ['Find a dealer', 'Book a test ride', 'Service nearby', 'Across India'],
    'warranty-free': ['Register on day one', 'Chassis', 'Motor', 'Controller', 'Free extended cover'],
    'warranty-paid': ['Extra years', 'Chassis', 'Motor', 'Controller', 'Peace of mind'],
    'career': ['Designers', 'Engineers', 'Service leads', 'Storytellers', 'Build the ride'],
    'blog': ['Journal', 'Battery care', 'City routes', 'Dealer stories', 'EV insights'],
    'our-story': ['One frame', 'One battery', 'A stubborn idea', 'Made in Bardhaman', 'Follow elegant'],
    'products': ['Hazra', 'Dynamo', 'Black Panther', 'Oleant', 'Test ride today'],
  };
  const route = (location.pathname.replace(/\/+$/, '').split('/').pop() || '').toLowerCase();
  const words = RIBBONS[route] || (kind === 'dark' ? ['Follow elegant', 'Electric', 'Made for Indian roads', 'Quiet power', 'Hazra EV'] : null);
  if (stage && words && kind !== 'light') {
    const run = words.map(w => `<span>${w}</span>`).join('');
    const rb = document.createElement('div');
    rb.className = 'hz-ribbon';
    rb.setAttribute('aria-hidden', 'true');
    rb.innerHTML = `<div class="hz-ribbon__track">${run}${run}${run}${run}</div>`;
    stage.after(rb);
  }

  /* ── 3. CARDS — spotlight, delegated ──────────────────────── */
  const CARD = '.step,.bd-card,.bd-perk,.ct-step-card,.fx-card,.story-step,.wf-card,.wp-plan,.release-card,.car-job,.news-card,.bl-side-card,.dl-post,.bl-post,.card,.pd-feature,.story-gal__card,.gal-item';
  if (fine && !reduce) {
    let last = null;
    document.addEventListener('pointermove', e => {
      const c = e.target.closest?.(CARD);
      if (!c || isChrome(c)) return;
      if (c !== last) {
        last = c;
        if (!c.querySelector(':scope>.hz-glow')) {
          if (getComputedStyle(c).position === 'static') c.style.position = 'relative';
          c.insertAdjacentHTML('afterbegin', '<span class="hz-glow" aria-hidden="true"></span>');
        }
      }
      const r = c.getBoundingClientRect();
      c.style.setProperty('--mx', `${e.clientX - r.left}px`);
      c.style.setProperty('--my', `${e.clientY - r.top}px`);
    }, { passive: true });
  }

  /* ── 4. REVEALS ───────────────────────────────────────────── */
  const OWN = '.reveal-up,[data-reveal],[data-anim],.is-in,form,.hz-stage,#hzNav,.hz-foot,.hz-dock,.pd-page,[hidden]';
  const skip = el => !!el.closest(OWN) || el.closest('[class*="reveal"]');
  const targets = [];
  const add = (el, how, d = 0) => { if (!skip(el) && !targets.some(t => t.el === el)) targets.push({ el, how, d }); };

  $$('section h2, main h2, .sec__title, .bd-head h2, .ct-sec-head h2').forEach(h => {
    add(h, 'title');
    h.classList.add('hz-uline');
    const cs = getComputedStyle(h);
    if (cs.textAlign === 'center') h.classList.add('hz-c');
  });
  $$('.eyebrow,[class*="__kicker"]').forEach(k => add(k, 'up'));
  // cards stagger within their row
  const groups = new Map();
  $$(CARD).forEach(c => { const p = c.parentElement; groups.set(p, [...(groups.get(p) || []), c]); });
  groups.forEach(list => list.forEach((c, i) => add(c, 'card', (i % 4) * 90)));
  $$('section img').forEach(img => { if (!img.closest(CARD)) add(img.parentElement.tagName === 'PICTURE' ? img.parentElement : img, 'img'); });
  $$('.legal-page>section,.faq__item,.fx-row').forEach((s, i) => add(s, 'up', (i % 3) * 80));

  const FRAMES = {
    up: [{ opacity: 0, transform: 'translateY(36px)' }, { opacity: 1, transform: 'none' }],
    title: [{ opacity: 0, transform: 'translateY(46px)', clipPath: 'inset(0 0 100% 0)' }, { opacity: 1, transform: 'none', clipPath: 'inset(0 0 0% 0)' }],
    card: [{ opacity: 0, transform: 'translateY(60px) scale(.96)' }, { opacity: 1, transform: 'none' }],
    img: [{ opacity: 0, transform: 'scale(1.08)', clipPath: 'inset(12% 8% 12% 8% round 24px)' }, { opacity: 1, transform: 'none', clipPath: 'inset(0 0 0 0 round 0px)' }],
  };
  const play = ({ el, how, d }) => {
    el.classList.remove('hz-pre');
    if (el.classList.contains('hz-uline')) setTimeout(() => el.classList.add('hz-on'), d);
    el.animate?.(FRAMES[how], { duration: how === 'img' ? 1300 : 950, delay: d, easing: 'cubic-bezier(.2,.8,.2,1)', fill: 'backwards' });
  };
  if (!reduce && 'IntersectionObserver' in window && Element.prototype.animate) {
    const byEl = new Map(targets.map(t => [t.el, t]));
    const io = new IntersectionObserver(es => es.forEach(e => {
      if (!e.isIntersecting) return;
      io.unobserve(e.target); play(byEl.get(e.target));
    }), { threshold: .08, rootMargin: '0px 0px -8% 0px' });
    const vh = innerHeight;
    targets.forEach(t => {
      // things already on screen at load just play; no hidden flash
      if (t.el.getBoundingClientRect().top < vh * .92) { play(t); return; }
      t.el.classList.add('hz-pre'); io.observe(t.el);
    });
  } else {
    targets.forEach(t => t.el.classList.contains('hz-uline') && t.el.classList.add('hz-on'));
  }

  // eyebrow text scramble (site.js owns the effect; hand it new targets)
  $$('.eyebrow,.legal-eyebrow,[class*="__eyebrow"],[class*="__tag"]').forEach(k => {
    if (k.closest('#hzNav,.hz-foot') || k.classList.contains('scr')) return;
    k.classList.add('scr', 'in');
    window.hzObserve?.(k);
  });

  /* ── 5. COUNTERS ──────────────────────────────────────────── */
  const counters = $$('[class*="stat"] strong,[class*="stat"] b,[class*="stat__num"],[class*="stats__item"] strong,[class*="__value"]')
    .filter(el => !isChrome(el) && /^\s*[\d.,]+/.test(el.textContent) && !el.children.length);
  const count = el => {
    const raw = el.textContent.trim();
    const m = raw.match(/^([\d.,]+)(.*)$/);
    if (!m) return;
    const target = parseFloat(m[1].replace(/,/g, ''));
    const dec = (m[1].split('.')[1] || '').length;
    const suf = m[2];
    if (!isFinite(target) || target === 0) return;
    const t0 = performance.now(), dur = 1600;
    const step = now => {
      const p = Math.min(1, (now - t0) / dur), e = 1 - Math.pow(1 - p, 4);
      el.textContent = (target * e).toFixed(dec) + suf;
      if (p < 1) requestAnimationFrame(step); else el.textContent = raw;
    };
    requestAnimationFrame(step);
  };
  if (!reduce && 'IntersectionObserver' in window) {
    const io = new IntersectionObserver(es => es.forEach(e => { if (e.isIntersecting) { io.unobserve(e.target); count(e.target); } }), { threshold: .6 });
    counters.forEach(c => io.observe(c));
  }

  /* ── 6. MAGNET ────────────────────────────────────────────── */
  if (fine && !reduce) {
    $$('.btn,.fx-btn,.footer__link,.pd-button').forEach(b => {
      if (isChrome(b)) return;
      b.addEventListener('pointermove', e => {
        const r = b.getBoundingClientRect();
        b.style.translate = `${((e.clientX - r.left - r.width / 2) * .18).toFixed(1)}px ${((e.clientY - r.top - r.height / 2) * .3).toFixed(1)}px`;
      });
      b.addEventListener('pointerleave', () => { b.style.translate = ''; });
    });
  }

  window.lucide?.createIcons();
})();
