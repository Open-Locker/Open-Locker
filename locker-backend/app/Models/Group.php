<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\GroupFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $organization_id
 */
class Group extends Model
{
    /** @use HasFactory<GroupFactory> */
    use HasFactory, HasUuids;

    protected $fillable = [
        'id',
        'organization_id',
        'name',
        'description',
        'created_by_user_id',
        'archived_at',
        'archived_by_user_id',
    ];

    protected $casts = [
        'archived_at' => 'datetime',
    ];

    public static function booted(): void
    {
        // Older code paths create groups without an owner; they belong to the
        // default organization, like locker banks.
        static::creating(function (self $group): void {
            if ($group->getAttribute('organization_id') === null) {
                $group->setAttribute('organization_id', Organization::query()
                    ->where('slug', Organization::DEFAULT_SLUG)
                    ->value('id'));
            }
        });
    }

    /**
     * @return BelongsTo<User, Group>
     */
    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * @return BelongsTo<User, Group>
     */
    public function archivedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'archived_by_user_id');
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    /**
     * @param  Builder<Group>  $query
     * @return Builder<Group>
     */
    public function scopeUnarchived(Builder $query): Builder
    {
        return $query->whereNull('archived_at');
    }

    /**
     * @return BelongsToMany<User, $this>
     */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'group_user')
            ->withPivot(['added_at', 'expires_at', 'revoked_at', 'added_by_user_id', 'removed_by_user_id'])
            ->withTimestamps();
    }

    /**
     * Members whose membership still counts: not revoked and not expired.
     * The mirror of {@see User::activeGroups()}.
     *
     * @return BelongsToMany<User, $this>
     */
    public function activeMembers(): BelongsToMany
    {
        return $this->members()
            ->wherePivotNull('revoked_at')
            ->where(function (Builder $query): void {
                $query->whereNull('group_user.expires_at')
                    ->orWhere('group_user.expires_at', '>', now());
            });
    }

    /**
     * @return HasMany<GroupCompartmentAccess, Group>
     */
    public function compartmentAccesses(): HasMany
    {
        return $this->hasMany(GroupCompartmentAccess::class);
    }
}
