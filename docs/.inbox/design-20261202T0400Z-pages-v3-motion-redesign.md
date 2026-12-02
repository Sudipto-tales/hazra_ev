---
agent: design-agent (main session, on owner's request)
date: 2026-12-02T04:00Z
status: done
handoff-to: owner
---

**What changed** (frontend only: no queries, API calls, payloads or routes changed)
- Footer: removed the app-download QR code (it was an external `api.qrserver.com` image) and its CSS. The "Download app" text link stays.
- New redesign layer for every secondary page (not home): `website/assets/css/v3/pages.css` + `website/assets/js/v3/pages.js`. `head.php` and `footer.php` load them when `$v3Home` is false. No library was added: vanilla JS + the Web Animations API.
  - **Stage hero**: the first hero on each page becomes a framed stage with a motion-graphics layer (drifting heat orbs, flowing "road" lines with travelling energy pulses, light streaks, rising sparks, grain, a spinning "Hazra · Electric · Follow elegant" badge), a breadcrumb, and a word-rise title whose last word turns into the serif-italic heat gradient. Text-only heroes get the dark stage, photo heroes keep their picture, and split heroes get a light version.
  - **Ribbon**: a tilted flame marquee under the stage, with words set per page.
  - **Card system**: one card skin (paper card, hairline, 24px radius), a pointer spotlight with a gradient edge, lift, and image push-in. Icon badges are ink and turn flame on hover.
  - **Motion**: staggered reveals for headings, cards and images; underline sweep on section titles; eyebrow text scramble; stat count-up; magnetic buttons with a flame fill sweep. Pages that already have their own reveals (`reveal-up`, `data-reveal`, product detail) are left alone. Everything respects `prefers-reduced-motion`.
  - **Colour coordination**: legacy `--brand-violet` / `--brand-magenta` / `--brand-indigo` are remapped to flame/ember/warm ink, so there is no flat purple UI. Violet now appears only inside the brand gradient. Fixed dark mode on legacy pages: tokens.css's `html[data-theme=dark]` out-specified the v3 remap, which made it fall back to navy.
  - The legacy "Back to home" `section.footer` blocks (battery-use, dealership-enquiry, ev-future, news-single) are now a heat-gradient closing band.
- `app/page/app-download.php`: only the inline Tailwind config changed. forest → warm ink, emerald/mint → flame, fonts → Inter / Instrument Serif. The markup is untouched.

**Verified**: local `php -S` + headless Chromium. All 18 public pages load with no JS errors, in desktop, 390px mobile and dark mode.

**Needs doing next**
- [ ] Mobile: a legacy centred call/WhatsApp pill still shows at the bottom on phones, next to the v3 dock. It's pre-existing; decide which one to keep (owner / design-agent)
- [ ] `welcome.php` and `admin` were not restyled
- [ ] Check on staging, then deploy as usual (owner)
