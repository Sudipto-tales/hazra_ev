(() => {
  'use strict';
  const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  const page = document.querySelector('.pd-page');
  if (!page) return;
  window.updateProductColorDetails = color => {
    page.querySelectorAll('[data-feature-color]').forEach(card => {
      card.hidden = Boolean(card.dataset.featureColor && card.dataset.featureColor !== color?.id);
    });
    const empty = document.getElementById('featureEmpty');
    if (empty) empty.hidden = Boolean(page.querySelector('[data-feature-color]:not([hidden])'));
    const track = document.getElementById('featureTrack');
    if (track) track.scrollLeft = 0;
    /* keep the shared test-ride form (site.js) tied to the colour on screen */
    const form = document.querySelector('#test-ride [data-ride-form]');
    if (form) {
      if (form.elements.color_id) form.elements.color_id.value = color?.id || '';
      if (form.elements.color_name) form.elements.color_name.value = color?.name || '';
      const label = document.querySelector('#test-ride [data-ride-color-label]');
      const model = form.elements.model?.value || '';
      if (label) {
        label.innerHTML = '<b>Model</b> ';
        label.append(model + (color ? ' · ' + color.name + (color.in_stock === false ? ' (currently out of stock)' : '') : ''));
      }
    }
  };
  window.updateProductColorDetails(window.__PRODUCT_COLORS__?.[0]);
  if ('IntersectionObserver' in window) {
    const revealObserver = new IntersectionObserver(entries => {
      entries.forEach(entry => {
        if (entry.isIntersecting) {
          entry.target.classList.remove('pd-reveal-pending');
          revealObserver.unobserve(entry.target);
        }
      });
    }, { threshold: 0.08 });
    if (!reducedMotion) page.querySelectorAll('[data-reveal]').forEach(el => {
      el.classList.add('pd-reveal-pending');
      revealObserver.observe(el);
    });
    const sectionObserver = new IntersectionObserver(entries => {
      entries.forEach(entry => {
        if (!entry.isIntersecting) return;
        page.querySelectorAll('.pd-progress a').forEach(link => {
          const active = link.hash === '#' + entry.target.id;
          link.classList.toggle('is-active', active);
          if (active) link.setAttribute('aria-current', 'location');
          else link.removeAttribute('aria-current');
        });
      });
    }, { rootMargin: '-15% 0px -35% 0px', threshold: 0 });
    ['overview', 'showcase', 'specifications', 'test-ride'].forEach(id => {
      const section = document.getElementById(id);
      if (section) sectionObserver.observe(section);
    });
  }
  page.querySelectorAll('a[href^="#"]').forEach(link => link.addEventListener('click', event => {
    const target = document.getElementById(link.hash.slice(1));
    if (!target) return;
    event.preventDefault();
    target.scrollIntoView({behavior: reducedMotion ? 'instant' : 'smooth', block: 'start'});
    history.replaceState(null, '', link.hash);
  }));
  page.querySelectorAll('[data-feature-step]').forEach(button => button.addEventListener('click', () => {
    const track = document.getElementById('featureTrack');
    const card = track.querySelector('.pd-feature:not([hidden])');
    if (card) track.scrollBy({left: Number(button.dataset.featureStep) * (card.offsetWidth + 18), behavior: reducedMotion ? 'instant' : 'smooth'});
  }));
  /* test-ride submit: handled by the shared [data-ride-form] code in assets/js/v3/site.js */
})();
