<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Enums\LegalDocumentType;
use App\Models\PrivacyPolicyVersion;
use App\Models\TermsDocumentVersion;
use App\Models\User;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\RichEditor;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Throwable;

/**
 * The parts that the terms and the privacy policy admin pages share, so the
 * two legal documents look and work the same: one draft, publish it, view
 * published versions. Each page passes in its own service calls.
 */
final class LegalDocumentAdmin
{
    /**
     * @param  list<Column>  $afterVersion  extra columns for one page only
     * @return list<Column>
     */
    public static function columns(array $afterVersion = []): array
    {
        return [
            TextColumn::make('version')
                ->label(__('Version'))
                ->badge()
                ->sortable(),
            ...$afterVersion,
            IconColumn::make('is_published')
                ->boolean()
                ->label(__('Published')),
            TextColumn::make('created_by_display_name')
                ->label(__('Created by'))
                ->state(fn (TermsDocumentVersion|PrivacyPolicyVersion $record): ?string => $record->createdByUser?->fullName())
                ->placeholder('-'),
            TextColumn::make('published_at')
                ->label(__('Published at'))
                ->dateTime()
                ->placeholder('-')
                ->sortable(),
            TextColumn::make('created_at')
                ->label(__('Created at'))
                ->dateTime()
                ->sortable()
                ->toggleable(isToggledHiddenByDefault: true),
        ];
    }

    /**
     * View on published rows, Edit draft and Publish on the draft row.
     *
     * @template TVersion of TermsDocumentVersion|PrivacyPolicyVersion
     *
     * @param  Closure(TVersion, string): mixed  $updateDraft
     * @param  Closure(TVersion, ?User): mixed  $publishDraft
     * @return list<Action>
     */
    public static function rowActions(Closure $updateDraft, Closure $publishDraft, string $publishDescription): array
    {
        return [
            Action::make('view')
                ->label(__('View'))
                ->icon('heroicon-o-eye')
                ->visible(fn (TermsDocumentVersion|PrivacyPolicyVersion $record): bool => $record->is_published)
                ->modalHeading(fn (TermsDocumentVersion|PrivacyPolicyVersion $record): string => __('Version').' '.$record->version)
                ->modalContent(fn (TermsDocumentVersion|PrivacyPolicyVersion $record): HtmlString => new HtmlString(
                    '<div class="fi-prose">'.Str::sanitizeHtml((string) $record->content).'</div>'
                ))
                ->slideOver()
                // The X in the panel header closes it.
                ->modalFooterActions([]),
            Action::make('editDraft')
                ->label(__('Edit draft'))
                ->icon('heroicon-o-pencil-square')
                ->slideOver()
                ->visible(fn (TermsDocumentVersion|PrivacyPolicyVersion $record): bool => ! $record->is_published)
                ->form([self::contentEditor()])
                ->fillForm(fn (TermsDocumentVersion|PrivacyPolicyVersion $record): array => [
                    'content' => (string) $record->content,
                ])
                ->action(
                    function (TermsDocumentVersion|PrivacyPolicyVersion $record, array $data) use ($updateDraft): void {
                        try {
                            /** @var TVersion $record */
                            $updateDraft($record, (string) $data['content']);
                        } catch (Throwable $e) {
                            self::notifyFailure(__('Draft update failed'), $e->getMessage());

                            return;
                        }

                        Notification::make()->title(__('Draft updated'))->success()->send();
                    }),
            Action::make('publishDraft')
                ->label(__('Publish'))
                ->icon('heroicon-o-paper-airplane')
                ->color('success')
                ->visible(fn (TermsDocumentVersion|PrivacyPolicyVersion $record): bool => ! $record->is_published)
                ->requiresConfirmation()
                ->modalHeading(__('Publish this draft version?'))
                ->modalDescription($publishDescription)
                ->action(
                    function (TermsDocumentVersion|PrivacyPolicyVersion $record) use ($publishDraft): void {
                        try {
                            /** @var TVersion $record */
                            $publishDraft($record, self::actor());
                        } catch (Throwable $e) {
                            self::notifyFailure(__('Publish failed'), $e->getMessage());

                            return;
                        }

                        Notification::make()->title(__('Version published'))->success()->send();
                    }),
        ];
    }

    /**
     * Header action. The editor starts with the newest version's content.
     *
     * @param  Closure(string, ?User): mixed  $createDraft
     * @param  Closure(): ?string  $latestContent
     */
    public static function createDraftAction(LegalDocumentType $type, Closure $createDraft, Closure $latestContent): Action
    {
        return Action::make('createDraftVersion')
            ->label(__('Create or update draft'))
            ->icon('heroicon-o-plus')
            ->modalHeading(__('Create or update a draft version'))
            ->modalDescription(__('Drafts are editable. Use the Publish action in the table when ready.'))
            ->slideOver()
            ->form([
                self::contentEditor()
                    ->default(fn (): string => (string) ($latestContent() ?? ''))
                    ->helperText(__('Starts with the latest version content so you can edit only what changed.')),
            ])
            ->action(function (array $data) use ($type, $createDraft): void {
                try {
                    $createDraft((string) $data['content'], self::actor());
                } catch (Throwable $e) {
                    Log::error('Failed to create a legal document draft from Filament.', [
                        'document' => $type->value,
                        'error' => $e->getMessage(),
                    ]);
                    self::notifyFailure(__('Draft update failed'), __('Please try again. Details are in the server log.'));

                    return;
                }

                Notification::make()->title(__('Draft updated'))->success()->send();
            });
    }

    private static function contentEditor(): RichEditor
    {
        return RichEditor::make('content')
            ->label(__('Content'))
            ->required()
            ->columnSpanFull();
    }

    private static function actor(): ?User
    {
        $actor = Auth::user();

        return $actor instanceof User ? $actor : null;
    }

    private static function notifyFailure(string $title, string $body): void
    {
        Notification::make()->title($title)->body($body)->danger()->send();
    }
}
