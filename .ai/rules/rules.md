---
paths:
  - app/Rules/UniquePostingTitle.php
---

# Rules

## Clients post unlimited projects, but no duplicate titles
ProjectPolicy::create no longer caps postings (2026-11-28). SaveProjectRequest puts App\Rules\UniquePostingTitle on `title`: normalised (trim, collapse spaces, lowercase) against the team's UNFINISHED postings (draft, pending review, open, in progress), ignoring the posting being edited. Completed/closed/archived/soft-deleted postings don't count, so a finished job can be re-posted. DuplicateProject bypasses the request, so it picks a free title itself ("X (copy)", "X (copy 2)"...). The dashboard's postingSlot prop and the "one posting at a time" notices are gone; canCreate/canPostProject only reflect permission and verification now.
