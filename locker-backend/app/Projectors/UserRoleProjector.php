<?php

declare(strict_types=1);

namespace App\Projectors;

use App\Models\UserRole;
use App\StorableEvents\UserRoleGranted;
use App\StorableEvents\UserRoleRevoked;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Spatie\EventSourcing\EventHandlers\Projectors\Projector;

/**
 * Builds the user_roles read model. Intentionally NOT queued: role changes must
 * take effect immediately for the next authorization check.
 *
 * Stores each role as the event names it, also the deprecated `admin` of old
 * events, so a replay gives the same rows as the live run.
 */
class UserRoleProjector extends Projector
{
    public function onUserRoleGranted(UserRoleGranted $event): void
    {
        // Deleting a user cascades their roles away and clears them as the
        // actor. A replay must give the same rows and not violate the keys.
        $existingIds = DB::table('users')->whereIn('id', [$event->userId, $event->actorUserId])->pluck('id')->all();

        if (! in_array($event->userId, $existingIds, true)) {
            return;
        }

        UserRole::query()->updateOrCreate(
            [
                'user_id' => $event->userId,
                'role' => $event->role,
            ],
            [
                'granted_by_user_id' => in_array($event->actorUserId, $existingIds, true) ? $event->actorUserId : null,
                'granted_at' => Carbon::parse($event->grantedAt),
            ]
        );
    }

    public function onUserRoleRevoked(UserRoleRevoked $event): void
    {
        UserRole::query()
            ->where('user_id', $event->userId)
            ->where('role', $event->role)
            ->delete();
    }
}
