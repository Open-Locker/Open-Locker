<?php

declare(strict_types=1);

namespace App\StorableEvents;

use App\Support\Audit\AuditCategory;
use App\Support\Audit\Audited;
use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

#[Audited(AuditCategory::Access, 'Group access revoked')]
class GroupCompartmentAccessRevoked extends ShouldBeStored
{
    public function __construct(
        public readonly string $groupUuid,
        public readonly string $compartmentUuid,
        // Null when the system recorded the event, as the #489 migration does.
        public readonly ?int $actorUserId,
        public readonly string $revokedAt,
        // ADR-0067 decision 7: null in events recorded before #489.
        public readonly ?int $organizationId = null,
    ) {}
}
