<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\Compartment;
use App\Models\CompartmentAccess;
use App\Models\CompartmentOpenRequest;
use App\Models\Group;
use App\Models\GroupCompartmentAccess;
use App\Models\LockerBank;
use App\Models\Organization;
use App\Models\User;
use App\Services\CompartmentAccessService;
use App\Services\GroupAccessService;
use App\Services\OrganizationMembershipService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert;

/**
 * Creates one record of a model in a given organization, for tests that
 * check the organization boundary of the admin panel (ADR-0067 decision 17).
 * A model without an entry here fails the test, so a new organization-owned
 * model needs an entry before its resource or relation manager can pass.
 */
trait CreatesOrganizationRecords
{
    private ?User $recordsAdmin = null;

    /**
     * @param  class-string<Model>  $model
     */
    protected function recordIn(string $model, Organization $organization): Model
    {
        return match ($model) {
            LockerBank::class => LockerBank::factory()->create(['organization_id' => $organization->id]),
            Compartment::class => Compartment::factory()->for(LockerBank::factory()->create(['organization_id' => $organization->id]))->create(),
            Group::class => Group::factory()->create(['organization_id' => $organization->id]),
            User::class => $this->memberIn($organization),
            CompartmentOpenRequest::class => $this->openRequestFor($this->recordIn(Compartment::class, $organization)),
            default => Assert::fail("No record factory for $model. Add one to ".self::class.'.'),
        };
    }

    /**
     * A record of the related model in the given organization. When the owner
     * is in the same organization, the record is related to the owner, so a
     * relation manager of the owner lists it.
     *
     * @param  class-string<Model>  $related
     */
    protected function relatedRecordIn(string $related, Organization $organization, Model $owner): Model
    {
        $own = fn (string $class): ?Model => $owner instanceof $class && (int) $owner->getAttribute('organization_id') === $organization->id ? $owner : null;
        $userOwner = $owner instanceof User && $owner->isMemberOfOrganization($organization->id) ? $owner : null;

        switch ($related) {
            case CompartmentAccess::class:
                /** @var Compartment $compartment */
                $compartment = $own(Compartment::class) ?? $this->recordIn(Compartment::class, $organization);
                $user = $userOwner ?? $this->memberIn($organization);
                app(CompartmentAccessService::class)->grantAccess($user, $compartment, actor: $this->recordsAdmin());

                return CompartmentAccess::query()->where('user_id', $user->id)->where('compartment_id', $compartment->id)->sole();
            case GroupCompartmentAccess::class:
                /** @var Group $group */
                $group = $own(Group::class) ?? $this->recordIn(Group::class, $organization);
                /** @var Compartment $compartment */
                $compartment = $own(Compartment::class) ?? $this->recordIn(Compartment::class, $organization);
                app(GroupAccessService::class)->grantCompartmentAccess($group, $compartment, actor: $this->recordsAdmin());

                return GroupCompartmentAccess::query()->where('group_id', $group->id)->where('compartment_id', $compartment->id)->sole();
            case User::class:
                /** @var Group $group */
                $group = $own(Group::class) ?? $this->recordIn(Group::class, $organization);
                $user = $this->memberIn($organization);
                app(GroupAccessService::class)->addUser($group, $user, actor: $this->recordsAdmin());

                return $user;
            case Group::class:
                /** @var Group $group */
                $group = $this->recordIn(Group::class, $organization);
                app(GroupAccessService::class)->addUser($group, $userOwner ?? $this->memberIn($organization), actor: $this->recordsAdmin());

                return $group;
            case Compartment::class:
                /** @var LockerBank|null $bank */
                $bank = $own(LockerBank::class);

                return $bank === null ? $this->recordIn(Compartment::class, $organization) : Compartment::factory()->for($bank)->create();
            case CompartmentOpenRequest::class:
                /** @var LockerBank|null $bank */
                $bank = $own(LockerBank::class);

                return $this->openRequestFor($bank === null ? $this->recordIn(Compartment::class, $organization) : Compartment::factory()->for($bank)->create());
        }

        Assert::fail("No related record factory for $related. Add one to ".self::class.'.');
    }

    protected function memberIn(Organization $organization): User
    {
        $user = User::factory()->withoutOrganization()->create();
        app(OrganizationMembershipService::class)->addMember($organization, $user);

        return $user;
    }

    private function openRequestFor(Model $compartment): CompartmentOpenRequest
    {
        return CompartmentOpenRequest::query()->create([
            'command_id' => (string) Str::uuid(),
            'compartment_id' => $compartment->getKey(),
            'authorization_type' => 'admin',
            'status' => 'requested',
            'requested_at' => now(),
        ]);
    }

    private function recordsAdmin(): User
    {
        if ($this->recordsAdmin === null) {
            $this->recordsAdmin = User::factory()->create();
            $this->recordsAdmin->makeAdmin();
        }

        return $this->recordsAdmin;
    }
}
