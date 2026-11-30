<?php

namespace App\Actions\Messaging;

use App\Events\UnreadMessagesChanged;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Tell some accounts that their unread-message count has moved.
 *
 * The same posture as AnnounceMessage: the message or the read marker is
 * already saved, so a broadcaster that is down must never turn that into an
 * error page. A badge that is a few seconds late — it is right again on the
 * next page load — is the worst case.
 */
class AnnounceUnreadChange
{
    /**
     * @param  iterable<User>  $users
     */
    public function handle(iterable $users): void
    {
        $ids = collect($users)
            ->map(fn (User $user): int => $user->id)
            ->unique()
            ->values()
            ->all();

        if ($ids === []) {
            return;
        }

        try {
            UnreadMessagesChanged::dispatch($ids);
        } catch (Throwable $exception) {
            Log::warning('An unread-message count changed but could not be broadcast live.', [
                'users' => $ids,
                'reason' => $exception->getMessage(),
            ]);
        }
    }
}
