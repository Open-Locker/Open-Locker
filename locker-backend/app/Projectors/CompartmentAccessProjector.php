<?php

declare(strict_types=1);

namespace App\Projectors;

use App\Models\CompartmentAccess;
use App\StorableEvents\CompartmentAccessGranted;
use App\StorableEvents\CompartmentAccessRevoked;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Spatie\EventSourcing\EventHandlers\Projectors\Projector;

/**
 * ADR-0067 decision 8: never reads the organization context. Events from
 * before #489 have no organizationId; the grant then takes the organization
 * of its compartment.
 */
class CompartmentAccessProjector extends Projector
{
    public function onCompartmentAccessGranted(CompartmentAccessGranted $event): void
    {
        $compartmentOrganizationId = DB::table('compartments')->where('id', $event->compartmentUuid)->value('organization_id');
        $organizationId = $event->organizationId ?? $compartmentOrganizationId;

        // Old events can grant across organizations. Such a grant never gave
        // access, the #489 migration removed it, and the composite foreign
        // keys refuse it. Skip it, so that a replay gives the same rows.
        if ($compartmentOrganizationId === null
            || (int) $organizationId !== (int) $compartmentOrganizationId
            || ! DB::table('organization_user')->where('user_id', $event->userId)->where('organization_id', $organizationId)->exists()) {
            return;
        }

        $grantedAt = Carbon::parse($event->grantedAt);
        $expiresAt = $event->expiresAt ? Carbon::parse($event->expiresAt) : null;

        CompartmentAccess::query()->updateOrCreate(
            [
                'user_id' => $event->userId,
                'compartment_id' => $event->compartmentUuid,
            ],
            [
                'organization_id' => $organizationId,
                'granted_at' => $grantedAt,
                'granted_by_user_id' => $event->actorUserId,
                'expires_at' => $expiresAt,
                'revoked_at' => null,
                'revoked_by_user_id' => null,
                'notes' => $event->notes,
            ]
        );
    }

    public function onCompartmentAccessRevoked(CompartmentAccessRevoked $event): void
    {
        CompartmentAccess::query()
            ->where('user_id', $event->userId)
            ->where('compartment_id', $event->compartmentUuid)
            ->update([
                'revoked_at' => Carbon::parse($event->revokedAt),
                'revoked_by_user_id' => $event->actorUserId,
            ]);
    }
}
