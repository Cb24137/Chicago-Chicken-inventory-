<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Supplier portal: a "supplier" user is linked to exactly one supplier
// record, and administrators can disable any account. Existing users keep
// their role and password; every existing account stays active.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Unique: one login account per supplier record. A supplier with
            // a login account cannot be deleted (restrict).
            $table->foreignId('supplier_id')
                ->nullable()
                ->after('role')
                ->unique()
                ->constrained('suppliers')
                ->restrictOnDelete();

            $table->boolean('is_active')->default(true)->after('supplier_id');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['supplier_id']);
            $table->dropUnique(['supplier_id']);
            $table->dropColumn(['supplier_id', 'is_active']);
        });
    }
};
