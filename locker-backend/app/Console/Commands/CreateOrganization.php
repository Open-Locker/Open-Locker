<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\OrganizationRole;
use App\Models\Organization;
use App\Models\User;
use App\Services\OrganizationMembershipService;
use Filament\Facades\Filament;
use Illuminate\Console\Command;
use Illuminate\Routing\Route as PanelRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * ADR-0067: organizations are created by the platform operator, not in the
 * panel. Works only in multi-organization mode.
 */
class CreateOrganization extends Command
{
    /** @var string */
    protected $signature = 'organizations:create
        {name : Display name of the organization}
        {--slug= : URL slug; defaults to the slugged name}
        {--admin= : Email of an existing user who becomes the organization admin}';

    /** @var string */
    protected $description = 'Create an organization and name its admin (multi-organization mode only).';

    public function handle(OrganizationMembershipService $memberships): int
    {
        if (! config('organizations.multi_organization')) {
            $this->error('Multi-organization mode is off. Set MULTI_ORGANIZATION=true to create organizations.');

            return self::FAILURE;
        }

        $name = trim((string) $this->argument('name'));
        $slug = Str::slug((string) ($this->option('slug') ?: $name));
        $email = trim((string) $this->option('admin'));

        if ($name === '' || $slug === '') {
            $this->error('The organization needs a name and a slug.');

            return self::FAILURE;
        }

        if ($this->isUsedByAPanelPage($slug)) {
            $this->error(sprintf('The slug "%s" is the name of an admin panel page. Choose another slug.', $slug));

            return self::FAILURE;
        }

        if (Organization::query()->where('slug', $slug)->exists()) {
            $this->error(sprintf('The slug "%s" is already used.', $slug));

            return self::FAILURE;
        }

        $admin = $email === '' ? null : User::findByEmail($email);

        if ($admin === null) {
            $this->error('Give --admin with the email of an existing user.');

            return self::FAILURE;
        }

        $organization = DB::transaction(function () use ($name, $slug, $admin, $memberships): Organization {
            $organization = Organization::query()->create(['name' => $name, 'slug' => $slug]);
            $memberships->addMember($organization, $admin, null, OrganizationRole::Admin);

            return $organization;
        });

        $this->info(sprintf('Created organization "%s" (%s) with admin %s.', $organization->name, $organization->slug, $admin->email));

        return self::SUCCESS;
    }

    /**
     * The panel serves an organization at /admin/{slug}. A page such as
     * /admin/login matches first, so its first path segment cannot be a slug.
     */
    private function isUsedByAPanelPage(string $slug): bool
    {
        $pagePrefix = trim((Filament::getPanel('admin')?->getPath() ?? 'admin'), '/').'/'.$slug.'/';

        return collect(Route::getRoutes()->getRoutes())
            ->contains(fn (PanelRoute $route): bool => str_starts_with($route->uri().'/', $pagePrefix));
    }
}
