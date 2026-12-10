<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Module 3: temperatures recorded by hand by staff (there are no
    // connected sensors). The location's limits at the time are copied onto
    // each reading, so changing the limits later does not rewrite history.
    public function up(): void
    {
        Schema::create('storage_temperature_readings', function (Blueprint $table) {
            $table->id();

            // Restrict: a location with recorded readings is deactivated,
            // not deleted, so its history is kept.
            $table->foreignId('storage_location_id')
                ->constrained('storage_locations')
                ->restrictOnDelete();

            $table->decimal('temperature', 5, 1);
            $table->dateTime('recorded_at');

            $table->decimal('min_limit', 5, 1)->nullable();
            $table->decimal('max_limit', 5, 1)->nullable();

            // within, above, below or no_limits
            $table->string('status', 10);

            $table->string('notes', 500)->nullable();

            $table->foreignId('user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamps();

            // Short name: MySQL limits index names to 64 characters
            $table->index(['storage_location_id', 'recorded_at'], 'storage_readings_location_time_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('storage_temperature_readings');
    }
};
