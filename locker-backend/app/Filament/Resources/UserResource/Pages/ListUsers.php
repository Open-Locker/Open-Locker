<?php

declare(strict_types=1);

namespace App\Filament\Resources\UserResource\Pages;

use App\Filament\Resources\UserResource;
use App\Models\User;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListUsers extends ListRecords
{
    public const WITHOUT_ORGANIZATION = 'without_organization';

    protected static string $resource = UserResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make(),
        ];
    }

    /**
     * Only a platform admin sees the accounts without an organization. With
     * one organization, the tab shows only when such an account exists.
     *
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        if (! UserResource::seesAccountsWithoutOrganization()) {
            return [];
        }

        $count = User::query()->whereDoesntHave('organizations')->count();

        if ($count === 0 && ! config('organizations.multi_organization')) {
            return [];
        }

        return [
            'in_organization' => Tab::make(__('Members'))
                ->modifyQueryUsing(fn (Builder $query): Builder => UserResource::onlyMembers($query)),
            self::WITHOUT_ORGANIZATION => Tab::make(__('Without organization'))
                ->badge($count === 0 ? null : $count)
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereDoesntHave('organizations')),
        ];
    }
}
