<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('patient_insurances', function (Blueprint $table) {
            if (! Schema::hasColumn('patient_insurances', 'insurance_relation_type')) {
                $table->string('insurance_relation_type', 30)->nullable()->after('guarantor_name');
            }
            if (! Schema::hasColumn('patient_insurances', 'insurance_subsidiary_id')) {
                $table->foreignId('insurance_subsidiary_id')
                    ->nullable()
                    ->after('insurance_relation_type')
                    ->constrained('insurance_subsidiaries')
                    ->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('patient_insurances', function (Blueprint $table) {
            if (Schema::hasColumn('patient_insurances', 'insurance_subsidiary_id')) {
                $table->dropConstrainedForeignId('insurance_subsidiary_id');
            }
            if (Schema::hasColumn('patient_insurances', 'insurance_relation_type')) {
                $table->dropColumn('insurance_relation_type');
            }
        });
    }
};
