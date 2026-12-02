/* ══════════════════════════════════════════════════════════════════
   v3/home.js — home page motion, ported from html/index.html (rev 3)
   intro, smooth scroll, split title, odometers, manifesto word-reveal,
   pinned collection track, line-up filter + hover preview, journal
   filter, FAQ, test-ride form, final zoom, marquee skew, parallax.
   Runs after v3/site.js (reveal observer, cursor, header).
   ══════════════════════════════════════════════════════════════════ */
(() => {
  'use strict';
  const $ = (s, r = document) => r.querySelector(s);
  const $$ = (s, r = document) => [...r.querySelectorAll(s)];
  const root = document.documentElement;
  const reduce = matchMedia('(prefers-reduced-motion:reduce)').matches;
  const fine = matchMedia('(hover:hover) and (pointer:fine)').matches;
  const clamp = (v, a = 0, b = 1) => Math.min(Math.max(v, a), b);

  /* ───────── smooth scroll ───────── */
  let lenis = null;
  const startLenis = () => {
    if (lenis || reduce || typeof Lenis === 'undefined') return;
    lenis = new Lenis({ lerp: .1, smoothWheel: true });
    (function raf(t) { lenis.raf(t); requestAnimationFrame(raf); })(performance.now());
  };
  document.addEventListener('click', e => {
    const a = e.target.closest('a[href]');
    if (!a) return;
    const href = a.getAttribute('href');
    const hash = href.startsWith('#') ? href : (a.pathname === location.pathname || /\/index$/.test(a.pathname)) && a.hash && a.origin === location.origin ? a.hash : '';
    if (!hash || hash.length < 2) return;
    const t = document.querySelector(hash);
    if (!t) return;
    e.preventDefault();
    lenis ? lenis.scrollTo(t, { offset: -10 }) : t.scrollIntoView({ behavior: reduce ? 'auto' : 'smooth' });
    if (hash === '#test-ride') setTimeout(() => $('#rideForm input')?.focus({ preventScroll: true }), 900);
  });

  /* ───────── intro (once per session) ───────── */
  const intro = $('#intro');
  const ready = () => { root.classList.remove('intro-on'); root.classList.add('ready'); intro?.remove(); startLenis(); };
  (function () {
    let seen = false; try { seen = sessionStorage.getItem('hz-intro'); } catch (e) {}
    if (reduce || seen || !intro || location.hash) { ready(); return; }
    try { sessionStorage.setItem('hz-intro', '1'); } catch (e) {}
    $('#introWord').innerHTML = [...'HAZRA'].map((c, i) => `<span style="--i:${i}">${c}</span>`).join('');
    const sc = ['#7b2ff7', '#f0532b', '#f7941d', '#12a5e0', '#a41fbf'];
    $('#streaks').innerHTML = Array.from({ length: 18 }, (_, i) => `<i style="top:${(i * 53) % 100}%;width:${15 + (i * 37) % 35}vw;--c:${sc[i % 5]};--t:${.9 + (i % 5) * .3}s;--dl:${-(i * .23)}s"></i>`).join('');
    const bar = $('#introBar'), pct = $('#introPct'), T = 2300, t0 = performance.now(); let done = false;
    const finish = () => {
      if (done) return; done = true; intro.classList.add('full'); pct.textContent = '100'; bar.style.strokeDashoffset = 0;
      setTimeout(() => { intro.classList.add('out'); root.classList.add('ready'); }, 350); setTimeout(ready, 1500);
    };
    (function tick(now) {
      if (done) return; const p = clamp((now - t0) / T), e = 1 - Math.pow(1 - p, 3);
      pct.textContent = String(Math.round(e * 100)).padStart(3, '0'); bar.style.strokeDashoffset = 440 * (1 - e);
      p < 1 ? requestAnimationFrame(tick) : finish();
    })(t0);
    intro.addEventListener('click', finish);
  })();

  /* ───────── text splitting, marquee, odometers ───────── */
  let ci = 0;
  $$('[data-split]').forEach(el => { el.innerHTML = [...el.textContent].map(c => `<span class="ch" style="--i:${ci++}">${c === ' ' ? '&nbsp;' : c}</span>`).join(''); });
  ['#band', '#band2'].forEach(s => { const b = $(s); if (b) b.innerHTML += b.innerHTML; });
  $$('[data-odo]').forEach(el => {
    const sub = el.querySelector('sub');
    el.innerHTML = [...el.dataset.odo].map((d, i) => /\d/.test(d)
      ? `<span class="odo__col" data-v="${d}" style="--d:${i * .12}s">${Array.from({ length: 10 }, (_, n) => `<span>${n}</span>`).join('')}</span>`
      : `<span class="odo__sep">${d}</span>`).join('');
    if (sub) el.appendChild(sub);
  });
  const spinOdo = t => t.querySelectorAll('.odo__col').forEach(c => { c.style.transform = `translateY(-${c.dataset.v * 1.12}em)`; });
  window.hzReveal?.(t => { if (t.matches('.stat')) spinOdo(t); });
  $$('.stat,.lrows,.std__grid').forEach(el => window.hzObserve?.(el));
  if (reduce) $$('.stat').forEach(spinOdo);

  /* manifesto: words light up as you scroll */
  const mani = $('#mani');
  if (mani) mani.innerHTML = mani.textContent.trim().split(/\s+/).map(w => { const em = w.startsWith('*'); return `<span class="w${em ? ' em' : ''}">${w.replace(/\*/g, '')}</span>`; }).join(' ');
  const words = $$('#mani .w');
  if (reduce) words.forEach(w => w.classList.add('on'));

  /* ───────── collection: colour swatches ───────── */
  $('#collTrack')?.addEventListener('click', e => {
    const b = e.target.closest('.sw button'); if (!b) return;
    b.parentElement.querySelectorAll('button').forEach(x => x.classList.remove('on')); b.classList.add('on');
    b.closest('.pcard').style.setProperty('--c', b.style.getPropertyValue('--c'));
  });

  /* ───────── floating preview (line-up + journal rows) ───────── */
  const bf = $('#bfloat'), bfi = $('#bfloatImg');
  const preview = list => {
    if (!list || !bf) return;
    list.addEventListener('mouseover', e => { const r = e.target.closest('[data-img]'); if (!r) return; if (bfi.getAttribute('src') !== r.dataset.img) bfi.src = r.dataset.img; bf.classList.add('on'); });
    list.addEventListener('mouseleave', () => bf.classList.remove('on'));
  };
  if (fine) { preview($('#lrows')); preview($('#blist')); }

  /* ───────── line-up: FLIP-animated category filter ───────── */
  $('#lchips')?.addEventListener('click', e => {
    const b = e.target.closest('.chip'); if (!b || b.classList.contains('on')) return;
    $$('#lchips .chip').forEach(x => x.classList.toggle('on', x === b));
    const rows = $$('.lrow'), first = new Map(rows.map(r => [r, r.getBoundingClientRect()])), c = b.dataset.c, lr = $('#lrows');
    rows.forEach(r => r.classList.toggle('hide', !(c === 'All' || r.dataset.c === c)));
    lr.classList.remove('in'); void lr.offsetWidth; lr.classList.add('in');
    if (reduce) return; let k = 0;
    rows.forEach(r => {
      if (r.classList.contains('hide')) return; const a = first.get(r), z = r.getBoundingClientRect();
      if (!a.height) r.animate([{ opacity: 0, transform: 'translateY(24px)' }, { opacity: 1, transform: 'none' }], { duration: 550, delay: k++ * 60, easing: 'cubic-bezier(.2,.8,.2,1)', fill: 'backwards' });
      else if (a.top !== z.top) r.animate([{ transform: `translateY(${a.top - z.top}px)` }, { transform: 'none' }], { duration: 650, easing: 'cubic-bezier(.2,.8,.2,1)' });
    });
  });

  /* ───────── journal filter ───────── */
  $('#chips')?.addEventListener('click', e => {
    const b = e.target.closest('.chip'); if (!b) return;
    $$('#chips .chip').forEach(x => x.classList.toggle('on', x === b));
    let k = 0;
    $$('.brow').forEach(r => {
      const show = b.dataset.c === 'All' || r.dataset.c === b.dataset.c; r.classList.toggle('hide', !show);
      if (show) { r.classList.add('enter'); setTimeout(() => r.classList.remove('enter'), 30 + k++ * 70); }
    });
  });

  /* ───────── FAQ ───────── */
  $('#faqList')?.addEventListener('click', e => {
    const b = e.target.closest('.faq__q'); if (!b) return;
    const open = b.getAttribute('aria-expanded') === 'true';
    $$('.faq__q').forEach(x => x.setAttribute('aria-expanded', 'false'));
    b.setAttribute('aria-expanded', String(!open));
  });

  /* ───────── test ride form — same endpoint + payload as before ───────── */
  const form = $('#rideForm'), ok = $('#rideOk');
  form?.addEventListener('submit', async e => {
    e.preventDefault();
    if (!form.reportValidity()) return;
    const fd = new FormData(form);
    const btn = form.querySelector('button[type=submit]');
    const body = {
      type: 'test_ride',
      whatsapp_consent: fd.get('whatsapp_consent') === '1',
      name: fd.get('name'),
      phone: fd.get('phone'),
      city: fd.get('city'),
    };
    const nameStr = (fd.get('name') || '').toString().trim().split(' ')[0] || 'there';
    const fallback = `Thanks ${nameStr} — a dealer will call you within one working day.`;
    if (btn) btn.disabled = true;
    try {
      const base = document.querySelector('meta[name="app-base"]')?.content || '/';
      const res = await fetch(base + 'api/v1/website/leads', {
        method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body)
      });
      const data = await res.json();
      ok.textContent = data.data?.message || data.message || fallback;
    } catch (err) {
      ok.textContent = fallback;
    }
    form.reset();
    if (btn) { btn.disabled = false; btn.querySelector('span').textContent = 'Request sent ✓'; }
  });

  /* ═════════ sections added to match html/index.html ═════════ */

  /* ───────── highlights: stacking cards ───────── */
  const scards = $$('.scard');
  scards.forEach(el => window.hzObserve?.(el));

  /* ───────── finder quiz (models come from the live collection) ───────── */
  const fstage = $('#fstage');
  if (fstage) {
    let fm = []; try { fm = JSON.parse($('#finderData').textContent) || []; } catch (e) {}
    const quiz = [
      { q: 'How far do you ride on a typical day?', o: [['map-pin', 'Under 20 km', 'Errands, college, the market'], ['route', '20–50 km', 'Office and back'], ['milestone', '50 km +', 'Deliveries, long commutes']] },
      { q: 'Who will ride it most?', o: [['user', 'Just me', 'Light load, quick trips'], ['users', 'Me and a pillion', 'Two adults, most days'], ['graduation-cap', 'A student', 'New rider, under 18']] },
      { q: 'What matters most?', o: [['wallet', 'Lowest price', 'Keep the upfront cost down'], ['battery-full', 'Most range', 'Charge as rarely as possible'], ['sparkles', 'Premium feel', 'Finish, lights, ride quality']] }];
    const esc = s => String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const by = (k, dir) => [...fm].sort((a, b) => dir * (a[k] - b[k]))[0];
    let ans = [], qi = 0;
    const pick = () => {
      const [km, who, pri] = ans;
      if (who === 2) return by('spd', 1);               // student: slowest (licence-free) model
      if (km === 2 || pri === 1) return by('rng', -1);  // long rides / most range
      if (pri === 2) return [...fm].sort((a, b) => (b.r - a.r) || (b.spd - a.spd))[0];
      if (pri === 0) { const s = [...fm].sort((a, b) => a.rng - b.rng); return s[km === 0 ? 0 : Math.min(1, s.length - 1)]; }
      return fm[0];
    };
    const renderQuiz = () => {
      $$('#fsteps i').forEach((s, i) => s.classList.toggle('on', i <= qi));
      let html = quiz.map((q, i) => `<div class="q ${i < qi ? 'past' : i > qi ? 'next' : ''}"><h3>${q.q}</h3>
        ${q.o.map((o, k) => `<button type="button" class="opt" data-q="${i}" data-k="${k}"><span><i data-lucide="${o[0]}"></i></span><div>${o[1]}<small>${o[2]}</small></div></button>`).join('')}
        ${i ? '<button type="button" class="back" data-back><i data-lucide="arrow-left"></i>Back</button>' : ''}</div>`).join('');
      if (qi === 3) {
        const m = pick(), spec = [m.rng ? `${m.rng} km range` : '', m.spd ? `${m.spd} km/h` : ''].filter(Boolean).join(' · ');
        html += `<div class="q"><div class="res">
          <img src="${esc(m.img)}" alt="${esc(m.n)}">
          <div><div class="kicker"><b>●</b> Your match</div><h4 style="margin:12px 0">${esc(m.n)}</h4>
          <p style="color:var(--ink-2)">${spec}</p>
          <div style="display:flex;gap:12px;flex-wrap:wrap;align-items:center;margin-top:18px"><a class="hbtn hbtn--flame" href="#test-ride">Test ride it <i data-lucide="arrow-right"></i></a>
          <a class="back" style="margin:0" href="${esc(m.url)}"><i data-lucide="arrow-up-right"></i>View model</a>
          <button type="button" class="back" style="margin:0" data-restart><i data-lucide="rotate-ccw"></i>Start over</button></div></div></div></div>`;
      }
      fstage.innerHTML = html; window.lucide?.createIcons();
    };
    fstage.addEventListener('click', e => {
      const o = e.target.closest('.opt');
      if (o) { ans[+o.dataset.q] = +o.dataset.k; qi = +o.dataset.q + 1; renderQuiz(); return; }
      if (e.target.closest('[data-back]')) { qi = Math.max(qi - 1, 0); renderQuiz(); return; }
      if (e.target.closest('[data-restart]')) { ans = []; qi = 0; renderQuiz(); }
    });
    renderQuiz();
  }

  /* ───────── roads: sticky frame, the active step picks the photo ───────── */
  const rsteps = $$('.rstep'), rimgs = $$('#roadsFrame img'); let rOn = -1;
  const showRoad = i => {
    if (i === rOn || !rsteps[i]) return;
    rimgs.forEach((im, k) => { im.classList.toggle('was', k === rOn); im.classList.toggle('on', k === i); });
    rOn = i; rsteps.forEach((s, k) => s.classList.toggle('on', k === i));
    const s = rsteps[i].dataset, rr = $('#roadsRead');
    $('#roadsTag').textContent = `0${i + 1} / 0${rsteps.length} · ${s.k}`;
    rr.classList.add('swap');
    setTimeout(() => { rr.innerHTML = `<span>${s.k}</span><b>${s.v}</b><span>${s.u}</span>`; rr.classList.remove('swap'); }, 250);
  };
  const roadsTick = () => {
    if (!rsteps.length) return;
    let best = 0, bd = 1e9;
    rsteps.forEach((s, i) => { const r = s.getBoundingClientRect(), d = Math.abs(r.top + r.height / 2 - innerHeight * .5); if (d < bd) { bd = d; best = i; } });
    showRoad(best);
  };
  showRoad(0);

  /* ───────── up close: hotspots that walk themselves through ───────── */
  const spots = [
    { x: 60, y: 24, k: 'Lighting', t: 'Projector LED headlamp', d: 'A sharp, wide beam with a clean cut-off, so you see the pothole before you feel it.', v: 'LED', u: 'ALL-ROUND' },
    { x: 57, y: 78, k: 'Braking', t: 'Front disc brake', d: 'Confident, progressive stopping in the wet — paired with a combi-brake on the rear.', v: '220', u: 'MM DISC' },
    { x: 82, y: 32, k: 'Comfort', t: 'Long, cushioned seat', d: 'Room for two adults and a helmet-sized boot underneath.', v: '24', u: 'L BOOT' },
    { x: 87, y: 74, k: 'Drive', t: 'Rear hub motor', d: 'Direct drive with no chain to oil and almost nothing to wear out.', v: '85', u: '% EFFICIENT' }];
  const cimg = $('#cimg');
  if (cimg) {
    let si = 0, sTimer;
    cimg.insertAdjacentHTML('beforeend', spots.map((s, i) => `<button type="button" class="hot" style="left:${s.x}%;top:${s.y}%" data-i="${i}" aria-label="${s.t}">0${i + 1}</button>`).join(''));
    $('#cnav').innerHTML = spots.map((_, i) => `<button type="button" data-i="${i}" aria-label="Detail ${i + 1}"></button>`).join('');
    const showSpot = i => {
      si = i; const s = spots[i], b = $('#cbody'); b.classList.add('swap');
      $$('.hot').forEach((h, k) => h.classList.toggle('on', k === i));
      $$('#cnav button').forEach((h, k) => { h.classList.remove('on'); void h.offsetWidth; h.classList.toggle('on', k === i); });
      setTimeout(() => { b.innerHTML = `<div class="kicker"><b>0${i + 1}</b> ${s.k}</div><h3>${s.t}</h3><p>${s.d}</p><div class="close__val">${s.v}<small>${s.u}</small></div>`; b.classList.remove('swap'); }, 300);
      clearTimeout(sTimer); if (!reduce) sTimer = setTimeout(() => showSpot((si + 1) % spots.length), 5000);
    };
    $('#upclose').addEventListener('click', e => { const h = e.target.closest('[data-i]'); if (h) showSpot(+h.dataset.i); });
    showSpot(0);
  }

  /* ───────── running-cost calculator ───────── */
  if ($('#km')) {
    const fmt = n => '₹' + Math.round(n).toLocaleString('en-IN');
    const calc = () => {
      const km = +$('#km').value, pet = +$('#pet').value, unit = +$('#unit').value, yrs = +$('#yrs').value;
      $$('.range').forEach(r => r.style.setProperty('--fill', (r.value - r.min) / (r.max - r.min) * 100 + '%'));
      $('#oKm').textContent = km + ' km'; $('#oPet').textContent = `₹${pet} / L`; $('#oUnit').textContent = `₹${unit} / unit`;
      const yt = yrs + (yrs > 1 ? ' years' : ' year'); $('#oYr').textContent = yt; $('#yrTxt').textContent = yt;
      const mkm = km * 30, pM = mkm / 45 * pet, eM = mkm * .03 * unit, save = pM - eM, co2 = km * 365 / 45 * 2.31;
      $('#tP').textContent = fmt(pM); $('#tE').textContent = fmt(eM); $('#bE').style.setProperty('--w', Math.max(eM / pM * 100, 2) + '%');
      $('#sYears').textContent = fmt(save * 12 * yrs); $('#sMonth').textContent = fmt(save); $('#sKm').textContent = '₹' + (eM / mkm).toFixed(2);
      $('#sCo2').textContent = Math.round(co2).toLocaleString('en-IN') + ' kg'; $('#sTree').textContent = Math.round(co2 / 21);
    };
    $$('.range').forEach(r => { r.oninput = calc; }); calc();
  }

  /* ───────── battery flip cards ───────── */
  $$('.flip').forEach(f => {
    const t = () => f.classList.toggle('turn');
    f.onclick = t; f.onkeydown = e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); t(); } };
  });

  /* ───────── pack: drag to rotate, inertia, idle spin ───────── */
  const box = $('#box'), stage = $('#packStage');
  if (box && stage) {
    const packFaces = {
      front: ['Front · cell label', '72V / 45Ah lithium-ion. One pack powers every highway-speed model.'],
      right: ['Right · cooling fins', 'Aluminium ribs draw heat out of the cells on long summer climbs.'],
      back: ['Back · spec plate', 'Serial, chemistry and charge rating. These are the numbers your dealer scans at service.'],
      left: ['Left · BMS window', 'The battery-management system balances 20 cell groups and cuts power before anything overheats.']};
    let prx = -14, pry = -32, pvx = 0, pvy = 0, pdrag = false, ppx = 0, ppy = 0, pidle = 0, packVis = false, pFace = '';
    const pHint = () => $('#packHint').classList.add('off');
    stage.addEventListener('pointerdown', e => { pdrag = true; ppx = e.clientX; ppy = e.clientY; pvx = pvy = 0; stage.setPointerCapture(e.pointerId); });
    stage.addEventListener('pointermove', e => {
      if (!pdrag) return; pvx = (e.clientX - ppx) * .5; pvy = (e.clientY - ppy) * .35; ppx = e.clientX; ppy = e.clientY;
      pry += pvx; prx = clamp(prx - pvy, -35, 35); pHint();
    });
    ['pointerup', 'pointercancel'].forEach(t => stage.addEventListener(t, () => { pdrag = false; pidle = performance.now(); }));
    stage.addEventListener('keydown', e => {
      const k = { ArrowLeft: [0, -20], ArrowRight: [0, 20], ArrowUp: [10, 0], ArrowDown: [-10, 0] }[e.key]; if (!k) return;
      e.preventDefault(); prx = clamp(prx + k[0], -35, 35); pry += k[1]; pidle = performance.now(); pHint();
    });
    const packFrame = () => {
      const a = ((pry % 360) + 360) % 360, face = a < 45 || a >= 315 ? 'front' : a < 135 ? 'left' : a < 225 ? 'back' : 'right';
      box.style.transform = `rotateX(${prx}deg) rotateY(${pry}deg)`;
      if (face !== pFace) { pFace = face; const [h, d] = packFaces[face]; $('#packRead').innerHTML = `<b>${h}</b><p>${d}</p>`; }
    };
    (function packLoop() {
      if (packVis && !pdrag) {
        pry += pvx; prx = clamp(prx - pvy, -35, 35); pvx *= .94; pvy *= .88;
        if (!reduce && Math.abs(pvx) < .05 && performance.now() - pidle > 2500) pry += .18;
      }
      if (packVis || pdrag) packFrame(); requestAnimationFrame(packLoop);
    })();
    packFrame();
    new IntersectionObserver(([e]) => { packVis = e.isIntersecting; }).observe(stage);
  }

  /* ───────── smart: live instrument cluster ───────── */
  if ($('#sfeats')) {
    const MODES = [['ECO', 45, '#12a5e0', 168], ['CITY', 55, '#f7941d', 142], ['SPORT', 70, '#f0532b', 118]];
    let spdNow = 0, spdRaf, smI = 0, smTimer, smSub, smHold = false, smVis = false;
    const setSpd = t => {
      cancelAnimationFrame(spdRaf); const s = spdNow, t0 = performance.now();
      (function f(n) {
        const p = reduce ? 1 : clamp((n - t0) / 700), e = 1 - Math.pow(1 - p, 3); spdNow = s + (t - s) * e;
        $('#dSpd').textContent = Math.round(spdNow); $('#dArc').style.setProperty('--off', 252 * (1 - spdNow / 80)); if (p < 1) spdRaf = requestAnimationFrame(f);
      })(t0);
    };
    const dashState = o => {
      $('#dash').style.setProperty('--mc', o.c); setSpd(o.s);
      $('#dBt').className = 'dash__ico' + (o.bt ? ' lit' : ''); $('#dApp').className = 'dash__ico' + (o.app ? ' lit' : '');
      $('#dLock').className = 'dash__ico' + (o.alarm ? ' alarm' : o.lock ? ' lit' : '');
      const m = $('#dMsg'); m.classList.remove('on'); if (o.msg) setTimeout(() => { m.textContent = o.msg; m.classList.add('on'); }, 220);
      $$('#dMode i').forEach(x => x.classList.toggle('on', x.textContent === o.mode)); if (o.rng) $('#dRng').textContent = o.rng;
    };
    const setMode = k => { const [n, s, c, r] = MODES[k]; dashState({ mode: n, s, c, rng: r, msg: `${n} mode · top ${s} km/h` }); };
    const smart = [
      { i: 'gauge', t: 'Three ride modes', d: 'Eco stretches range, City balances, Sport opens up the full torque map.', run() { let k = 0; setMode(0); smSub = setInterval(() => { k = (k + 1) % 3; setMode(k); }, 1500); } },
      { i: 'bluetooth', t: 'Bluetooth cluster', d: 'Calls and music alerts on the dash. Your phone stays in your pocket.', run() { dashState({ mode: 'CITY', s: 32, c: '#7b2ff7', bt: 1, rng: 142, msg: 'Incoming call · Priya M.' }); } },
      { i: 'siren', t: 'Anti-theft alarm', d: 'Motion sensor, remote lock and a loud siren if anyone tries their luck.', run() { dashState({ mode: '', s: 0, c: '#ff3b3b', alarm: 1, msg: 'Alarm armed · motion detected' }); } },
      { i: 'monitor-smartphone', t: 'Digital display', d: 'Speed, range, trip, battery and the time, readable at noon.', run() { dashState({ mode: 'CITY', s: 48, c: '#f3efe7', rng: 142, msg: 'Auto-brightness · readable at noon' }); } },
      { i: 'smartphone', t: 'Hazra app', d: 'Track rides, find your scooter, book a service and register your warranty.', run() { dashState({ mode: 'ECO', s: 0, c: '#a41fbf', app: 1, lock: 1, rng: 168, msg: 'Ride synced · 12.4 km · 0.36 kWh' }); } }];
    $('#sfeats').innerHTML = smart.map((f, i) => `<button type="button" class="sfeat" role="tab" data-s="${i}"><span><i data-lucide="${f.i}"></i></span><b>${f.t}</b><small>${f.d}</small></button>`).join('');
    const showSmart = (i, user) => {
      clearInterval(smSub); clearTimeout(smTimer); smI = i; if (user) smHold = true;
      $$('.sfeat').forEach((b, k) => { b.classList.remove('on'); void b.offsetWidth; b.classList.toggle('on', k === i); b.classList.toggle('hold', smHold || reduce); b.setAttribute('aria-selected', k === i); });
      smart[i].run(); if (!smHold && smVis && !reduce) smTimer = setTimeout(() => showSmart((i + 1) % smart.length), 4500);
    };
    $('#sfeats').addEventListener('click', e => { const b = e.target.closest('.sfeat'); if (b) showSmart(+b.dataset.s, true); });
    $('#dClock').textContent = new Date().toTimeString().slice(0, 5);
    new IntersectionObserver(([e]) => { smVis = e.isIntersecting; if (smVis) showSmart(smI); else { clearTimeout(smTimer); clearInterval(smSub); } }, { threshold: .3 }).observe($('#smart'));
    showSmart(0);
  }

  /* ───────── comparison + proof seals ───────── */
  $$('.cmp,.proof__row').forEach(el => window.hzObserve?.(el));
  const proofRow = $('#proofRow');
  proofRow?.addEventListener('animationend', e => {
    if (e.animationName !== 'stamp') return;
    proofRow.classList.remove('thud'); void proofRow.offsetWidth; proofRow.classList.add('thud');
  });

  /* ───────── quick actions: tilt + spotlight ───────── */
  if (fine && !reduce) $$('.qtile').forEach(t => {
    t.addEventListener('mousemove', e => {
      const r = t.getBoundingClientRect(), x = (e.clientX - r.left) / r.width, y = (e.clientY - r.top) / r.height;
      t.style.setProperty('--mx', x * 100 + '%'); t.style.setProperty('--my', y * 100 + '%');
      t.style.transform = `perspective(700px) rotateY(${(x - .5) * 14}deg) rotateX(${(.5 - y) * 14}deg) translateY(-4px)`;
    });
    t.addEventListener('mouseleave', () => { t.style.transform = ''; });
  });

  /* ───────── reel: plays while you scroll, pauses when you stop ───────── */
  const reel = $('#reel'), rv = $('#reelVid'), rpanels = $$('.rpanel'), rrail = $$('.reel__rail button');
  let rIdx = 0, rStop = 0, rLastY = scrollY, rLastT = performance.now();
  const tc = t => `${String(Math.floor(t / 60)).padStart(2, '0')}:${String(Math.floor(t % 60)).padStart(2, '0')}`;
  const reelShow = i => {
    if (i === rIdx) return; rIdx = i;
    rpanels.forEach((p, k) => { p.classList.toggle('on', k === i); p.classList.toggle('past', k < i); });
    rrail.forEach((b, k) => b.classList.toggle('on', k === i));
  };
  const reelPause = () => { rv.pause(); reel.classList.remove('is-playing'); };
  const reelTick = vh => {
    if (!reel || !rv) return;
    const r = reel.getBoundingClientRect(), inView = r.top < vh && r.bottom > 0;
    if (!inView) { if (!rv.paused) reelPause(); return; }
    const p = clamp(-r.top / (reel.offsetHeight - vh)); reel.style.setProperty('--p', p.toFixed(4));
    reelShow(Math.min(Math.floor(p * rpanels.length), rpanels.length - 1));
    if (reduce) return;
    const now = performance.now(), speed = Math.abs(scrollY - rLastY) / Math.max(now - rLastT, 1); rLastY = scrollY; rLastT = now;
    if (r.top <= 0 && r.bottom >= vh) {
      rv.playbackRate = clamp(.8 + speed * .9, .8, 2.5);
      if (rv.paused) { const pr = rv.play(); if (pr) pr.catch(() => {}); }
      reel.classList.add('is-playing'); clearTimeout(rStop); rStop = setTimeout(reelPause, 160);
    } else if (!rv.paused) reelPause();
  };
  if (rv) {
    rv.addEventListener('timeupdate', () => { $('#reelTc').textContent = tc(rv.currentTime); });
    rv.addEventListener('ended', () => { rv.currentTime = 0; });
    rrail.forEach((b, k) => b.addEventListener('click', () => {
      const top = reel.offsetTop + (reel.offsetHeight - innerHeight) * ((k + .5) / rpanels.length);
      lenis ? lenis.scrollTo(top) : scrollTo({ top, behavior: 'smooth' });
    }));
    if (reduce) rv.controls = true;
  }

  /* ───────── journey path ───────── */
  const jpath = $('#jpath'), jour = $('#jour');
  if (jpath) jpath.style.setProperty('--len', jpath.getTotalLength());

  /* ───────── scroll-driven ───────── */
  const coll = $('#collection'), track = $('#collTrack'), fin = $('#final');
  const cards = $$('.pcard');
  const fills = $$('[data-fill]'), pars = $$('[data-par]');
  const heroImgs = $$('#heroImg>img');
  let mobile = false;
  const sizeColl = () => {
    mobile = innerWidth <= 800;
    if (!coll || !track) return;
    const over = track.scrollWidth - innerWidth;
    coll.classList.toggle('coll--flat', mobile || over <= 0);
    coll.style.height = (mobile || over <= 0) ? 'auto' : (over + innerHeight) + 'px';
  };
  if (reduce && fin) { fin.style.setProperty('--p', 1); fin.classList.add('on'); }
  const onScroll = () => {
    const y = scrollY, vh = innerHeight;
    roadsTick(); reelTick(vh);
    if (reduce) return;
    if (fin) {
      const fr = fin.getBoundingClientRect();
      if (fr.top < vh && fr.bottom > 0) {
        const fp = mobile ? clamp((vh - fr.top) / (vh * .9)) : clamp(-fr.top / (fin.offsetHeight - vh) * 1.25);
        fin.style.setProperty('--p', fp.toFixed(3)); fin.classList.toggle('on', fp > .45);
      }
    }
    if (y < vh && root.classList.contains('ready')) heroImgs.forEach(img => { img.style.transform = `scale(${1 + y / vh * .15}) translateY(${y * .06}px)`; });
    if (mani) {
      const mr = mani.getBoundingClientRect(), p = clamp((vh * .85 - mr.top) / (mr.height + vh * .3));
      const on = Math.floor(p * words.length); words.forEach((w, i) => w.classList.toggle('on', i < on));
    }
    if (coll && track && !coll.classList.contains('coll--flat')) {
      const r = coll.getBoundingClientRect(), max = track.scrollWidth - innerWidth, p = clamp(-r.top / (coll.offsetHeight - vh));
      track.style.transform = `translateX(${-p * max}px)`;
      $('#collProg')?.style.setProperty('--p', p);
      const cc = $('#collCount');
      if (cc && cards.length) cc.textContent = `${String(Math.min(Math.round(p * (cards.length - 1)) + 1, cards.length)).padStart(2, '0')} / ${String(cards.length).padStart(2, '0')}`;
    }
    scards.forEach((c, i) => {
      const n = scards[i + 1]; if (!n) return;
      const p = clamp(1 - (n.getBoundingClientRect().top - 96 - (i + 1) * 22) / vh);
      c.style.transform = `scale(${1 - p * .07})`; c.style.filter = `brightness(${1 - p * .35})`;
    });
    if (jpath && jour) { const jr = jour.getBoundingClientRect(); jpath.style.setProperty('--p', clamp((vh * .8 - jr.top) / jr.height)); }
    fills.forEach(f => { const r = f.getBoundingClientRect(); f.style.setProperty('--f', clamp((vh - r.top) / (vh * .7)) * 100 + '%'); });
    pars.forEach(p => {
      const r = p.parentElement.getBoundingClientRect(); if (r.bottom < 0 || r.top > vh) return;
      p.style.transform = `translateY(${((r.top + r.height / 2) / vh - .5) * -50}px)`;
    });
  };
  if (!reduce) {
    let velY = scrollY, skew = 0;
    const skews = $$('.band__skew');
    (function velLoop() {
      const v = scrollY - velY; velY = scrollY; skew += (clamp(v * .25, -10, 10) - skew) * .12;
      skews.forEach((s, i) => s.style.setProperty('--skew', (i ? -skew : skew).toFixed(2) + 'deg'));
      requestAnimationFrame(velLoop);
    })();
  }
  addEventListener('resize', () => { sizeColl(); onScroll(); });
  addEventListener('scroll', onScroll, { passive: true });
  addEventListener('load', () => { sizeColl(); onScroll(); });
  document.fonts?.ready.then(() => { sizeColl(); onScroll(); });
  window.lucide?.createIcons();
  $$('.stile__ico svg *').forEach(s => s.setAttribute('pathLength', '1'));
  sizeColl(); onScroll();
})();
