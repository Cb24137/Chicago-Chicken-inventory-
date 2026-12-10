<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Module 3: history of every stock movement into, between and out of
    // storage locations (assignments, transfers and quantity corrections).
    // Item and location names are copied so the history stays readable
    // after a record is renamed or deleted.
    public function up(): void
    {
        Schema::create('storage_movements', function (Blueprint $table) {
            $table->id();

            // assigned, transferred, corrected or removed
            $table->string('type', 20);

            $table->foreignId('inventory_item_id')
                ->nullable()
                ->constrained('inventory_items')
                ->nullOnDelete();
            $table->string('item_name');
            $table->string('unit', 10);

            $table->foreignId('from_location_id')
                ->nullable()
                ->constrained('storage_locations')
                ->nullOnDelete();
            $table->string('from_location_name')->nullable();

            $table->foreignId('to_location_id')
                ->nullable()
                ->constrained('storage_locations')
                ->nullOnDelete();
            $table->string('to_location_name')->nullable();

            // Amount moved; before/after are the location's quantity for
            // assignments and corrections
            $table->decimal('quantity', 10, 2);
            $table->decimal('quantity_before', 10, 2)->nullable();
            $table->decimal('quantity_after', 10, 2)->nullable();

            $table->string('reason', 500)->nullable();

            $table->foreignId('user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            // One token per submitted form: a repeated submission of the
            // same form can never be processed twice.
            $table->uuid('request_token')->nullable()->unique();

            $table->timestamps();

            $table->index(['inventory_item_id', 'created_at']);
            $table->index(['type', 'created_at']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('storage_movements');
    }
};
