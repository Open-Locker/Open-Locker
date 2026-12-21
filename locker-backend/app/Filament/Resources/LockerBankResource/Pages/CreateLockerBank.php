<?php

declare(strict_types=1);

namespace App\Filament\Resources\LockerBankResource\Pages;

use App\Filament\Resources\LockerBankResource;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;

class CreateLockerBank extends CreateRecord
{
    protected static string $resource = LockerBankResource::class;

    /**
     * ADR-0067 decision 5: a bank belongs to the organization it was created in.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['organization_id'] = Filament::getTenant()?->getKey();

        return $data;
    }
}
