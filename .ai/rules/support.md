---
paths:
  - app/Support/StudentTier.php
---

# Support

## Student tiers cap active projects; they never decide visibility
Since 2026-11-28 (spec), App\Support\StudentTier is the only place that counts a student's projects. Tier I (default) = 1 active project; Tier II (from the first genuinely completed project) = up to 3. Completed = project_ratings + agreements the student signed with status Completed, EXCLUDING agreements with an accepted Termination contract_request (a termination also runs CompleteProject and writes ratings, so it must be filtered out). Active = Accepted applications on unfinished projects held by the student OR anyone on their team (teamSide). Every door into work checks isAtCapacity inside the transaction after StudentTier::lockFor(): ProjectBoardController::apply, RespondToApplication (client accepts), RespondToInvitation (student accepts), InviteStudentRequest. Tiers never hide anyone: clients see every student (Recruit cards carry `capacity`), students see every open posting. HiringRule is gone.
