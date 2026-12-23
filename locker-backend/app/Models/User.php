<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\OrganizationRole;
use App\Enums\Permission;
use App\Enums\Role;
use App\Models\Concerns\HasPermissions;
use App\Notifications\Auth\WebResetPasswordNotification;
use App\Notifications\Auth\WebVerifyEmailNotification;
use App\Services\UserAdministrationService;
use App\Support\CaseInsensitiveUserProvider;
use Carbon\CarbonImmutable;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasDefaultTenant;
use Filament\Models\Contracts\HasName;
use Filament\Models\Contracts\HasTenants;
use Filament\Panel;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;

/**
 * @property CarbonImmutable|null $email_verified_at
 */
class User extends Authenticatable implements FilamentUser, HasDefaultTenant, HasName, HasTenants, MustVerifyEmail
{
    /**
     * The installation roles that hold rights. An old stored `user` row
     * holds none, so it does not count.
     */
    private const INSTALLATION_ROLES = [Role::Manager, Role::Admin];

    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasPermissions, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'first_name',
        'last_name',
        'email',
        'password',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    /**
     * Emails are stored lowercase so sign-in and lookups ignore casing (#371);
     * {@see CaseInsensitiveUserProvider} lowercases the credential side.
     *
     * @return Attribute<string, string>
     */
    protected function email(): Attribute
    {
        return Attribute::make(set: fn (string $value): string => Str::lower($value));
    }

    /**
     * Look up a user by email regardless of how the address is cased (#371).
     */
    public static function findByEmail(string $email): ?self
    {
        return self::query()->where('email', Str::lower($email))->first();
    }

    /**
     * Get event-sourced role assignments for this user.
     *
     * @return HasMany<UserRole, User>
     */
    public function userRoles(): HasMany
    {
        return $this->hasMany(UserRole::class);
    }

    /**
     * Organizations this user belongs to (inverse of Organization::members).
     *
     * @return BelongsToMany<Organization, $this>
     */
    public function organizations(): BelongsToMany
    {
        return $this->belongsToMany(Organization::class, 'organization_user')
            ->withPivot(['added_by_user_id', 'joined_at', 'role']);
    }

    /**
     * Whether this user holds the admin role of that organization
     * (ADR-0067 decision 9). Installation admins are not included.
     */
    /**
     * An installation admin or the admin of any organization. A manager must
     * not act on such an account: it holds rights the manager does not have
     * (ADR-0022, ADR-0067).
     */
    public function isAdminAnywhere(): bool
    {
        return $this->isAdmin() || $this->administeredOrganizationIds() !== [];
    }

    public function isMemberOfOrganization(int $organizationId): bool
    {
        return $this->organizations()->whereKey($organizationId)->exists();
    }

    public function isAdminOfOrganization(int $organizationId): bool
    {
        return in_array($organizationId, $this->administeredOrganizationIds(), true);
    }

    /**
     * @return list<int>
     */
    public function administeredOrganizationIds(): array
    {
        return array_keys(array_filter(
            $this->organizationRoles(),
            static fn (string $role): bool => $role === OrganizationRole::Admin->value,
        ));
    }

    /**
     * Whether an organization of this user has no other admin
     * (ADR-0067 decision 13).
     */
    public function isLastAdminOfAnOrganization(): bool
    {
        $administered = $this->administeredOrganizationIds();

        if ($administered === []) {
            return false;
        }

        $withOtherAdmin = DB::table('organization_user')
            ->whereIn('organization_id', $administered)
            ->where('role', OrganizationRole::Admin->value)
            ->where('user_id', '!=', $this->getKey())
            ->distinct()
            ->count('organization_id');

        return $withOtherAdmin < count($administered);
    }

    /**
     * The organizations this user is a member of.
     *
     * @return list<int>
     */
    public function organizationIds(): array
    {
        return array_keys($this->organizationRoles());
    }

    /**
     * The role of each membership, by organization id. Admin panel tables
     * check every row, so this reads the loaded `organizations` relation, or
     * else one query per user instance. Call flushPermissionCache() after a
     * membership of this user changes in the same request.
     *
     * @return array<int, string>
     */
    private function organizationRoles(): array
    {
        if ($this->relationLoaded('organizations')) {
            return $this->organizations
                ->mapWithKeys(static fn (Organization $organization): array => [(int) $organization->getKey() => (string) $organization->getRelationValue('pivot')?->getAttribute('role')])
                ->all();
        }

        return $this->cachedOrganizationRoles ??= DB::table('organization_user')
            ->where('user_id', $this->getKey())
            ->pluck('role', 'organization_id')
            ->mapWithKeys(static fn (mixed $role, mixed $organizationId): array => [(int) $organizationId => (string) $role])
            ->all();
    }

