<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Product details now live in purchase_items. Before dropping the old
     * single-item copies, make sure every order still has at least one line.
     */
    public function up(): void
    {
        $ordersWithoutItems = DB::table('purchases as p')
            ->whereNotExists(function ($query) {
                $query->selectRaw('1')
                    ->from('purchase_items as pi')
                    ->whereColumn('pi.purchase_id', 'p.id');
            })
            ->count();

        if ($ordersWithoutItems > 0) {
            throw new RuntimeException(
                "Purchase column cleanup stopped: {$ordersWithoutItems} purchase order(s) have no purchase_items rows. "
                    . 'Restore or add their item lines before running this migration.'
            );
        }

        // Remove the old foreign key before removing its column.
        Schema::table('purchases', function (Blueprint $table) {
            $table->dropForeign(['inventory_item_id']);
        });

        Schema::table('purchases', function (Blueprint $table) {
            $table->dropColumn([
                'inventory_item_id',
                'item_name',
                'quantity',
                'unit',
                'unit_price',
                'stock_added_quantity',
            ]);
        });
    }

    /**
     * Restore the legacy columns if this migration is rolled back.
     * A single-item order can be copied back exactly. Multi-item orders keep
     * these legacy fields NULL because the old columns cannot represent them.
     */
    public function down(): void
    {
        Schema::table('purchases', function (Blueprint $table) {
            $table->foreignId('inventory_item_id')
                ->nullable()
                ->after('supplier_id')
                ->constrained('inventory_items')
                ->nullOnDelete();

            $table->string('item_name')->nullable()->after('inventory_item_id');
            $table->decimal('quantity', 10, 2)->nullable()->after('item_name');
            $table->string('unit')->nullable()->after('quantity');
            $table->decimal('unit_price', 10, 2)->nullable()->after('unit');
            $table->decimal('stock_added_quantity', 10, 2)->nullable()->after('stock_added_at');
        });

        DB::table('purchases')->orderBy('id')->chunkById(100, function ($orders) {
            foreach ($orders as $order) {
                $items = DB::table('purchase_items')
                    ->where('purchase_id', $order->id)
                    ->get();

                if ($items->count() !== 1) {
                    continue;
                }

                $item = $items->first();

                DB::table('purchases')
                    ->where('id', $order->id)
                    ->update([
                        'inventory_item_id' => $item->inventory_item_id,
                        'item_name' => $item->item_name,
                        'quantity' => $item->quantity,
                        'unit' => $item->unit,
                        'unit_price' => $item->unit_price,
                        'stock_added_quantity' => $item->stock_added_quantity,
                    ]);
            }
        });
    }
};
