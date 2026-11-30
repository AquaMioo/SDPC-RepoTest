---
paths:
  - 'app/Http/Controllers/Settings/**'
---

# Settings

## Self-deletion is held only by an ongoing contract, and goes through DeleteUserAccount
ProfileController::destroy checks User::hasOngoingContract() (Draft, AwaitingSignatures, Active) — a Completed agreement no longer blocks, which had trapped everyone who ever finished a project. The admin path still uses hasContract() (Completed included); unchanged on purpose. Deletion runs App\Actions\Admin\DeleteUserAccount: solo teams are force-deleted (a client's business takes its postings and completed agreements), a team others are on is handed on (PassTeamLeadership) and its chats released, open removal votes about the person are concluded. The delete dialog (components/delete-user.tsx) lists what goes before the Cancel / Delete account buttons.