    /**
     * Get all compartment access entries for this user.
     *
     * @return HasMany<CompartmentAccess, User>
     */
    public function compartmentAccesses(): HasMany
    {
        return $this->hasMany(CompartmentAccess::class);
    }

    /**
     * Get active compartment access entries for this user.
     *
     * @return HasMany<CompartmentAccess, User>
     */
    public function activeCompartmentAccesses(): HasMany
    {
        return $this->compartmentAccesses()
            ->whereNull('revoked_at')
            ->where(function (Builder $query): void {
                $query->whereNull('expires_at')
                    ->orWhere('expires_at', '>', now());
            });
    }

    /**
     * Groups this user belongs to (inverse of Group::members).
     *
     * @return BelongsToMany<Group, $this>
     */
    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(Group::class, 'group_user')
            ->withPivot(['added_at', 'expires_at', 'revoked_at', 'added_by_user_id', 'removed_by_user_id'])
            ->withTimestamps();
    }

    /**
     * Active group memberships: not revoked and not expired.
     *
     * @return BelongsToMany<Group, $this>
     */
    public function activeGroups(): BelongsToMany
    {
        return $this->groups()
            ->wherePivotNull('revoked_at')
            ->where(function (Builder $query): void {
                $query->whereNull('group_user.expires_at')
                    ->orWhere('group_user.expires_at', '>', now());
            });
    }

    /**
     * @return HasMany<UserTermsAcceptance, User>
     */
    public function termsAcceptances(): HasMany
    {
        return $this->hasMany(UserTermsAcceptance::class);
    }

    /**
     * @return HasOne<UserTermsAcceptance, User>
     */
    public function latestTermsAcceptance(): HasOne
    {
        return $this->hasOne(UserTermsAcceptance::class)->latestOfMany('accepted_at');
    }

    public function currentTermsVersion(): ?int
    {
        return TermsDocument::currentActiveVersionNumber();
    }

    public function latestAcceptedTermsVersion(): ?int
    {
        return $this->termsAcceptances()
            ->with('acceptedVersion')
            ->latest('accepted_at')
            ->first()?->acceptedVersion?->version;
    }

    public function hasAcceptedCurrentTerms(): bool
    {
        $currentVersion = $this->currentTermsVersion();
        if ($currentVersion === null) {
            return true;
        }

        $acceptedVersion = $this->latestAcceptedTermsVersion();

        return $acceptedVersion !== null
            && $currentVersion === $acceptedVersion;
    }

    public function fullName(): string
    {
        return trim($this->first_name.' '.($this->last_name ?? ''));
    }

    public function getFilamentName(): string
    {
        return $this->fullName();
    }

    /**
     * Check if the user is an admin
     */
    public function isAdmin(): bool
    {
        return $this->hasRole(Role::Admin->value);
    }

    /**
     * Make user an admin through the event-sourced role assignment flow.
     */
    public function makeAdmin(?int $actorUserId = null): void
    {
        app(UserAdministrationService::class)->grantAdmin($this, $actorUserId);
    }

    /**
     * Remove admin privileges from user through the event-sourced role flow.
     */
    public function removeAdmin(?int $actorUserId = null): void
    {
        app(UserAdministrationService::class)->revokeAdmin($this, $actorUserId);
    }

    /**
     * Restrict a user query to those the actor is allowed to administer.
     *
     * ADR-0022: a manager may list and view admin accounts but may not mutate
     * them, which includes granting them compartment access directly or through
     * a group. Pickers use this so the panel stops offering what the services
     * would refuse.
     *
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    public function scopeManageableBy(Builder $query, ?self $actor): Builder
    {
        if ($actor?->can(Permission::RolesManage->value)) {
            return $query;
        }

        $actorHasInstallationRole = $actor?->hasInstallationRole() ?? false;

        $manageable = function (Builder $query) use ($actorHasInstallationRole): void {
            // The same accounts as isAdminAnywhere(): installation admins and
            // organization admins.
            $query
                ->whereNotIn('id', UserRole::query()->where('role', Role::Admin->value)->select('user_id'))
                ->whereNotIn('id', DB::table('organization_user')->where('role', OrganizationRole::Admin->value)->select('user_id'));

            // The query form of mayActOnInstallationRolesOf().
            if (! $actorHasInstallationRole) {
                $query->whereNotIn('id', UserRole::query()->whereIn('role', array_map(static fn (Role $role): string => $role->value, self::INSTALLATION_ROLES))->select('user_id'));
            }
        };

        // The query form of mayActOnAdminAccountOf(): an organization admin
        // acts on the own account.
        if ($actor !== null && ! $actorHasInstallationRole) {
            return $query->where(fn (Builder $query): Builder => $query->whereKey($actor->id)->orWhere($manageable));
        }

        return $query->where($manageable);
    }

    /**
     * Whether the user holds an installation role (manager or admin). Such a
     * role is valid in every organization, so a user whose rights come only
     * from an organization role must not act on this account.
     */
    public function hasInstallationRole(): bool
    {
        foreach ($this->roleNames() as $roleName) {
            if (in_array(Role::tryFrom($roleName), self::INSTALLATION_ROLES, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * ADR-0067 decision 20: a user without an installation role does not act
     * on the account, grants or groups of a user who has one. The query form
     * of this rule is in scopeManageableBy().
     */
    public function mayActOnInstallationRolesOf(self $target): bool
    {
        return $this->hasInstallationRole() || ! $target->hasInstallationRole();
    }

    /**
     * Whether the user may act on the target when the target is an admin
     * (isAdminAnywhere()). Only roles.manage acts on every admin account.
     * An organization admin acts on the own account (ADR-0067 decision 20),
     * and may reduce the access of any admin in the own organization: a
     * revoke or a removal is not an account change. A manager does not act
     * on an admin account at all (ADR-0022).
     *
     * @param  bool  $reducesAccess  The action is a revoke or a group removal.
     */
    public function mayActOnAdminAccountOf(self $target, bool $reducesAccess = false): bool
    {
        if (! $target->isAdminAnywhere() || $this->can(Permission::RolesManage->value)) {
            return true;
        }

        if ($this->hasInstallationRole()) {
            return false;
        }

        return $reducesAccess || $this->is($target);
    }

    public static function adminRoleCount(): int
    {
        return UserRole::query()
            ->where('role', Role::Admin->value)
            ->count();
    }

    public static function hasOtherAdmin(int $excludedUserId): bool
    {
        return UserRole::query()
            ->where('role', Role::Admin->value)
            ->where('user_id', '!=', $excludedUserId)
            ->exists();
    }

    /**
     * Send a password reset notification with a public web link.
     *
     * @param  mixed  $token
     */
    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new WebResetPasswordNotification((string) $token, $this->email));
    }

    public function sendEmailVerificationNotification(): void
    {
        $this->notify(new WebVerifyEmailNotification);
    }

    public function sendAdminPasswordResetLink(): string
    {
        return Password::sendResetLink([
            'email' => $this->email,
        ]);
    }

    public function sendAdminVerificationEmail(): bool
    {
        if ($this->hasVerifiedEmail()) {
            return false;
        }

        $this->sendEmailVerificationNotification();

        return true;
    }

    public function canAccessPanel(Panel $panel): bool
    {
        // An organization admin needs no installation role (ADR-0067 decision 9).
        return $this->can(Permission::PanelAccess->value)
            || $this->administeredOrganizationIds() !== [];
    }

    /**
     * Organizations in the admin panel switcher (ADR-0067 decision 16).
     *
     * @return Collection<int, Organization>
     */
    public function getTenants(Panel $panel): Collection
    {
        return $this->accessibleOrganizations();
    }

    public function canAccessTenant(Model $tenant): bool
    {
        return $tenant instanceof Organization
            && $this->accessibleOrganizations()->contains('id', $tenant->getKey());
    }

    public function getDefaultTenant(Panel $panel): ?Model
    {
        $tenants = $this->accessibleOrganizations();

        return $tenants->firstWhere('slug', Organization::DEFAULT_SLUG) ?? $tenants->first();
    }

    /**
     * Organizations where the user may work in the admin panel. Installation
     * admins reach every organization. Other installation roles keep the
     * default organization, as before tenancy. An organization admin reaches
     * the administered organizations. A plain membership gives no panel
     * rights, so it does not count.
     *
     * @return Collection<int, Organization>
     */
    private function accessibleOrganizations(): Collection
    {
        if ($this->isAdmin()) {
            return Organization::query()->orderBy('id')->get();
        }

        return Organization::query()
            ->where(function (Builder $query): void {
                $query->whereIn('id', $this->administeredOrganizationIds());

                if ($this->hasPermission(Permission::PanelAccess)) {
                    $query->orWhere('slug', Organization::DEFAULT_SLUG);
                }
            })
            ->orderBy('id')
            ->get();
    }

    protected static function booted()
    {
        static::deleting(function (User $user) {
            if ($user->isAdmin() && ! self::hasOtherAdmin($user->id)) {
                return false;
            }
        });
    }
}
