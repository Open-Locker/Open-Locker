<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrganizationRole;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Models\Organization;
use App\Models\User;
use App\Services\OrganizationMembershipService;
use App\Services\UserAdministrationService;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\MakesManagers;
use Tests\TestCase;

/**
 * Who changes the name and the email of a manager (ADR-0067, note of
 * 2026-12-25): the manager, an admin of each organization where the person is
 * a manager, and a platform admin. Two managers have the same rights, so the
 * email would give one of them the account of the other.
 */
class ManagerProfileChangeTest extends TestCase
{
    use MakesManagers;
    use RefreshDatabase;

    private Organization $library;

    private Organization $club;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->library = Organization::query()->where('slug', Organization::DEFAULT_SLUG)->firstOrFail();
    }

    /**
     * @return iterable<string, array{0: bool, 1: string, 2: string}>
     */
    public static function refusedChanges(): iterable
    {
        yield 'manager to manager, one organization' => [false, 'manager', 'manager'];
        yield 'manager to manager, several organizations' => [true, 'manager', 'manager'];
        yield 'admin of another organization to manager' => [true, 'manager, admin elsewhere', 'manager'];
        yield 'admin to a person who is also manager elsewhere' => [true, 'admin, manager elsewhere', 'member, manager elsewhere'];
        yield 'admin of one organization to a manager of both' => [true, 'admin, manager elsewhere', 'manager, manager elsewhere'];
    }

    #[DataProvider('refusedChanges')]
    public function test_the_name_and_the_email_stay(bool $multiOrganization, string $actorRoles, string $targetRoles): void
    {
        [$actor, $target] = $this->people($multiOrganization, $actorRoles, $targetRoles);
        $target->forceFill(['email_verified_at' => null])->save();

        Livewire::test(EditUser::class, ['record' => $target->getKey()])
            ->assertOk()
            ->assertFormFieldDisabled('first_name')
            ->assertFormFieldDisabled('last_name')
            ->assertFormFieldDisabled('email')
            // The other account actions stay.
            ->assertActionVisible('sendPasswordResetLink')
            ->assertActionVisible('sendVerificationEmail')
            ->call('save')
            ->assertForbidden();
        $this->assertThrows(
            fn () => app(UserAdministrationService::class)->updateProfile($actor, $target, 'New', 'Name', 'new@example.com'),
            AuthorizationException::class,
        );

        $this->assertSame('before@example.com', $target->fresh()?->email);
        $this->assertNotSame('New', $target->fresh()->first_name);
    }

    /**
     * @return iterable<string, array{0: bool, 1: string, 2: string}>
     */
    public static function allowedChanges(): iterable
    {
        foreach ([false, true] as $mode) {
            $name = $mode ? 'several organizations' : 'one organization';
            yield "own account, $name" => [$mode, 'manager', 'the actor'];
            yield "manager to member, $name" => [$mode, 'manager', 'member'];
            yield "organization admin to manager, $name" => [$mode, 'admin', 'manager'];
            yield "platform admin to manager, $name" => [$mode, 'platform admin', 'manager'];
        }
        yield 'admin of both organizations to a manager of both' => [true, 'admin, admin elsewhere', 'manager, manager elsewhere'];
        yield 'admin to a member of the other organization' => [true, 'admin, manager elsewhere', 'manager, member elsewhere'];
    }

    #[DataProvider('allowedChanges')]
    public function test_the_name_and_the_email_change(bool $multiOrganization, string $actorRoles, string $targetRoles): void
    {
        [, $target] = $this->people($multiOrganization, $actorRoles, $targetRoles);

        Livewire::test(EditUser::class, ['record' => $target->getKey()])
            ->assertFormFieldEnabled('first_name')
            ->assertFormFieldEnabled('last_name')
            ->assertFormFieldEnabled('email')
            ->fillForm(['first_name' => 'New', 'email' => 'new@example.com'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('new@example.com', $target->fresh()?->email);
        $this->assertSame('New', $target->fresh()->first_name);
    }

    /**
     * The panel acts in the library; "elsewhere" is the club.
     *
     * @return array{User, User}
     */
    private function people(bool $multiOrganization, string $actorRoles, string $targetRoles): array
    {
        config()->set('organizations.multi_organization', $multiOrganization);
        if ($multiOrganization) {
            $this->club = Organization::query()->create(['name' => 'Sportverein', 'slug' => 'sportverein']);
        }

        $actor = $this->personWith($actorRoles);
        $target = $targetRoles === 'the actor' ? $actor : $this->personWith($targetRoles);
        $target->forceFill(['email' => 'before@example.com'])->save();
        $this->actingAs($actor);
        Filament::setCurrentPanel('admin');
        Filament::setTenant($this->library);

        return [$actor, $target];
    }

    private function personWith(string $roles): User
    {
        $user = User::factory()->withoutOrganization()->create();

        foreach (explode(', ', $roles) as $role) {
            if ($role === 'platform admin') {
                $user->makeAdmin();

                continue;
            }

            $organization = str_ends_with($role, ' elsewhere') ? $this->club : $this->library;
            app(OrganizationMembershipService::class)->addMember($organization, $user, null, OrganizationRole::from(str_replace(' elsewhere', '', $role)));
        }

        return $user;
    }
}
