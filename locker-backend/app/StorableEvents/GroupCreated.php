<?php

declare(strict_types=1);

namespace App\StorableEvents;

use App\Support\Audit\AuditCategory;
use App\Support\Audit\Audited;
use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

#[Audited(AuditCategory::Admin, 'Group created')]
class GroupCreated extends ShouldBeStored
{
    public function __construct(
        public readonly string $groupUuid,
        public readonly string $name,
        public readonly ?string $description,
        public readonly int $actorUserId,
        public readonly string $createdAt,
        // ADR-0067 decision 7: null in events recorded before #489.
        public readonly ?int $organizationId = null,
    ) {}
}
