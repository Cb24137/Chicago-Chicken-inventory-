<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Supplier approval is separate from order fulfilment: "status" keeps
// tracking pending/ordered/received/cancelled, while "approval_status"
// records the supplier's answer (pending, approved or rejected).
//
// Existing orders have no approval history, so none is invented:
// - open orders (pending or ordered) become "pending" so the supplier can respond
// - received and cancelled orders stay NULL ("before supplier approval")
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchases', function (Blueprint $table) {
            // Added without a default so existing rows start as NULL
            $table->string('approval_status', 20)->nullable()->after('status');
            $table->timestamp('approval_responded_at')->nullable()->after('approval_status');
            $table->foreignId('approval_responded_by')
                ->nullable()
                ->after('approval_responded_at')
                ->constrained('users')
                ->nullOnDelete();
            $table->text('rejection_reason')->nullable()->after('approval_responded_by');

            $table->index(['supplier_id', 'approval_status']);
        });

        DB::table('purchases')
            ->whereIn('status', ['pending', 'ordered'])
            ->update(['approval_status' => 'pending']);

        // New orders wait for the supplier (existing values are unchanged)
        Schema::table('purchases', function (Blueprint $table) {
            $table->string('approval_status', 20)->nullable()->default('pending')->change();
        });
    }

    public function down(): void
    {
        Schema::table('purchases', function (Blueprint $table) {
            $table->dropForeign(['approval_responded_by']);
            $table->dropIndex(['supplier_id', 'approval_status']);
            $table->dropColumn(['approval_status', 'approval_responded_at', 'approval_responded_by', 'rejection_reason']);
        });
    }
};
