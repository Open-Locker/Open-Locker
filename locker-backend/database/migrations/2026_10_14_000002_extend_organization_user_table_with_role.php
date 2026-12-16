<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-0067 decision 9: roles are stored per organization. The role comes from
 * UserAddedToOrganization; events from before this column read as `member`.
 *
 * The file name sorts directly after the organization_user table and before
 * the October membership backfill. That backfill replays the membership
 * projector, which writes this column. An upgrade from a release before the
 * October migrations must have the column first. Keep "extend" after
 * "create": PHP and the PostgreSQL collation both sort it after the table.
 *
 * Until 2026-12-16 this file had the name 2026_12_15_000001_..., which was
 * never released. A database that ran it under that name has the column, so
 * up() skips it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('organization_user', 'role')) {
            return;
        }

        Schema::table('organization_user', function (Blueprint $table): void {
            $table->string('role')->default('member');
            $table->index(['organization_id', 'role']);
        });
    }

    public function down(): void
    {
        Schema::table('organization_user', function (Blueprint $table): void {
            $table->dropIndex(['organization_id', 'role']);
            $table->dropColumn('role');
        });
    }
};
