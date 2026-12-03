---
paths:
  - 'tests/Feature/**'
---

# Feature

## Pin current_team explicitly in team-scoped route() calls in tests
User::switchTeam() sets URL::defaults(['current_team' => ...]) globally (app/Concerns/HasTeams.php). UserFactory's afterCreating hook calls it, so any factory that creates an incidental user — e.g. ProjectFactory's created_by — overwrites the default with a throwaway team's slug.

In production this is fine: SetTeamUrlDefaults re-runs per request from the authenticated user. In tests it is not. A bare route('projects.index') can silently point at the wrong team and return 403 from EnsureTeamMembership, which looks like an authorization bug but is not.

Always pass the team explicitly: route('projects.show', ['current_team' => $user->currentTeam, 'project' => $project]).

## The landing page hits the database, so tests that GET / need RefreshDatabase
`/` used to be `Route::inertia('/', 'welcome')` and touched nothing. It is HomeController now and counts users, projects and client profiles, so any test that requests `/` without RefreshDatabase fails with "no such table: users" — a 500 that looks nothing like a missing trait. Two scaffold stubs (ApplicationReviewTest, RecruitTest) were caught by this.

## Tests never server-side render: a running Vite dev server used to leak into Http::fake
phpunit.xml pins INERTIA_SSR_ENABLED=false (2026-12-04). With `npm run dev` up, or a stale public/hot left by a killed Vite, Inertia posts every rendered page to http://[::1]:5173/__inertia_ssr through the HTTP client; a test faking '*' (or an Http::sequence) answered that post with its first reply, so RecommendationFreshnessTest saw the wrong score and an extra call. It looked date-dependent because it only failed while a dev server ran. If assertSentCount/sequence tests fail locally, check for public/hot first.
