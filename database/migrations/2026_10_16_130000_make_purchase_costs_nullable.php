<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// The purchase order form no longer asks for a price: the unit price is
// recorded when the goods are received (invoice price). Until then an
// order has no cost, stored as NULL rather than a misleading RM 0.00.
// Existing orders keep their recorded prices and totals.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchases', function (Blueprint $table) {
            $table->decimal('unit_price', 10, 2)->nullable()->default(null)->change();
            $table->decimal('total_cost', 10, 2)->nullable()->change();
        });
    }

    public function down(): void
    {
        // Going back would turn "not priced yet" into RM 0.00, so refuse
        // while any unpriced order exists
        if (DB::table('purchases')->whereNull('unit_price')->orWhereNull('total_cost')->exists()) {
            throw new RuntimeException('Some purchase orders have no price yet. Record their prices before rolling back this migration.');
        }

        Schema::table('purchases', function (Blueprint $table) {
            $table->decimal('unit_price', 10, 2)->default(0)->change();
            $table->decimal('total_cost', 10, 2)->change();
        });
    }
};
