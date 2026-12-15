<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-0067 decision 9: roles are stored per organization. The role comes from
 * UserAddedToOrganization; events from before this column read as `member`.
 */
return new class extends Migration
{
    public function up(): void
    {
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
