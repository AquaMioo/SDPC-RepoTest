---
paths:
  - resources/js/types/client.ts
---

# Types

## The posting meter's "users" item detects roles; it is tested through Node
projectFormCompletion()'s "Describe the users of the system" is describesSystemUsers(): whole-word, case-insensitive roles (staff, cashiers, customers, patients, branch...) and phrases (used by, for our, who will use), excluding "user-friendly" and "client-side". It used to be description.length >= 160, which held short briefs at 67%. tests/Feature/Client/PostingCompletenessTest runs the real TypeScript with `node` (type stripping, Node 22.18+/24) instead of a PHP copy, and skips when node is missing. Only the create page shows this panel; the edit page has none.
