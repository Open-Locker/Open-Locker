<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Exceptions\OrganizationMismatchException;
use App\Models\Compartment;
use App\Models\Group;
use App\Models\User;
use Closure;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Text;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Shared option builders for admin-panel assignment pickers, so compartment,
 * user, and group selects stay consistently sorted and labelled across the
 * Filament relation managers (see issue #117).
 *
 * Each method takes a pre-filtered query — the caller is responsible for
 * excluding already-assigned records via `whereDoesntHave`/`whereNotIn`.
 */
final class AccessPickerOptions
{
    /**
     * Shared assignment picker: a required, multiple, searchable select whose
     * options come from one of the builders below. Used by every access/member
     * grant form so the pickers stay consistent (see issue #127).
     *
     * @param  Closure(): array<int|string, string>  $options
     */
    public static function select(string $name, string $label, Closure $options): Select
    {
        return Select::make($name)
            ->label($label)
            ->required()
            ->multiple()
            ->searchable()
            ->options($options);
    }

    /**
     * Complete grant/assignment form: the shared picker plus the common
     * `expires_at` (and optionally `notes`) fields, so every grant modal
     * stays field-for-field identical (see issue #127).
     *
     * An optional `$warning` receives the selected ids and returns a message
     * shown below the picker before the grant is confirmed.
     *
     * @param  Closure(): array<int|string, string>  $options
     * @param  (Closure(list<string>): ?string)|null  $warning
     * @return array<int, Field>
     */
    public static function grantForm(string $name, string $label, Closure $options, bool $withNotes = true, ?Closure $warning = null): array
    {
        $select = self::select($name, $label, $options);

        if ($warning !== null) {
            $select->live()->belowContent(function (?array $state) use ($warning): ?Text {
                $message = $warning(array_values(array_map('strval', $state ?? [])));

                return $message === null
                    ? null
                    : Text::make($message)->color('warning');
            });
        }

        $fields = [
            $select,
            DateTimePicker::make('expires_at')
                ->label(__('Expires at'))
                ->seconds(false),
        ];

        if ($withNotes) {
            $fields[] = Textarea::make('notes')
                ->label(__('Notes'))
                ->rows(3)
                ->maxLength(2000);
        }

        return $fields;
    }

    /**
     * Grant each picked record. The picker offers only records of the right
     * organization, but a membership can end between the form check and the
     * grant. The service then refuses that record (#489). The other records
     * are still granted, and a danger notification names the refused ones.
     *
     * @template TRecord of Compartment|Group|User
     *
     * @param  iterable<TRecord>  $records
     * @param  Closure(TRecord): void  $grant
     */
    public static function grantEach(iterable $records, Closure $grant): void
    {
        $refused = [];
        $reason = null;

        foreach ($records as $record) {
            try {
                $grant($record);
            } catch (OrganizationMismatchException $exception) {
                $refused[] = self::label($record);
                $reason ??= $exception->getMessage();
            }
        }

        if ($refused === []) {
            return;
        }

        Notification::make()
            ->title(__('Access not granted'))
            ->body(__('Not granted: :records. :reason', [
                'records' => implode('; ', $refused),
                'reason' => __((string) $reason),
            ]))
            ->danger()
            ->send();
    }

    /**
     * The label of a record as the pickers show it.
     */
    private static function label(Compartment|Group|User $record): string
    {
        return match (true) {
            $record instanceof Compartment => sprintf('%s / #%d', $record->loadMissing('lockerBank')->lockerBank->name ?? __('Unknown'), (int) $record->number),
            $record instanceof User => sprintf('%s (%s)', $record->fullName(), $record->email),
            $record instanceof Group => $record->name,
        };
    }

    /**
     * Parse the optional `expires_at` value submitted by a grant form.
     *
     * @param  array<string, mixed>  $data
     */
    public static function parseExpiresAt(array $data): ?Carbon
    {
        $value = $data['expires_at'] ?? null;

        return filled($value) ? Carbon::parse($value) : null;
    }

    /**
     * Warning before granting a group access to compartments that another
     * group already has (#379). Several groups per compartment stay allowed,
     * so this only informs the manager.
     *
     * @param  list<string>  $compartmentIds
     */
    public static function otherGroupsWarning(array $compartmentIds): ?string
    {
        // The ids come from the form, so read only compartments of the tenant.
        $assigned = TenantScope::apply(Compartment::query())
            ->whereIn('id', $compartmentIds)
            ->whereHas('activeGroupAccesses')
            ->with(['lockerBank', 'activeGroupAccesses.group'])
            ->orderBy('number')
            ->get();

        if ($assigned->isEmpty()) {
            return null;
        }

        return __('Already assigned to another group: :compartments. The new group gets access in addition.', [
            'compartments' => $assigned
                ->map(fn (Compartment $compartment): string => sprintf(
                    '%s / #%d (%s)',
                    $compartment->lockerBank->name ?? __('Unknown'),
                    (int) $compartment->number,
                    $compartment->activeGroupAccesses->pluck('group.name')->join(', '),
                ))
                ->join('; '),
        ]);
    }

    /**
     * Compartments sorted by locker bank name, then compartment number,
     * labelled "{locker bank name} / #{compartment number}".
     *
     * @param  Builder<Compartment>  $query
     * @return array<string, string>
     */
    public static function compartments(Builder $query): array
    {
        return $query
            ->with('lockerBank')
            ->join('locker_banks', 'locker_banks.id', '=', 'compartments.locker_bank_id')
            ->orderBy('locker_banks.name')
            ->orderBy('compartments.number')
            ->select('compartments.*')
            ->get()
            ->mapWithKeys(fn (Compartment $compartment): array => [
                (string) $compartment->id => sprintf(
                    '%s / #%d',
                    $compartment->lockerBank->name ?? __('Unknown'),
                    (int) $compartment->number
                ),
            ])
            ->all();
    }

    /**
     * Users sorted by name, labelled "{full name} ({email})".
     *
     * @param  Builder<User>  $query
     * @return array<int|string, string>
     */
    public static function users(Builder $query): array
    {
        return $query
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get()
            ->mapWithKeys(fn (User $user): array => [
                (string) $user->id => sprintf('%s (%s)', $user->fullName(), $user->email),
            ])
            ->all();
    }

    /**
     * Groups sorted by name, labelled by name.
     *
     * @param  Builder<Group>  $query
     * @return array<string, string>
     */
    public static function groups(Builder $query): array
    {
        return $query
            ->orderBy('name')
            ->get()
            ->mapWithKeys(fn (Group $group): array => [
                (string) $group->id => (string) $group->name,
            ])
            ->all();
    }
}
