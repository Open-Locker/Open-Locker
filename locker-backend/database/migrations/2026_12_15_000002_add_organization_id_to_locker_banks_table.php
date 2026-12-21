<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-0067 decision 5: a locker bank belongs to one organization. Existing
 * banks belong to the default organization, which owns all existing data.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('locker_banks', function (Blueprint $table): void {
            $table->foreignId('organization_id')->nullable()->constrained('organizations')->restrictOnDelete();
            $table->index('organization_id');
        });

        $defaultOrganizationId = DB::table('organizations')->where('slug', 'default')->value('id');

        DB::table('locker_banks')->whereNull('organization_id')->update(['organization_id' => $defaultOrganizationId]);

        Schema::table('locker_banks', function (Blueprint $table): void {
            $table->foreignId('organization_id')->nullable(false)->change();
        });
    }

    public function down(): void
    {
        Schema::table('locker_banks', function (Blueprint $table): void {
            $table->dropForeign(['organization_id']);
            $table->dropIndex(['organization_id']);
            $table->dropColumn('organization_id');
        });
    }
};
