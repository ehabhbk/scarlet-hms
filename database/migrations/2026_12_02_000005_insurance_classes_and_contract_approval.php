<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('insurance_provider_classes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('insurance_provider_id')->constrained('insurance_providers')->cascadeOnDelete();
            $table->string('name', 60);
            $table->decimal('patient_share_percent', 5, 2)->default(0);
            $table->decimal('company_share_percent', 5, 2)->default(100);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['insurance_provider_id', 'name'], 'insurance_provider_class_unique');
        });

        Schema::table('patient_insurances', function (Blueprint $table) {
            $table->foreignId('insurance_class_id')
                ->nullable()
                ->after('insurance_subsidiary_id')
                ->constrained('insurance_provider_classes')
                ->nullOnDelete();
        });

        Schema::table('insurance_contract_services', function (Blueprint $table) {
            $table->boolean('requires_approval')->default(false)->after('company_share_percent');
        });
    }

    public function down(): void
    {
        Schema::table('insurance_contract_services', function (Blueprint $table) {
            $table->dropColumn('requires_approval');
        });

        Schema::table('patient_insurances', function (Blueprint $table) {
            $table->dropConstrainedForeignId('insurance_class_id');
        });

        Schema::dropIfExists('insurance_provider_classes');
    }
};
