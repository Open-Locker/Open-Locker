<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\OrganizationRole;
use App\Enums\Permission;
use App\Enums\Role;
use App\Models\Concerns\HasPermissions;
use App\Notifications\Auth\WebResetPasswordNotification;
use App\Notifications\Auth\WebVerifyEmailNotification;
use App\Services\OrganizationRoles;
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
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;

/**
 * @property CarbonImmutable|null $email_verified_at
 */
class User extends Authenticatable implements FilamentUser, HasDefaultTenant, HasName, HasTenants, MustVerifyEmail
{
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
     * A platform admin or the admin of any organization. A manager must
     * not act on such an account: it holds rights the manager does not have
     * (ADR-0022, ADR-0067).
     */
    public function isAdminAnywhere(): bool
    {
        return $this->isPlatformAdmin() || $this->administeredOrganizationIds() !== [];
    }

    public function isMemberOfOrganization(int $organizationId): bool
    {
        return $this->organizations()->whereKey($organizationId)->exists();
    }

    /**
     * Whether this user holds the admin role of that organization
     * (ADR-0067 decision 9). Platform admins are not included.
     */
    public function isAdminOfOrganization(int $organizationId): bool
    {
        return in_array($organizationId, $this->administeredOrganizationIds(), true);
    }

    /**
     * Whether this user holds the manager role of that organization (#491).
     */
    public function isManagerOfOrganization(int $organizationId): bool
    {
        return ($this->organizationRoles()[$organizationId] ?? null) === OrganizationRole::Manager->value;
    }

    /**
     * Whether the role of this user in that organization holds the permission.
     * Platform admins are not included.
     */
    public function hasPermissionIn(int $organizationId, Permission $permission): bool
    {
        return in_array($organizationId, $this->organizationIdsWithPermission($permission), true);
    }

    /**
     * The organizations where the role of this user holds the permission.
     *
     * @return list<int>
     */
    public function organizationIdsWithPermission(Permission $permission): array
    {
        return array_keys(array_filter(
            $this->organizationRoles(),
            static fn (string $role): bool => in_array($permission, OrganizationRole::tryFrom($role)?->permissions() ?? [], true),
        ));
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
        $roles = app(OrganizationRoles::class);

        return $this->relationLoaded('organizations')
            ? $roles->membershipRolesOf($this)
            : $this->cachedOrganizationRoles ??= $roles->membershipRolesOf($this);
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
     * Whether the user holds the installation-wide platform admin role
     * (ADR-0067 decision 9). For the admin of one organization, use
     * isAdminOfOrganization().
     */
    public function isPlatformAdmin(): bool
    {
        return $this->hasRole(Role::PlatformAdmin->value);
    }

    /**
     * Make the user a platform admin through the event-sourced role assignment flow.
     */
    public function makeAdmin(?int $actorUserId = null): void
    {
        app(UserAdministrationService::class)->grantAdmin($this, $actorUserId);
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

        // The same accounts as isAdminAnywhere(): platform admins and
        // organization admins.
        $roles = app(OrganizationRoles::class);
        $query
            ->whereNotIn('id', $roles->installationRoleHolders(Role::PlatformAdmin))
            ->whereNotIn('id', $roles->organizationAdmins());

        return $query;
    }

    /**
     * Whether the user may act on the target when the target is an admin
     * (isAdminAnywhere()). Only roles.manage acts on every admin account.
     * An organization admin may reduce the access of another admin in the
     * own organization: a revoke or a removal is not an account change. An
     * organization admin does not act on the own account in the panel; the
     * self-service profile covers it (ADR-0067 decision 20). A manager does
     * not act on an admin account at all (ADR-0022).
     *
     * @param  int|null  $reducesAccessIn  The organization where the action is a
     *                                     revoke, a group removal or a removal.
     */
    public function mayActOnAdminAccountOf(self $target, ?int $reducesAccessIn = null): bool
    {
        if (! $target->isAdminAnywhere() || $this->can(Permission::RolesManage->value)) {
            return true;
        }

        return $reducesAccessIn !== null
            && $this->isAdminOfOrganization($reducesAccessIn)
            && ! $this->is($target);
    }

    public static function adminRoleCount(): int
    {
        return app(OrganizationRoles::class)->installationAdminCount();
    }

    public static function hasOtherAdmin(int $excludedUserId): bool
    {
        return app(OrganizationRoles::class)->hasOtherInstallationAdmin($excludedUserId);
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
        // An organization admin or manager needs no installation role (ADR-0067 decision 9).
        return $this->hasPermission(Permission::PanelAccess)
            || $this->organizationIdsWithPermission(Permission::PanelAccess) !== [];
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
     * admins reach every organization. An organization admin or manager
     * reaches the organizations of that role. A plain membership gives no
     * panel rights, so it does not count.
     *
     * @return Collection<int, Organization>
     */
    private function accessibleOrganizations(): Collection
    {
        if ($this->isPlatformAdmin()) {
            return Organization::query()->orderBy('id')->get();
        }

        return Organization::query()
            ->whereIn('id', $this->organizationIdsWithPermission(Permission::PanelAccess))
            ->orderBy('id')
            ->get();
    }

    protected static function booted()
    {
        static::deleting(function (User $user) {
            if ($user->isPlatformAdmin() && ! self::hasOtherAdmin($user->id)) {
                return false;
            }
        });
    }
}
