<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\Permission;
use App\Models\Compartment;
use App\Models\LockerBank;

class CompartmentStatusBroadcastService
{
    public function __construct(
        private readonly CompartmentAccessService $compartmentAccessService,
        private readonly OrganizationRoles $organizationRoles,
    ) {}

    /**
     * Users who should receive realtime compartment status for this compartment:
     * active access holders, the admins of its organization, and installation
     * roles allowed to open compartments. An installation role can open the
     * compartments of every organization, so it needs no membership here.
     *
     * @return list<int>
     */
    public function recipientUserIdsForCompartment(Compartment $compartment): array
    {
        return $this->statusRecipientUserIds([$compartment->id], $compartment->organization_id);
    }

    /**
     * Users who should receive the content note of this compartment. The note
     * is free text of a member, so an installation role gets it only as a
     * member of the organization (#493).
     *
     * @return list<int>
     */
    public function recipientUserIdsForCompartmentNote(Compartment $compartment): array
    {
        return $this->organizationRecipientUserIds([$compartment->id], $compartment->organization_id);
    }

    /**
     * Users who should receive realtime status for any compartment in this bank.
     *
     * A bank's connection state is relevant to exactly the people who can act on
     * something inside it, so the audience is the union of the per-compartment
     * audiences rather than a separate rule.
     *
     * @return list<int>
     */
    public function recipientUserIdsForLockerBank(LockerBank $lockerBank): array
    {
        $compartmentIds = array_values($lockerBank->compartments()->pluck('id')->all());

        return $compartmentIds === [] ? [] : $this->statusRecipientUserIds($compartmentIds, $lockerBank->organization_id);
    }

    /**
     * @param  list<mixed>  $compartmentIds  Compartments of this organization.
     * @return list<int>
     */
    private function statusRecipientUserIds(array $compartmentIds, int $organizationId): array
    {
        return array_values(array_unique([
            ...$this->organizationRecipientUserIds($compartmentIds, $organizationId),
            ...$this->organizationRoles->userIdsWithInstallationPermission(Permission::CompartmentOpen),
        ]));
    }

    /**
     * @param  list<mixed>  $compartmentIds  Compartments of this organization.
     * @return list<int>
     */
    private function organizationRecipientUserIds(array $compartmentIds, int $organizationId): array
    {
        return array_values(array_unique([
            ...$this->compartmentAccessService->userIdsWithActiveAccess($compartmentIds),
            ...$this->organizationRoles->userIdsWithPermissionIn($organizationId, Permission::CompartmentOpen),
        ]));
    }
}
