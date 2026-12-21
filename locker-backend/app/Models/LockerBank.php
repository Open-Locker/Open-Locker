<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\LockerAdapterType;
use App\Enums\LockerFeedbackType;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

/**
 * @property-read string $id
 * @property int $organization_id
 * @property-read string $name
 * @property-read string|null $location_description
 * @property-read string|null $support_phone
 * @property LockerAdapterType $adapter_type
 * @property LockerFeedbackType $feedback_type
 * @property string|null $provisioning_token_hmac
 * @property string|null $provisioning_generation
 * @property-read CarbonImmutable|null $provisioning_token_issued_at
 * @property-read CarbonImmutable|null $provisioned_at
 * @property-read CarbonImmutable|null $last_heartbeat_at
 * @property-read int $heartbeat_interval_seconds
 * @property-read int $heartbeat_timeout_seconds
 * @property-read string $connection_status
 * @property-read CarbonImmutable|null $connection_status_changed_at
 * @property-read CarbonImmutable|null $last_compartment_state_change_at
 * @property-read Collection<int, Compartment> $compartments
 * @property-read int|null $compartments_count
 */
class LockerBank extends Model
{
    /** Highest zero-based channel address encodable on the RS485 wire (maps to byte 0xFF). */
    public const MAX_WIRE_CHANNEL_ADDRESS = 254;

    /** @use HasFactory<\Database\Factories\LockerBankFactory> */
    use HasFactory;

    use HasUuids;

    protected $fillable = [
        'organization_id',
        'name',
        'location_description',
        'support_phone',
        'adapter_type',
        'feedback_type',
        'provisioning_token_hmac',
        'provisioning_generation',
        'provisioning_token_issued_at',
        'provisioned_at',
        'last_heartbeat_at',
        'heartbeat_interval_seconds',
        'heartbeat_timeout_seconds',
        'connection_status',
        'connection_status_changed_at',
        'modbus_connected',
        'modbus_status_reported_at',
        'last_compartment_state_change_at',
        'last_config_sent_at',
        'last_config_sent_hash',
        'last_config_ack_at',
        'last_config_ack_hash',
    ];

    protected $casts = [
        'adapter_type' => LockerAdapterType::class,
        'feedback_type' => LockerFeedbackType::class,
        'provisioning_token_issued_at' => 'datetime',
        'provisioned_at' => 'datetime',
        'last_heartbeat_at' => 'datetime',
        'connection_status_changed_at' => 'datetime',
        'modbus_connected' => 'boolean',
        'modbus_status_reported_at' => 'datetime',
        'last_compartment_state_change_at' => 'datetime',
        'last_config_sent_at' => 'datetime',
        'last_config_ack_at' => 'datetime',
    ];

    /**
     * ADR-0067 decision 5: set when the bank is created and recorded on every
     * provisioning token. A bank never moves to another organization.
     *
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    protected static function booted(): void
    {
        // Single-organization installations and older code paths create banks
        // without an owner; they belong to the default organization.
        static::creating(function (LockerBank $lockerBank): void {
            if ($lockerBank->getAttribute('organization_id') === null) {
                $lockerBank->setAttribute('organization_id', Organization::query()
                    ->where('slug', Organization::DEFAULT_SLUG)
                    ->value('id'));
            }
        });
    }

    /**
     * @return HasMany<Compartment, $this>
     */
    public function compartments(): HasMany
    {
        return $this->hasMany(Compartment::class);
    }

    /**
     * @return HasManyThrough<CompartmentOpenRequest, Compartment, LockerBank>
     */
    public function openRequests(): HasManyThrough
    {
        return $this->hasManyThrough(
            CompartmentOpenRequest::class,
            Compartment::class,
            'locker_bank_id',
            'compartment_id',
            'id',
            'id'
        );
    }

    /**
     * Build the config payload that will be sent to the client.
     *
     * @return array{config_hash:string, heartbeat_interval_seconds:int, adapter_type:string, feedback_type:string, compartments:array<int, array{compartment_number:int, slaveId:int, address:int}>}
     */
    public function buildApplyConfigPayload(): array
    {
        $compartments = $this->compartments()
            ->orderBy('number')
            ->get(['number', 'slave_id', 'address'])
            ->map(static function (Compartment $compartment): array {
                return [
                    'compartment_number' => (int) $compartment->number,
                    'slaveId' => (int) $compartment->slave_id,
                    'address' => (int) $compartment->address,
                ];
            })
            ->all();

        $canonicalConfig = [
            'adapter_type' => $this->adapter_type->value,
            'feedback_type' => $this->feedback_type->value,
            'compartments' => $compartments,
        ];
        $json = json_encode($canonicalConfig, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $hash = hash('sha256', $json);

        return [
            'config_hash' => $hash,
            'heartbeat_interval_seconds' => (int) $this->heartbeat_interval_seconds,
            ...$canonicalConfig,
        ];
    }

    public function currentConfigHash(): string
    {
        return $this->buildApplyConfigPayload()['config_hash'];
    }

    public function isConfigDirty(): bool
    {
        $ackHash = (string) ($this->last_config_ack_hash ?? '');
        if ($ackHash === '') {
            return true;
        }

        return ! hash_equals($ackHash, $this->currentConfigHash());
    }
}
