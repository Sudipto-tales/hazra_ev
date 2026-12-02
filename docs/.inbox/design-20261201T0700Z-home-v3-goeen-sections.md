---
agent: design-agent
date: 2026-12-01T07:00Z
status: done
handoff-to: web-agent
---

**What changed**
- `html/index.html` → rev 3. Adds the sections from a GOEEN-style homepage audit, each with its own motion:
  - 05 Built for Indian roads: a pinned photo with scrolling text; each step wipes in a new photo
  - 09 Hold the pack: a pure-CSS 3D battery pack you drag (or use arrow keys) to rotate, with inertia and a slow idle spin
  - 10 Smart features: a live instrument cluster (ride modes, Bluetooth, alarm, display, app) that cycles itself
  - 11 Complete line-up: a spec table with category filters (rows slide to their new positions) and a hover preview
  - 12 Standard features: icons that draw themselves line by line
  - 13 Why choose Hazra: a comparison table with Hazra vs a typical EV vs petrol
  - 15 Proof over promises: certification seals that stamp in
  - Final CTA "Try one out today": the image grows to full screen as you scroll
- Collection cards and the line-up show indicative EMI (ex-showroom +10% over 24 months). The contact form gains PIN code and a callback checkbox. The footer gains city price links, social links and legal links. Section numbers are now 01–20.

**Needs doing next**
- [ ] The owner must confirm the ARAI and ISO certifications, the comparison figures ("Typical EV" column), the IP67 / 165 mm / BMS 20S pack specs and the EMI formula. All are prototype placeholders (owner)
- [ ] The contact form now sends PIN code + callback. If it's wired to `website/api/`, the lead payload shape changes and needs `docs/02-API-PLAN.md` first (web-agent)
- [ ] Footer social/legal links are `#` placeholders (owner)
- [ ] Port to `website/app/page/` + `website/assets/` (design-agent → web-agent)
