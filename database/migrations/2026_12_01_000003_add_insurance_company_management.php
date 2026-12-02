<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('insurance_providers', function (Blueprint $table) {
            $table->decimal('patient_share_percent', 5, 2)->default(0)->after('coverage_percent');
            $table->decimal('company_share_percent', 5, 2)->default(100)->after('patient_share_percent');
        });

        foreach (DB::table('insurance_providers')->select('id', 'coverage_percent')->get() as $provider) {
            $company = round((float) $provider->coverage_percent, 2);
            DB::table('insurance_providers')->where('id', $provider->id)->update([
                'patient_share_percent' => max(0, round(100 - $company, 2)),
                'company_share_percent' => $company,
            ]);
        }

        Schema::table('insurance_contract_services', function (Blueprint $table) {
            $table->string('category', 20)->default('service')->after('insurance_contract_id');
            $table->unsignedBigInteger('item_id')->nullable()->after('category');
            $table->index(['category', 'item_id']);
        });

        Schema::create('insurance_subsidiaries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('insurance_provider_id')->constrained('insurance_providers')->cascadeOnDelete();
            $table->string('code', 40)->nullable();
            $table->string('name');
            $table->string('contact_phone', 30)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('insurance_provider_relations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('insurance_provider_id')->constrained('insurance_providers')->cascadeOnDelete();
            $table->foreignId('related_provider_id')->constrained('insurance_providers')->cascadeOnDelete();
            $table->string('relation_type', 40)->default('sister');
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->unique(['insurance_provider_id', 'related_provider_id', 'relation_type'], 'insurance_relation_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('insurance_provider_relations');
        Schema::dropIfExists('insurance_subsidiaries');

        Schema::table('insurance_contract_services', function (Blueprint $table) {
            $table->dropIndex(['category', 'item_id']);
            $table->dropColumn(['category', 'item_id']);
        });

        Schema::table('insurance_providers', function (Blueprint $table) {
            $table->dropColumn(['patient_share_percent', 'company_share_percent']);
        });
    }
};
