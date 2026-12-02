---
paths:
  - app/Http/Controllers/HomeController.php
---

# Controllers

## Nothing on the landing page may be invented
Every figure in the stat band is counted from the database, and the testimonial wall renders only rows a client actually wrote — there is no seeded or sample testimonial anywhere in the app, and the seeder must never add one. A stat with no data source passes null and renders as a dash, which is deliberately different from 0. The hero's old "4.7 from 205 surveyed students" star row was fabricated and was removed; it comes back only when a real review table exists.

## About Us copy comes from the capstone manuscript only
HomeController::about() renders About Us as its own public page (route `about`, Inertia page `about`, PublicLayout; spec 2026-12-03) — the landing nav (components/sdpc/landing-chrome.tsx, shared with the About page) links to it; the landing page no longer carries an #about section. aboutUs() holds the content. Developers, school, program and adviser are copied from SDPC_Capstone2_Manuscript_Final2.0_Reviewed.pdf's title/endorsement pages. Add nothing it does not say: no roles per developer, photos, emails, phones or addresses (the CVs in the appendix are personal data).
