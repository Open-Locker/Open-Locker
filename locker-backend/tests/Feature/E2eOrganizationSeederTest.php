<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\LockerBank;
use App\Models\User;
use App\Services\CompartmentAccessService;
use Database\Seeders\E2eOrganizationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The Maestro flow mobile-app/.maestro/organization-boundary.yaml starts
 * with this seeder. The member of B must have a stored grant on a
 * compartment of the default organization that gives no access.
 */
class E2eOrganizationSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_seeds_a_stray_grant_that_gives_no_access(): void
    {
        $this->seed(E2eOrganizationSeeder::class);

        $member = User::query()->where('email', E2eOrganizationSeeder::MEMBER_EMAIL)->firstOrFail();
        $compartmentOfA = LockerBank::query()->where('name', E2eOrganizationSeeder::BANK_OF_A)->firstOrFail()->compartments()->firstOrFail();
        $compartmentOfB = LockerBank::query()->where('name', E2eOrganizationSeeder::BANK_OF_B)->firstOrFail()->compartments()->firstOrFail();

        $this->assertDatabaseHas('compartment_accesses', ['user_id' => $member->id, 'compartment_id' => $compartmentOfA->id, 'revoked_at' => null]);
        $access = app(CompartmentAccessService::class);
        $this->assertFalse($access->hasActiveAccess($member, $compartmentOfA));
        $this->assertTrue($access->hasActiveAccess($member, $compartmentOfB));
        $this->assertSame([E2eOrganizationSeeder::BANK_OF_B], $access->accessibleLockerBanksFor($member)->pluck('name')->all());

        // A second run changes nothing.
        $this->seed(E2eOrganizationSeeder::class);
        $this->assertSame(2, $member->compartmentAccesses()->count());
    }
}
