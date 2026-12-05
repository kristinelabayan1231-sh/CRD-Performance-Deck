<?php

use App\Models\PancakeOrder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The order's items at their price (qty × price), what Shecom counts as the sale: the fallback before Shecom's amount
 * is synced. Pancake's total adds the shipping fee, and a GCash-prepaid order discounted to 0 can still come with the
 * full total, so total + discount counted it twice (order 1402512: 8,000 shown as 16,000).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pancake_orders', function (Blueprint $table) {
            $table->decimal('items_total', 12, 2)->nullable()->after('total_discount');
        });

        DB::table('pancake_orders')->whereNotNull('items')->select(['id', 'items'])
            ->chunkById(1000, function ($orders) {
                $orders->groupBy(fn (object $order) => (string) PancakeOrder::itemsTotalOf(json_decode((string) $order->items, true) ?: []))
                    ->except([''])
                    ->each(fn ($group, string $total) => DB::table('pancake_orders')
                        ->whereIn('id', $group->pluck('id'))->update(['items_total' => (float) $total]));
            });
    }

    public function down(): void
    {
        Schema::table('pancake_orders', function (Blueprint $table) {
            $table->dropColumn('items_total');
        });
    }
};
