<?php

declare(strict_types=1);

namespace App\Reactors;

use App\Enums\Permission;
use App\Models\Compartment;
use App\Models\User;
use App\Notifications\CompartmentHelpRequestedNotification;
use App\Services\OrganizationRoles;
use App\StorableEvents\CompartmentHelpRequested;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Spatie\EventSourcing\EventHandlers\Reactors\Reactor;

/**
 * Passes a user's help request to the operators the same way a jammed door
 * reaches them (CompartmentOpenDeviationAlertReactor): a live toast in the
 * panel plus an email they can reply to.
 */
class CompartmentHelpRequestAlertReactor extends Reactor implements ShouldQueue
{
    public string $queue = 'events';

    public function __construct(private readonly OrganizationRoles $organizationRoles) {}

    public function onCompartmentHelpRequested(CompartmentHelpRequested $event): void
    {
        $compartment = Compartment::with('lockerBank')->find($event->compartmentUuid);

        $recipients = $this->recipients($compartment);
        if ($recipients->isEmpty()) {
            Log::warning('Help requested but no operator holds compartment.open.', [
                'helpRequestUuid' => $event->helpRequestUuid,
                'compartmentUuid' => $event->compartmentUuid,
                'organizationId' => $compartment?->organization_id,
            ]);

            return;
        }

        $user = User::query()->find($event->actorUserId);

        $compartmentNumber = (int) ($compartment->number ?? 0);
        $lockerBankName = $compartment?->lockerBank->name ?? $event->compartmentUuid;
        $userName = $user?->fullName() ?? "User #{$event->actorUserId}";

        $toastBody = __(':user needs help with compartment :number on :bank: ":message"', [
            'user' => $userName,
            'number' => $compartmentNumber,
            'bank' => $lockerBankName,
            'message' => $event->message,
        ]);
        if ($event->callbackPhone !== null) {
            $toastBody .= ' '.__('Phone for a call back: :phone', ['phone' => $event->callbackPhone]);
        }

        FilamentNotification::make()
            ->warning()
            ->icon('heroicon-o-lifebuoy')
            ->title(__('Help requested'))
            ->body($toastBody)
            ->broadcast($recipients);

        Notification::send($recipients, new CompartmentHelpRequestedNotification(
            userName: $userName,
            userEmail: $user?->email,
            lockerBankName: $lockerBankName,
            compartmentNumber: $compartmentNumber,
            message: $event->message,
            callbackPhone: $event->callbackPhone,
        ));
    }

    /**
     * The same operators CompartmentOpenDeviationAlertReactor alerts. The
     * alert holds personal data, so nobody outside the organization of the
     * compartment gets it, and nobody at all when the compartment is gone.
     *
     * @return Collection<int, User>
     */
    private function recipients(?Compartment $compartment): Collection
    {
        $operatorIds = $compartment === null
            ? []
            : $this->organizationRoles->userIdsWithPermissionIn($compartment->organization_id, Permission::CompartmentOpen);

        return User::query()->whereIn('id', $operatorIds)->get();
    }
}
