<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Save a change that needs a right. The rights are checked under a lock,
 * because a role may have changed after the page checked it. A role change that
 * also goes through this class waits until the save is done. The console
 * commands and the seeding can give the platform admin role without this lock.
 *
 * It may run inside another authorized change of the same users, and inside
 * LastAdminGuard, which takes its own lock first. Do not send mail or call
 * another system in the change, because the locks are held until the commit.
 */
class AuthorizedChange
{
    /**
     * @template TReturn
     *
     * @param  iterable<int, User>  $targets  The users whose roles the rule reads, besides the actor.
     * @param  Closure(): void  $authorize  Throws when the actor may not make the change.
     * @param  Closure(): TReturn  $change
     * @return TReturn
     */
    public function run(User $actor, iterable $targets, Closure $authorize, Closure $change): mixed
    {
        $users = [$actor, ...$targets];

        return DB::transaction(function () use ($users, $authorize, $change): mixed {
            $this->lock($users);
            $this->forgetRoles($users);
            $authorize();

            return $change();
        });
    }

    /**
     * Hold these user rows until the end of the transaction. A grant holds the
     * same row (OrganizationMembershipService::holdMembership()). The rows are
     * in the order of their ids, so two people who remove each other do not
     * wait for each other for ever. "No key" lets other transactions still
     * refer to these users.
     *
     * @param  array<int, User>  $users
     */
    private function lock(array $users): void
    {
        User::query()
            ->whereKey(array_map(static fn (User $user): int => $user->id, $users))
            ->orderBy('id')
            ->lock('for no key update')
            ->get(['id']);
    }

    /**
     * @param  array<int, User>  $users
     */
    private function forgetRoles(array $users): void
    {
        foreach ($users as $user) {
            $user->flushPermissionCache();
            $user->unsetRelation('userRoles');
            $user->unsetRelation('organizations');
        }
    }
}
