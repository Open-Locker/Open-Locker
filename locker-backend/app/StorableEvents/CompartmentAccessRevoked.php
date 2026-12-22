<?php

declare(strict_types=1);

namespace App\StorableEvents;

use App\Support\Audit\AuditCategory;
use App\Support\Audit\Audited;
use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

#[Audited(AuditCategory::Access, 'Access revoked')]
class CompartmentAccessRevoked extends ShouldBeStored
{
    public function __construct(
        public readonly int $userId,
        // Null when the system recorded the event, as the #489 migration does.
        public readonly ?int $actorUserId,
        public readonly string $compartmentUuid,
        public readonly string $revokedAt,
        // ADR-0067 decision 7: null in events recorded before #489.
        public readonly ?int $organizationId = null,
    ) {}
}
