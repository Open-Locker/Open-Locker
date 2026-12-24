<?php

declare(strict_types=1);

namespace App\StorableEvents;

use App\Support\Audit\AuditCategory;
use App\Support\Audit\Audited;
use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * An existing member gets another role in the organization (ADR-0067
 * decision 9). `actorUserId` is null for a system change, such as the upgrade.
 */
#[Audited(AuditCategory::Admin, 'Organization role changed')]
class UserOrganizationRoleChanged extends ShouldBeStored
{
    public function __construct(
        public readonly int $organizationId,
        public readonly int $userId,
        public readonly string $role,
        public readonly ?int $actorUserId,
        public readonly string $changedAt,
    ) {}
}
