<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-0067 decisions 3 and 7: a compartment belongs to the organization of its
 * locker bank. The composite foreign key makes the database refuse a
 * compartment whose organization differs from the one of its bank.
 */
return new class extends Migration
{
    public function up(): void
    {
        // A composite foreign key needs a unique key on the referenced columns.
        Schema::table('locker_banks', function (Blueprint $table): void {
            $table->unique(['id', 'organization_id'], 'locker_banks_id_organization_unique');
        });

        Schema::table('compartments', function (Blueprint $table): void {
            $table->foreignId('organization_id')->nullable()->constrained('organizations')->restrictOnDelete();
            $table->index('organization_id');
        });

        DB::table('compartments')->update([
            'organization_id' => DB::table('locker_banks')
                ->select('organization_id')
                ->whereColumn('locker_banks.id', 'compartments.locker_bank_id'),
        ]);

        Schema::table('compartments', function (Blueprint $table): void {
            $table->foreignId('organization_id')->nullable(false)->change();
            $table->foreign(['locker_bank_id', 'organization_id'], 'compartments_bank_organization_foreign')
                ->references(['id', 'organization_id'])
                ->on('locker_banks')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('compartments', function (Blueprint $table): void {
            $table->dropForeign('compartments_bank_organization_foreign');
            $table->dropForeign(['organization_id']);
            $table->dropIndex(['organization_id']);
            $table->dropColumn('organization_id');
        });

        Schema::table('locker_banks', function (Blueprint $table): void {
            $table->dropUnique('locker_banks_id_organization_unique');
        });
    }
};
