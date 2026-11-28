<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reception_visit_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reception_visit_id')->constrained()->cascadeOnDelete();
            $table->string('type', 20);
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('code', 40)->nullable();
            $table->string('name_ar');
            $table->string('name_en')->nullable();
            $table->decimal('price', 12, 2);
            $table->unsignedInteger('quantity')->default(1);
            $table->string('reference_number', 40)->nullable();
            $table->foreignId('revenue_account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->timestamps();

            $table->index(['reception_visit_id', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reception_visit_items');
    }
};
