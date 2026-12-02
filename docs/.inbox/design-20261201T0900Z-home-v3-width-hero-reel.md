---
agent: design-agent
date: 2026-12-01T09:00Z
status: done
handoff-to: owner
---

**What changed** (`html/index.html`)
- Wider layout: `.wrap` goes from 1320px to `--maxw:1680px`. The side gutter `--gut` shrinks to `clamp(14px,2.2vw,36px)`. Model cards widen to 470px and their images are now 16/10, so they still fit the pinned screen.
- Hero redesigned: one full-screen photo card, with the title, copy, CTAs, the Google chip and a 3-figure fact row laid over a dark gradient on the left. The spec tags sit on the scooter (hidden below 1100px). The stacked title / side / image layout and its gaps are gone.
- New "Hazra in motion" reel, placed between 01 Manifesto and 02 Collection and pinned for 520vh. `assets/about.mp4` plays only while the page is scrolling, at a playback rate tied to scroll speed. It pauses about 160ms after scrolling stops. Four info panels cross-fade over the video, driven by scroll progress, with a chapter rail, a progress bar and a "Rolling / Paused" pill. With reduced motion, the video gets native controls instead.
- Manifesto media is now a still image (`storm.webp`) that links to the reel, so the same video isn't on the page twice.

**Needs doing next**
- [ ] `assets/about.mp4` shows a "CADA TUGAS MOTOR GESITS" title card, which looks like footage from another brand. Replace it with Hazra footage (owner)
- [ ] For smoother scroll-play, re-encode the reel at about 1080p with a short GOP (`-g 12`) and keep it under 8 MB. The current file is 15 MB (owner / design-agent)
- [ ] Port to `website/app/page/` + `website/assets/` (design-agent → web-agent)
