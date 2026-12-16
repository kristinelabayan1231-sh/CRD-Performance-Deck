<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Built without locking the tables on Postgres, so syncs keep writing while they are made.
     */
    public $withinTransaction = false;

    /** The big tables the Customer Database is worked out from. */
    private const TABLES = ['pancake_orders', 'logistics_orders', 'delivered_orders', 'leads', 'customer_histories'];

    /**
     * Indexes on updated_at, so customers:warm-cache can tell in a few milliseconds whether anything it reads changed
     * (max(updated_at)) instead of reading every order again. The dashboard's reload check reads the same values.
     */
    public function up(): void
    {
        foreach (self::TABLES as $table) {
            if (DB::getDriverName() === 'pgsql') {
                DB::statement("CREATE INDEX CONCURRENTLY IF NOT EXISTS {$table}_updated_at_index ON {$table} (updated_at)");
            } else {
                Schema::table($table, fn ($blueprint) => $blueprint->index('updated_at'));
            }
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            if (DB::getDriverName() === 'pgsql') {
                DB::statement("DROP INDEX CONCURRENTLY IF EXISTS {$table}_updated_at_index");
            } else {
                Schema::table($table, fn ($blueprint) => $blueprint->dropIndex(['updated_at']));
            }
        }
    }
};
