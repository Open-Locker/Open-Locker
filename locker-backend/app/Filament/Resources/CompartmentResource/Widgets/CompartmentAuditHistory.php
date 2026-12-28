<?php

declare(strict_types=1);

namespace App\Filament\Resources\CompartmentResource\Widgets;

use App\Enums\Permission;
use App\Filament\Resources\AuditLogResource;
use App\Models\AuditEvent;
use App\Support\Audit\AuditEventPresenter;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Model;

/**
 * Audit history of one compartment on its detail page (#370), so managers can
 * see who opened it last. It needs no right on the central audit log: whoever
 * manages the access of the compartment sees its openings and access changes
 * (#491). A platform admin also sees the other events.
 */
class CompartmentAuditHistory extends TableWidget
{
    public ?Model $record = null;

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return auth()->user()?->can(Permission::CompartmentAccessManage->value) ?? false;
    }

    /**
     * Runs on each request, also on a Livewire update. The organization of
     * the compartment decides, not the one of the page.
     */
    public function booted(): void
    {
        abort_unless($this->record !== null && auth()->user()?->can(Permission::CompartmentAccessManage->value, $this->record), 403);
    }

    public function table(Table $table): Table
    {
        $presenter = app(AuditEventPresenter::class);

        return $table
            ->heading(__('History'))
            ->query(fn () => AuditEvent::query()
                ->whereIn('event_class', AuditLogResource::visibleEventClasses())
                ->where('event_properties->compartmentUuid', (string) $this->record?->getKey()))
            ->defaultSort('id', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('created_at')
                    ->label(__('When'))
                    ->dateTime(),
                Tables\Columns\TextColumn::make('type')
                    ->label(__('Event'))
                    ->badge()
                    ->color('gray')
                    ->state(fn (AuditEvent $record): string => $presenter->label($record->event_class)),
                Tables\Columns\TextColumn::make('actor')
                    ->label(__('Actor'))
                    ->state(fn (AuditEvent $record): ?string => $presenter->actorName($record))
                    ->placeholder(__('System')),
                Tables\Columns\TextColumn::make('description')
                    ->label(__('Description'))
                    ->state(fn (AuditEvent $record): string => $presenter->describe($record))
                    ->wrap(),
            ]);
    }
}
