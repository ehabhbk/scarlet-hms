<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('insurance_provider_relations', function (Blueprint $table) {
            $table->decimal('patient_share_percent', 5, 2)->default(0)->after('notes');
            $table->decimal('company_share_percent', 5, 2)->default(100)->after('patient_share_percent');
        });

        Schema::create('insurance_provider_coverages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('insurance_provider_id')->constrained('insurance_providers')->cascadeOnDelete();
            $table->string('category', 20)->default('service');
            $table->decimal('patient_share_percent', 5, 2)->default(0);
            $table->decimal('company_share_percent', 5, 2)->default(100);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['insurance_provider_id', 'category'], 'insurance_provider_coverage_unique');
        });
    }

    public function down(): void
    {
        Schema::table('insurance_provider_relations', function (Blueprint $table) {
            $table->dropColumn(['patient_share_percent', 'company_share_percent']);
        });

        Schema::dropIfExists('insurance_provider_coverages');
    }
};
