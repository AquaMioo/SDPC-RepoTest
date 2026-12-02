---
paths:
  - 'app/Listeners/**'
---

# Listeners

## No notifications reach a student with an unfinished profile
SuppressNotificationsUntilProfileComplete listens to NotificationSending (event discovery) and returns false — cancelling every channel — when the notifiable User::mustCompleteProfile(). It returns null (never true) otherwise, so it never halts other listeners. ALWAYS_SENT keeps account essentials going: EmailOneTimePassword, AccountAccessBlocked, AddedToTeam (a batch-created account's how-to-log-in email), ResetPassword, VerifyEmail. HandleInertiaRequests also shares 0/[] for unreadNotifications, recentNotifications and unreadMessages while locked. Notification::fake() does not fire NotificationSending, so test suppression with real database sends.
