<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\CompartmentResource\Pages\ViewCompartment;
use App\Filament\Resources\CompartmentResource\RelationManagers\GroupAccessesRelationManager;
use App\Filament\Resources\CompartmentResource\RelationManagers\UserAccessesRelationManager;
use App\Filament\Resources\GroupResource\Pages\EditGroup;
use App\Filament\Resources\GroupResource\RelationManagers\CompartmentAccessesRelationManager as GroupCompartmentAccessesRelationManager;
use App\Filament\Resources\GroupResource\RelationManagers\MembersRelationManager;
use App\Filament\Resources\LockerBankResource\Pages\EditLockerBank;
use App\Filament\Resources\LockerBankResource\RelationManagers\CompartmentsRelationManager;
use App\Filament\Resources\LockerBankResource\RelationManagers\OpenRequestsRelationManager;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Filament\Resources\UserResource\RelationManagers\CompartmentAccessesRelationManager as UserCompartmentAccessesRelationManager;
use App\Filament\Resources\UserResource\RelationManagers\GroupMembershipsRelationManager;
use App\Models\Compartment;
use App\Models\Group;
use App\Models\LockerBank;
use App\Models\User;
use Filament\Tables\Contracts\HasTable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * #490: an empty relation manager table shows a translated heading. The
 * default heading uses the English model name, for example "Keine group
 * compartment accesses".
 */
class RelationManagerEmptyStateTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{class-string, class-string, class-string<Model>, string, string}>
     */
    public static function relationManagers(): array
    {
        return [
            'compartment user grants' => [UserAccessesRelationManager::class, ViewCompartment::class, Compartment::class, 'Keine Benutzerzugänge', 'No user access'],
            'compartment group grants' => [GroupAccessesRelationManager::class, ViewCompartment::class, Compartment::class, 'Keine Gruppenzugänge', 'No group access'],
            'group compartment grants' => [GroupCompartmentAccessesRelationManager::class, EditGroup::class, Group::class, 'Keine Fachzugänge', 'No compartment access'],
            'group members' => [MembersRelationManager::class, EditGroup::class, Group::class, 'Keine Mitglieder', 'No members'],
            'locker bank compartments' => [CompartmentsRelationManager::class, EditLockerBank::class, LockerBank::class, 'Keine Fächer', 'No compartments'],
            'locker bank open requests' => [OpenRequestsRelationManager::class, EditLockerBank::class, LockerBank::class, 'Keine Öffnungsbefehle', 'No open commands'],
            'user compartment grants' => [UserCompartmentAccessesRelationManager::class, EditUser::class, User::class, 'Keine Fachzugänge', 'No compartment access'],
            'user group memberships' => [GroupMembershipsRelationManager::class, EditUser::class, User::class, 'Keine Gruppen', 'No groups'],
        ];
    }

    /**
     * @param  class-string  $relationManager
     * @param  class-string  $pageClass
     * @param  class-string<Model>  $ownerModel
     */
    #[DataProvider('relationManagers')]
    public function test_the_empty_table_has_a_translated_heading(string $relationManager, string $pageClass, string $ownerModel, string $german, string $english): void
    {
        $admin = User::factory()->create();
        $admin->makeAdmin();
        $this->actingAs($admin);
        $owner = $ownerModel::factory()->create();

        foreach (['de' => $german, 'en' => $english] as $locale => $heading) {
            app()->setLocale($locale);
            /** @var HasTable $table */
            $table = Livewire::test($relationManager, ['ownerRecord' => $owner, 'pageClass' => $pageClass])->instance();

            $this->assertSame($heading, $table->getTable()->getEmptyStateHeading(), "$relationManager in $locale");
        }
    }
}
