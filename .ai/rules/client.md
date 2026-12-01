---
paths:
  - app/Http/Controllers/Client/StudentProfileController.php
  - app/Http/Controllers/Client/RecruitController.php
---

# Client

## An invitation is what makes a student messageable
Recruit → student profile → invite → message is the client-initiated path, and it only works in that order. Conversations require an applications row, so the invite (source=invited) is the introduction that unlocks messaging; calling messages.store before it 403s by design. The profile screen passes invitableProjects (the team's postings the student is not already on) and canInvite, so it never shows a dead invite button.

## Match my project lists only the business's Open/Active projects
matchableProjects (and contextProject for ?project=) is Project::forTeam(currentTeam)->active() — Open or In progress only. An archived, completed, draft, closed or another business's slug resolves to null, so the page falls back to unranked instead of matching it. BriefDialog takes optional `projects`; picking one sends project=<slug> and clears idea_title/idea_description (and vice versa). The search box placeholder is "Search Students" (MatchMyProjectTest pins it by reading recruit.tsx).
