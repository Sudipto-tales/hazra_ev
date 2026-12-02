---
agent: design-agent (main session, on owner's request)
date: 2026-12-02T06:00Z
status: done
handoff-to: owner
---

**What changed** (frontend only: no queries, API calls, payloads or routes changed)
- `app/page/index.php` now has all 25 sections from `html/index.html`, in the prototype's order. Added: reel (scroll-played `about.mp4`), highlights stack, finder quiz, built for Indian roads, up close hotspots, dark block (savings calculator, battery flip cards, 3D pack, smart dash), comparison, reviews, proof seals, journey, quick actions. The existing sections are unchanged apart from order and kicker numbers (01–20). The manifesto now shows a photo plus a "Scroll the reel" link, because the video moved into the reel.
- Finder quiz picks from the live `$collectionProducts` (DB query unchanged). It's hidden when that list is empty.
- `assets/css/v3/home.css`: section CSS copied verbatim from the prototype. `assets/js/v3/home.js`: section behaviour ported, and the old manifesto-video code removed.
- Prototype prices ("Starts from ₹…") were left off the battery flip cards.

**Verified**: local `php -S` + headless Chromium, 1440px and 390px. All 25 sections render with no JS errors.

**Needs doing next**
- [ ] Reviews section (4.8 / 1,284 + 8 rider quotes) is SAMPLE content with a visible "Sample data" note. Wire it to Google Places or remove it before deploy (owner / web-agent)
- [ ] Proof seals (ARAI, ISO 9001, 26K+ riders) and the comparison figures are prototype placeholders. Owner to confirm before deploy
- [ ] `about.mp4` (now in the reel) still has the "CADA TUGAS MOTOR GESITS" title card from another brand (owner)
