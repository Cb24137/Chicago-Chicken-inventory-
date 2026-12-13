<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Module 4 quality tactics at the database level:
//   R1 exception prevention - CHECK (quantity > 0) and foreign keys
//   R3 rollback / recovery  - deleted_at (soft delete, restorable)
//   S2 / S4 accountability  - created_by (who recorded the waste)
//   P1 resource efficiency  - indexes for the list, filter and counts
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('waste_expiry_records', function (Blueprint $table) {
            // Who recorded it. Kept when the account is removed (null).
            $table->foreignId('created_by')
                ->nullable()
                ->after('description')
                ->constrained('users')
                ->nullOnDelete();

            // Optional link to the Module 1 item with the same name
            $table->foreignId('inventory_item_id')
                ->nullable()
                ->after('created_by')
                ->constrained('inventory_items')
                ->nullOnDelete();

            // Amount (in the item's own unit) this record took from stock,
            // so exactly that amount is given back on edit or delete
            $table->decimal('stock_deducted', 10, 2)->nullable()->after('inventory_item_id');

            $table->softDeletes();

            // deleted_at leads every index because each query filters on
            // "deleted_at is null"; the counts are then answered from the
            // index alone, and the list is read in record_date order.
            $table->index(['deleted_at', 'record_date'], 'waste_live_record_date_index');
            $table->index(['deleted_at', 'reason', 'record_date'], 'waste_live_reason_record_date_index');
            $table->index(['deleted_at', 'expiry_date'], 'waste_live_expiry_date_index');
        });

        // The last line of defence if a future code path skips validation
        if ($this->supportsCheckConstraints()) {
            DB::statement('ALTER TABLE waste_expiry_records ADD CONSTRAINT chk_waste_quantity_positive CHECK (quantity > 0)');
        }
    }

    public function down(): void
    {
        if ($this->supportsCheckConstraints()) {
            DB::statement('ALTER TABLE waste_expiry_records DROP CONSTRAINT chk_waste_quantity_positive');
        }

        Schema::table('waste_expiry_records', function (Blueprint $table) {
            $table->dropIndex('waste_live_record_date_index');
            $table->dropIndex('waste_live_reason_record_date_index');
            $table->dropIndex('waste_live_expiry_date_index');
            $table->dropSoftDeletes();
            $table->dropColumn('stock_deducted');
            $table->dropConstrainedForeignId('inventory_item_id');
            $table->dropConstrainedForeignId('created_by');
        });
    }

    // MySQL 8.0.16+ and MariaDB 10.2.1+ enforce CHECK constraints
    private function supportsCheckConstraints(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }
};
