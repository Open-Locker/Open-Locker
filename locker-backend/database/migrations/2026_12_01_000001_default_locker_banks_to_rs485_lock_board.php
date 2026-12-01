<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The locker client accepts only rs485_lock_board (ADR-0089). The adapter
     * type is a plain admin-edited column with no domain event, so the rows are
     * updated directly; the changed config_hash shows the bank as not yet applied.
     */
    public function up(): void
    {
        DB::table('locker_banks')
            ->where('adapter_type', 'waveshare_modbus')
            ->update(['adapter_type' => 'rs485_lock_board']);

        Schema::table('locker_banks', function (Blueprint $table) {
            $table->string('adapter_type')->default('rs485_lock_board')->change();
        });
    }

    public function down(): void
    {
        Schema::table('locker_banks', function (Blueprint $table) {
            $table->string('adapter_type')->default('waveshare_modbus')->change();
        });
    }
};
