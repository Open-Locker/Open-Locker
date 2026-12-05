<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement("
            CREATE INDEX CONCURRENTLY IF NOT EXISTS stored_events_event_class_command_id_idx
            ON stored_events (event_class, (event_properties->>'commandId'))
            WHERE (event_properties->>'commandId') IS NOT NULL
        ");

        DB::statement("
            CREATE INDEX CONCURRENTLY IF NOT EXISTS stored_events_event_class_transaction_id_idx
            ON stored_events (event_class, (event_properties->>'transactionId'))
            WHERE (event_properties->>'transactionId') IS NOT NULL
        ");
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS stored_events_event_class_command_id_idx');
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS stored_events_event_class_transaction_id_idx');
    }
};
