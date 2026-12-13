<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Module 4 tactic S4 "audit": who did what to which waste record, from
// where and when, with the values before and after. Rows are only ever
// inserted (see App\Models\AuditLog); there is no edit or delete route.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();

            $table->foreignId('user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            // Role at the time of the action (kept even if it changes later)
            $table->string('role', 20)->nullable();

            // created, updated, deleted, restored or denied
            $table->string('action', 20);

            $table->string('subject_type');
            $table->unsignedBigInteger('subject_id')->nullable();

            $table->json('before')->nullable();
            $table->json('after')->nullable();

            $table->string('ip_address', 45)->nullable();
            $table->string('description')->nullable();

            $table->timestamp('created_at')->nullable();

            $table->index(['subject_type', 'subject_id']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
    }
};
