<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GroupCompartmentAccess extends Model
{
    /** @use HasFactory<\Database\Factories\GroupCompartmentAccessFactory> */
    use HasFactory;

    protected $fillable = [
        'organization_id',
        'group_id',
        'compartment_id',
        'granted_by_user_id',
        'revoked_by_user_id',
        'granted_at',
        'expires_at',
        'revoked_at',
        'notes',
    ];

    protected $casts = [
        'granted_at' => 'datetime',
        'expires_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    public static function booted(): void
    {
        // ADR-0067 decision 3: a grant belongs to the organization of its
        // compartment. The composite foreign keys refuse any other value.
        static::creating(function (self $grant): void {
            if ($grant->getAttribute('organization_id') === null) {
                $grant->setAttribute('organization_id', Compartment::query()
                    ->whereKey($grant->getAttribute('compartment_id'))
                    ->value('organization_id'));
            }
        });
    }

    /**
     * @return BelongsTo<Group, GroupCompartmentAccess>
     */
    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    /**
     * @return BelongsTo<Compartment, GroupCompartmentAccess>
     */
    public function compartment(): BelongsTo
    {
        return $this->belongsTo(Compartment::class);
    }

    /**
     * @param  Builder<GroupCompartmentAccess>  $query
     * @return Builder<GroupCompartmentAccess>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query
            ->whereNull('revoked_at')
            ->where(function (Builder $builder): void {
                $builder->whereNull('expires_at')
                    ->orWhere('expires_at', '>', now());
            });
    }
}
