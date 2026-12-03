---
agent: design-agent (main session, on owner's request)
date: 2026-12-03T09:00Z
status: done
handoff-to: owner
---

**What changed** (CSS only, in `website/assets/css/`. No PHP, JS, queries, API calls or routes changed)
- **Sideways scroll removed**: `v3/site.css` adds `html{overflow-x:clip}`, so body's clip contains the tilted marquee band and ribbons. Before this, the home page could be scrolled sideways by 46–80px at every width. Sticky and pinned sections still work, because clip doesn't create a scroll container.
- **`--measure` fix**: `v3/site.css` now sets it to `min(var(--maxw),100%,100vw - 2*var(--gut))`. The old `100vw` plus the parent's padding pushed the dealer-locator collage and map past the screen edge. The same `min(Npx, 93vw)` pattern in 10 older page stylesheets now also caps at `100%` (battery-use steps were cut off at 320px).
- **Hidden content under reduced motion**: `style.css` and 6 older page stylesheets switched animations off completely (`* {animation:none}`), so elements that start at `opacity:0` (for example the dealer-locator hero) never appeared. They now run the animation instantly (`animation-duration:.01ms`), the same approach as `global.css`.
- **Home (`v3/home.css`)**:
  - The band no longer overlaps the hero card on screens ≤800px.
  - Highlight cards no longer have an empty gap in the middle on tablets.
  - The finder's "30 seconds" tab no longer covers the kicker.
  - Quick-action titles fit their tiles: a single column under 420px.
  - The comparison table keeps its label column fixed while the other columns scroll sideways on screens ≤900px.
  - Collection-card spec values wrap and are limited to 3 lines.
  - Journal rows drop the thumbnail under 480px.
  - Seals are smaller on mobile, and several labels were raised to at least 11px.
- **Tap targets**: footer links and legal links get taller hit areas on screens ≤800px, checkboxes are at least 20px, and the breadcrumb link has a larger hit area.

**Verified**: local `php -S` + headless Chromium, 17 public pages × 9 widths (320–2560px). No page scrolls sideways and there are no JS errors. The dealer-locator hero is visible with reduced motion.

**Needs doing next**
- [ ] Two sets of floating call/WhatsApp buttons still show on phones (the older centred pill and the v3 dock). This was already open; decide which one to keep (owner / design-agent)
- [ ] Not tested with real DB content, because there's no `.env` locally: check product cards with long names and dealer lists on staging (owner)
- [ ] Check on an iPhone with Safari (sideways scroll and pinned sections) (owner)
