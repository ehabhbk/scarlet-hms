<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reception_shifts', function (Blueprint $table) {
            $table->id();
            $table->string('shift_number', 40)->unique();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->date('shift_date');
            $table->foreignId('opened_by')->constrained('users');
            $table->timestamp('opened_at');
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->decimal('opening_balance', 12, 2)->default(0);
            $table->string('status', 20)->default('open');
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['branch_id', 'status', 'shift_date']);
        });

        Schema::create('reception_department_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reception_shift_id')->constrained('reception_shifts')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('department_id')->constrained()->cascadeOnDelete();
            $table->date('session_date');
            $table->foreignId('opened_by')->constrained('users');
            $table->timestamp('opened_at');
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->string('status', 20)->default('open');
            $table->timestamps();

            $table->index(['branch_id', 'department_id', 'session_date', 'status'], 'rds_branch_dept_date_status_idx');
            $table->index(['reception_shift_id', 'status'], 'rds_shift_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reception_department_sessions');
        Schema::dropIfExists('reception_shifts');
    }
};
