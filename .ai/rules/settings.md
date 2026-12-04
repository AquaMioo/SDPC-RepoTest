---
paths:
  - 'app/Http/Controllers/Settings/**'
---

# Settings

## Self-deletion is held only by an ongoing contract, and goes through DeleteUserAccount
ProfileController::destroy checks User::hasOngoingContract() (Draft, AwaitingSignatures, Active) — a Completed agreement no longer blocks, which had trapped everyone who ever finished a project. The admin path still uses hasContract() (Completed included); unchanged on purpose. Deletion runs App\Actions\Admin\DeleteUserAccount: solo teams are force-deleted (a client's business takes its postings and completed agreements), a team others are on is handed on (PassTeamLeadership) and its chats released, open removal votes about the person are concluded. The delete dialog (components/delete-user.tsx) lists what goes before the Cancel / Delete account buttons.

## Google-signup clients create their first password under Security (2026-12-04)
User::needsFirstPassword() = client with password null (Google sign-up). For them only: security.edit uses RequirePasswordUnlessFirstPassword (skips the confirm screen they could never pass), PasswordUpdateRequest drops current_password and applies the sign-up rules (passwordRules + 12-32, same messages), and SecurityController::update marks the session passwordConfirmed() so Security reloads as the ordinary page. The page gets createsFirstPassword. Students without a password keep PasswordSetupController (mailed code); every account with a password is unchanged.
