<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Aggregates\CompartmentAccessAggregate;
use App\Models\Compartment;
use App\Models\LockerBank;
use App\Models\Organization;
use App\Models\User;
use App\Services\CompartmentAccessService;
use App\Services\OrganizationMembershipService;
use App\Services\TermsService;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Test data for the Maestro flow mobile-app/.maestro/organization-boundary.yaml.
 *
 * A member of organization B has grants on a compartment of B and on a
 * compartment of the default organization. The app must show only the bank
 * of B (ADR-0067 decision 4). The seeder runs once; later runs change nothing.
 * Set MULTI_ORGANIZATION=true: with two organizations, the backend does not
 * start while the mode is off.
 *
 * Since #489, CompartmentAccessService refuses the grant in the default
 * organization. Old events and rows can still hold such a grant, so the
 * seeder records it through the aggregate, and the flow proves that the app
 * hides it.
 */
class E2eOrganizationSeeder extends Seeder
{
    public const MEMBER_EMAIL = 'e2e-org-member@example.com';

    public const OPERATOR_EMAIL = 'e2e-org-operator@example.com';

    public const BANK_OF_A = 'E2E Bank Organization A';

    public const BANK_OF_B = 'E2E Bank Organization B';

    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new RuntimeException('E2eOrganizationSeeder runs only in the local and testing environments.');
        }

        if (User::query()->where('email', self::MEMBER_EMAIL)->exists()) {
            return;
        }

        $organizationA = Organization::query()->where('slug', Organization::DEFAULT_SLUG)->firstOrFail();
        $organizationB = Organization::query()->firstOrCreate(['slug' => 'e2e-organization-b'], ['name' => 'E2E Organization B']);

        $operator = User::factory()->create(['first_name' => 'E2E', 'last_name' => 'Operator', 'email' => self::OPERATOR_EMAIL]);
        $operator->makeAdmin();

        $member = User::factory()->withoutOrganization()->create(['first_name' => 'E2E', 'last_name' => 'Member', 'email' => self::MEMBER_EMAIL]);
        app(OrganizationMembershipService::class)->addMember($organizationB, $member, $operator->id);

        $bankOfA = LockerBank::factory()->create(['name' => self::BANK_OF_A, 'organization_id' => $organizationA->id]);
        $bankOfB = LockerBank::factory()->create(['name' => self::BANK_OF_B, 'organization_id' => $organizationB->id]);

        $compartmentOfA = Compartment::factory()->for($bankOfA)->create(['number' => 1]);
        CompartmentAccessAggregate::retrieve(CompartmentAccessAggregate::aggregateUuidFor($member->id, (string) $compartmentOfA->id))
            ->grantAccess(
                userId: $member->id,
                actorUserId: $operator->id,
                compartmentUuid: (string) $compartmentOfA->id,
                grantedAt: now(),
                organizationId: $organizationA->id,
            )
            ->persist();
        app(CompartmentAccessService::class)->grantAccess($member, Compartment::factory()->for($bankOfB)->create(['number' => 1]), actor: $operator);

        $terms = app(TermsService::class);
        if ($terms->activeVersion() !== null) {
            $terms->acceptCurrentTerms($member);
        }
    }
}
