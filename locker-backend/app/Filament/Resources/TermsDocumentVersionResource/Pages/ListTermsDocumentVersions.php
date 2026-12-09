<?php

declare(strict_types=1);

namespace App\Filament\Resources\TermsDocumentVersionResource\Pages;

use App\Enums\LegalDocumentType;
use App\Filament\Resources\TermsDocumentVersionResource;
use App\Models\TermsDocumentVersion;
use App\Models\User;
use App\Services\TermsService;
use Filament\Actions;
use Filament\Forms\Components\RichEditor;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Throwable;

class ListTermsDocumentVersions extends ListRecords
{
    protected static string $resource = TermsDocumentVersionResource::class;

    public function getTitle(): string
    {
        return LegalDocumentType::Terms->label();
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('createDraftVersion')
                ->label(__('Create or update draft'))
                ->icon('heroicon-o-plus')
                ->modalHeading(__('Create or update a draft version'))
                ->modalDescription(__('Drafts are editable. Use the Publish action in the table when ready.'))
                ->slideOver()
                ->form([
                    RichEditor::make('content')
                        ->label(__('Content'))
                        ->default(fn (): string => (string) (TermsDocumentVersion::query()->orderByDesc('version')->value('content') ?? ''))
                        ->helperText(__('Starts with the latest version content so you can edit only what changed.'))
                        ->required()
                        ->columnSpanFull(),
                ])
                ->action(function (array $data): void {
                    /** @var TermsService $termsService */
                    $termsService = app(TermsService::class);
                    $actor = Auth::user();

                    try {
                        $termsService->createDraftVersion(
                            content: (string) $data['content'],
                            actor: $actor instanceof User ? $actor : null,
                        );
                    } catch (Throwable $e) {
                        Log::error('Failed to create terms draft version from Filament.', [
                            'error' => $e->getMessage(),
                        ]);

                        Notification::make()
                            ->title(__('Publish failed'))
                            ->body(__('Please try again. Details are in the server log.'))
                            ->danger()
                            ->send();

                        return;
                    }

                    Notification::make()
                        ->title(__('Draft updated'))
                        ->success()
                        ->send();
                }),
        ];
    }
}
