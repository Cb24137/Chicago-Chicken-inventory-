<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Module 3: optional capacity and safe temperature range for each
    // location. Every column is nullable, so existing locations keep their
    // data unchanged and nothing is invented for them. The legacy
    // "quantity" column is left exactly as it is.
    public function up(): void
    {
        Schema::table('storage_locations', function (Blueprint $table) {
            // Capacity in one inventory unit (kg, litre or pcs)
            $table->decimal('capacity', 10, 2)->nullable()->after('quantity');
            $table->string('capacity_unit', 10)->nullable()->after('capacity');

            // Safe range in °C, checked against manual temperature readings
            $table->decimal('min_temperature', 5, 1)->nullable()->after('capacity_unit');
            $table->decimal('max_temperature', 5, 1)->nullable()->after('min_temperature');
        });
    }

    public function down(): void
    {
        Schema::table('storage_locations', function (Blueprint $table) {
            $table->dropColumn(['capacity', 'capacity_unit', 'min_temperature', 'max_temperature']);
        });
    }
};
