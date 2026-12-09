<?php

declare(strict_types=1);

namespace App\Filament\Resources\PrivacyPolicyVersionResource\Pages;

use App\Filament\Resources\PrivacyPolicyVersionResource;
use App\Models\User;
use App\Services\PrivacyPolicyService;
use Filament\Actions;
use Filament\Forms\Components\RichEditor;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Facades\Auth;

class ListPrivacyPolicyVersions extends ListRecords
{
    protected static string $resource = PrivacyPolicyVersionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('publishVersion')
                ->label(__('Publish new version'))
                ->icon('heroicon-o-paper-airplane')
                ->modalHeading(__('Publish a new privacy policy version'))
                ->modalDescription(__('The app shows the newest version to everyone, also before sign-in. Published versions cannot be changed. Users do not need to accept it.'))
                ->slideOver()
                ->form([
                    RichEditor::make('content')
                        ->label(__('Content'))
                        ->default(fn (): string => (string) app(PrivacyPolicyService::class)->current()?->content)
                        ->helperText(__('Starts with the newest version so you can edit only what changed.'))
                        ->required()
                        ->columnSpanFull(),
                ])
                ->action(function (array $data, PrivacyPolicyService $privacyPolicyService): void {
                    $actor = Auth::user();

                    $privacyPolicyService->publish(
                        content: (string) $data['content'],
                        actor: $actor instanceof User ? $actor : null,
                    );

                    Notification::make()
                        ->title(__('Version published'))
                        ->success()
                        ->send();
                }),
        ];
    }
}
