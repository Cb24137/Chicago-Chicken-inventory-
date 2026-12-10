<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// One purchase order -> many purchase order items.
//
// Every existing order is copied into one item row (same product, quantity,
// unit, price and subtotal = its total), and the copy is checked before it
// is kept. The order's old single-item columns stay as a read-only copy
// (made optional, so new multi-item orders leave them empty).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_items', function (Blueprint $table) {
            $table->id();
            // Items belong to their order (deleting an order deletes its lines;
            // orders that added stock cannot be deleted)
            $table->foreignId('purchase_id')->constrained('purchases')->cascadeOnDelete();
            // The line keeps its product name if the inventory item is deleted
            $table->foreignId('inventory_item_id')->nullable()->constrained('inventory_items')->nullOnDelete();
            $table->string('item_name');
            $table->decimal('quantity', 10, 2);
            $table->string('unit', 20);
            // Price captured when ordered, so later inventory price changes
            // never alter this order's total
            $table->decimal('unit_price', 10, 2)->nullable();
            $table->decimal('subtotal', 10, 2)->nullable();
            $table->decimal('stock_added_quantity', 10, 2)->nullable();
            $table->timestamps();
        });

        try {
            DB::transaction(function () {
                DB::table('purchases')->orderBy('id')->get()->each(function ($order) {
                    DB::table('purchase_items')->insert([
                        'purchase_id' => $order->id,
                        'inventory_item_id' => $order->inventory_item_id,
                        'item_name' => $order->item_name,
                        'quantity' => $order->quantity,
                        'unit' => $order->unit,
                        'unit_price' => $order->unit_price,
                        'subtotal' => $order->total_cost,
                        'stock_added_quantity' => $order->stock_added_quantity,
                        'created_at' => $order->created_at,
                        'updated_at' => $order->updated_at,
                    ]);
                });

                // Every order must have exactly one copied line whose subtotal
                // equals the order total (both empty for an unpriced order)
                $mismatched = DB::table('purchases as p')
                    ->leftJoin('purchase_items as i', 'i.purchase_id', '=', 'p.id')
                    ->groupBy('p.id', 'p.total_cost')
                    ->havingRaw('COUNT(i.id) <> 1 OR NOT (SUM(i.subtotal) <=> p.total_cost)')
                    ->pluck('p.id');

                if ($mismatched->isNotEmpty()) {
                    throw new RuntimeException('Purchase items do not match their orders: ' . $mismatched->implode(', '));
                }
            });
        } catch (Throwable $e) {
            Schema::dropIfExists('purchase_items');

            throw $e;
        }

        // New orders keep their products in purchase_items only
        Schema::table('purchases', function (Blueprint $table) {
            $table->string('item_name')->nullable()->change();
            $table->decimal('quantity', 10, 2)->nullable()->change();
            $table->string('unit')->nullable()->change();
        });
    }

    public function down(): void
    {
        // The old columns can only hold one product per order
        $multiItem = DB::table('purchase_items')
            ->select('purchase_id')
            ->groupBy('purchase_id')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('purchase_id');

        if ($multiItem->isNotEmpty()) {
            throw new RuntimeException('Orders with several items exist (IDs ' . $multiItem->implode(', ') . '), so they cannot be stored in the old one-product columns.');
        }

        // Copy single-item orders created after this migration back into the old columns
        DB::table('purchase_items')->orderBy('id')->get()->each(function ($item) {
            DB::table('purchases')->where('id', $item->purchase_id)->whereNull('item_name')->update([
                'inventory_item_id' => $item->inventory_item_id,
                'item_name' => $item->item_name,
                'quantity' => $item->quantity,
                'unit' => $item->unit,
                'unit_price' => $item->unit_price,
                'stock_added_quantity' => $item->stock_added_quantity,
            ]);
        });

        Schema::table('purchases', function (Blueprint $table) {
            $table->string('item_name')->nullable(false)->change();
            $table->decimal('quantity', 10, 2)->nullable(false)->change();
            $table->string('unit')->nullable(false)->change();
        });

        Schema::dropIfExists('purchase_items');
    }
};
