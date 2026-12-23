<?php

declare(strict_types=1);

namespace App\Reactors;

use App\Enums\CompartmentOpenDeviation;
use App\Enums\Permission;
use App\Models\LockerBank;
use App\Models\User;
use App\Notifications\Security\CompartmentOpenDeviationNotification;
use App\Services\OrganizationRoles;
use App\StorableEvents\CompartmentDoorAlreadyOpen;
use App\StorableEvents\CompartmentOpenNotDetected;
use App\StorableEvents\CompartmentUncommandedOpenDetected;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Spatie\EventSourcing\EventHandlers\Reactors\Reactor;

/**
 * Alerts operators about every way a compartment can misbehave.
 *
 * All deviations are treated alike: a live danger toast in the panel plus an
 * email. A jam is a maintenance problem and an uncommanded open is a security
 * problem, but both mean someone has to go and look at that locker, so neither
 * is made quieter than the other.
 *
 * The toast is broadcast over Reverb rather than stored, so it reaches whoever is
 * on the panel now; the durable record is the audit log.
 */
class CompartmentOpenDeviationAlertReactor extends Reactor implements ShouldQueue
{
    public string $queue = 'events';

    public function __construct(private readonly OrganizationRoles $organizationRoles) {}

    public function onCompartmentOpenNotDetected(CompartmentOpenNotDetected $event): void
    {
        $this->alert(
            CompartmentOpenDeviation::DoorJammed,
            $event->lockerBankUuid,
            $event->compartmentNumber,
        );
    }

    public function onCompartmentDoorAlreadyOpen(CompartmentDoorAlreadyOpen $event): void
    {
        $this->alert(
            CompartmentOpenDeviation::AlreadyOpen,
            $event->lockerBankUuid,
            $event->compartmentNumber,
        );
    }

    public function onCompartmentUncommandedOpenDetected(CompartmentUncommandedOpenDetected $event): void
    {
        $this->alert(
            CompartmentOpenDeviation::UncommandedOpen,
            $event->lockerBankUuid,
            $event->compartmentNumber,
            $event->millisecondsSinceLastRelayFire,
        );
    }

    private function alert(
        CompartmentOpenDeviation $deviation,
        string $lockerBankUuid,
        int $compartmentNumber,
        ?int $millisecondsSinceLastRelayFire = null,
    ): void {
        $lockerBank = LockerBank::query()->find($lockerBankUuid);
        $recipients = $this->recipients($lockerBank);

        if ($recipients->isEmpty()) {
            Log::warning('Compartment deviation detected but no operator holds compartment.open.', [
                'deviation' => $deviation->value,
                'lockerBankUuid' => $lockerBankUuid,
                'compartmentNumber' => $compartmentNumber,
                'organizationId' => $lockerBank?->organization_id,
            ]);

            return;
        }

        $lockerBankName = $lockerBank->name ?? $lockerBankUuid;

        FilamentNotification::make()
            ->danger()
            ->icon('heroicon-o-exclamation-triangle')
            ->title($deviation->subject())
            ->body($deviation->body($lockerBankName, $compartmentNumber))
            ->broadcast($recipients);

        Notification::send($recipients, new CompartmentOpenDeviationNotification(
            deviation: $deviation,
            lockerBankName: $lockerBankName,
            compartmentNumber: $compartmentNumber,
            millisecondsSinceLastRelayFire: $millisecondsSinceLastRelayFire,
        ));
    }

    /**
     * The operators of the organization that owns the bank. Access holders get
     * no alert: a misbehaving locker is an operator concern, not something to
     * mail everyone who holds access. Without the bank the owner is unknown,
     * so nobody gets the alert.
     *
     * @return Collection<int, User>
     */
    private function recipients(?LockerBank $lockerBank): Collection
    {
        $operatorIds = $lockerBank === null
            ? []
            : $this->organizationRoles->userIdsWithPermissionIn($lockerBank->organization_id, Permission::CompartmentOpen);

        return User::query()->whereIn('id', $operatorIds)->get();
    }
}
