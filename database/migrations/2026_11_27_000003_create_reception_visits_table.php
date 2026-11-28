<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reception_visits', function (Blueprint $table) {
            $table->id();
            $table->string('receipt_number', 40)->unique();
            $table->foreignId('patient_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('department_id')->constrained()->restrictOnDelete();
            $table->foreignId('service_id')->constrained()->restrictOnDelete();
            $table->string('service_code', 40)->nullable();
            $table->string('service_name_ar');
            $table->string('service_name_en')->nullable();
            $table->decimal('service_price', 12, 2);
            $table->decimal('amount', 12, 2);
            $table->foreignId('payment_method_id')->constrained()->restrictOnDelete();
            $table->string('payment_method_code', 40);
            $table->string('payment_method_name_ar');
            $table->string('payment_method_name_en')->nullable();
            $table->foreignId('invoice_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('payment_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('queue_ticket_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('queue_number');
            $table->string('queue_prefix', 10)->default('Q');
            $table->date('queue_date');
            $table->foreignId('collected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['queue_date', 'department_id']);
            $table->index(['queue_date', 'branch_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reception_visits');
    }
};
