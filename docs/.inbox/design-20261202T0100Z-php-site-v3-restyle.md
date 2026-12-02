---
agent: design-agent (main session, on owner's request)
date: 2026-12-02T01:00Z
status: done
handoff-to: owner
---

**What changed** (frontend only: no queries, API calls, payloads or routes changed)
- New design system from `html/index.html` rev 3: `website/assets/css/v3/site.css` (tokens, header, footer, dock, plus a retheme layer that remaps the legacy tokens), `website/assets/css/v3/home.css`, `website/assets/js/v3/site.js`, `website/assets/js/v3/home.js`.
- `app/components/head.php`: loads Anton, Instrument Serif and JetBrains Mono (Montserrat dropped and aliased to the local Inter files). `v3/site.css` now loads last on every page. With `v3Home => true` the legacy CSS is skipped (used by the home page only).
- `app/components/header.php` and `footer.php`: new markup with the same menus, the same nav product query, live phones, socials and map URL, and the `show_footer_bg` setting (it now shows a footer art band). Nav "News" now links to the `news` route. Added Battery care, Get the app and Dealership enquiry links.
- `app/page/index.php`: same data block and queries, new markup: hero, marquee from product names, odometer stats, manifesto, pinned collection track, why grid, feature ledger, newsroom bento, test-ride CTA, FAQ, journal, final zoom.
- Test-ride form: same fields, and the same `POST api/v1/website/leads` body (`type, whatsapp_consent, name, phone, city`). The URL is now built from `<meta name="app-base">`.
- `assets/js/script.js`: one line, so it doesn't inject its legacy dock when `.hz-dock` exists.

**Needs doing next**
- [ ] The home "About" reel (`assets/about.mp4`, already live before this change) shows a "CADA TUGAS MOTOR GESITS" title card, which looks like footage from another brand (owner)
- [ ] Some legacy page bodies still have `href="#"` placeholders: career, contest, our-story, warranty-free (owner / design-agent)
- [ ] Check on staging, then deploy as usual (owner)
