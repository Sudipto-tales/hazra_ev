---
agent: design-agent
date: 2026-12-01T01:40Z
status: in-progress
handoff-to: web-agent
---

**What changed**
- `html/index.html` → replaced with the "editorial spec sheet" redesign (paper and ink, Anton / Instrument Serif / JetBrains Mono, brand flame accent). Self-contained inline CSS/JS; no longer loads `styles/*.css`, `style.css` or `script.js` (other pages still do). Kept: SEO/OG/canonical/JSON-LD head, call/WhatsApp dock. Old version is in git history.
- Rev 2: intro motion graphic (once per session), notched-corner cards, Lenis smooth scroll (unpkg lenis@1.1.13). New sections: Lithium/Graphene toggle on models, stacking highlight cards, "Find my scooter" quiz, close-up hotspots, quick actions, Newsroom and Journal (blog). Also kept: Google rating and reviews, savings calculator, battery flip cards, journey, FAQ.

**Needs doing next**
- [ ] Port the new home layout into `website/app/page/` + `website/assets/` (design-agent), then the PHP view (web-agent)
- [ ] The Google rating (4.8 / 1,284) and the 8 review cards are SAMPLE content, labelled on the page. They need a live source, e.g. a cached `GET /api/reviews` proxying Google Places details (rating, user_ratings_total, reviews), and the endpoint has to go into `docs/02-API-PLAN.md` first (web-agent)
- [ ] Newsroom and Journal entries are SAMPLE headlines; they need a news/blog feed (web-agent), same contract rule as reviews
- [ ] Real "Write a review" link (Google place ID) (owner)
- [ ] Hero stats (200 km, 400+ dealers, 26K riders, 5 yrs) and per-model specs need confirming against real figures (owner)

**Blocked on**
- Live reviews → web-agent endpoint + a Google Places API key
