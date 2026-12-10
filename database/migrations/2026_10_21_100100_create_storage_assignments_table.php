<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Module 3: how much of each Module 1 inventory item is kept in each
    // storage location. The quantity uses the inventory item's own unit.
    public function up(): void
    {
        Schema::create('storage_assignments', function (Blueprint $table) {
            $table->id();

            // Restrict: an item or location that still holds assigned stock
            // cannot be deleted, so assignments never disappear silently.
            $table->foreignId('inventory_item_id')
                ->constrained('inventory_items')
                ->restrictOnDelete();

            $table->foreignId('storage_location_id')
                ->constrained('storage_locations')
                ->restrictOnDelete();

            $table->decimal('quantity', 10, 2);
            $table->string('notes', 500)->nullable();
            $table->timestamps();

            // One row per item and location; adding more stock to the same
            // location increases this row instead of creating a duplicate.
            $table->unique(['inventory_item_id', 'storage_location_id'], 'storage_assignments_item_location_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('storage_assignments');
    }
};
