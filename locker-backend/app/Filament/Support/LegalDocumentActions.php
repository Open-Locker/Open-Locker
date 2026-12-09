<?php

declare(strict_types=1);

namespace App\Filament\Support;

use Filament\Actions\Action;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/**
 * Row actions that the terms and the privacy policy admin pages share, so the
 * two legal documents look and work the same.
 */
final class LegalDocumentActions
{
    /**
     * Read-only view of a published version, in the same side panel as
     * "Create or update draft". Drafts use "Edit draft" instead.
     */
    public static function view(): Action
    {
        return Action::make('view')
            ->label(__('View'))
            ->icon('heroicon-o-eye')
            ->visible(fn (Model $record): bool => (bool) $record->getAttribute('is_published'))
            ->modalHeading(fn (Model $record): string => __('Version').' '.$record->getAttribute('version'))
            ->modalContent(fn (Model $record): HtmlString => new HtmlString(
                '<div class="fi-prose">'.Str::sanitizeHtml((string) $record->getAttribute('content')).'</div>'
            ))
            ->slideOver()
            // The X in the panel header closes it.
            ->modalFooterActions([]);
    }
}
