<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reception_visits', function (Blueprint $table) {
            $table->foreignId('reception_shift_id')->nullable()->after('branch_id')->constrained('reception_shifts')->nullOnDelete();
            $table->foreignId('reception_department_session_id')->nullable()->after('department_id')->constrained('reception_department_sessions')->nullOnDelete();
            $table->foreignId('insurance_provider_id')->nullable()->after('patient_id')->constrained('insurance_providers')->nullOnDelete();
            $table->foreignId('insurance_claim_id')->nullable()->after('insurance_provider_id')->constrained('insurance_claims')->nullOnDelete();
            $table->decimal('patient_amount', 12, 2)->default(0)->after('amount');
            $table->decimal('insurance_company_amount', 12, 2)->default(0)->after('patient_amount');
            $table->decimal('discount_amount', 12, 2)->default(0)->after('insurance_company_amount');

            $table->index(['reception_shift_id', 'patient_amount']);
            $table->index(['insurance_provider_id', 'queue_date']);
        });

        DB::table('reception_visits')->update(['patient_amount' => DB::raw('amount')]);

        Schema::table('reception_visit_items', function (Blueprint $table) {
            $table->string('discount_type', 20)->nullable()->after('price');
            $table->decimal('discount_value', 12, 2)->default(0)->after('discount_type');
            $table->decimal('discount_amount', 12, 2)->default(0)->after('discount_value');
            $table->decimal('net_price', 12, 2)->default(0)->after('discount_amount');
            $table->foreignId('discounted_by')->nullable()->after('net_price')->constrained('users')->nullOnDelete();
        });

        DB::table('reception_visit_items')->update(['net_price' => DB::raw('price')]);
    }

    public function down(): void
    {
        Schema::table('reception_visit_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('discounted_by');
            $table->dropColumn(['discount_type', 'discount_value', 'discount_amount', 'net_price']);
        });

        Schema::table('reception_visits', function (Blueprint $table) {
            $table->dropIndex(['reception_shift_id', 'patient_amount']);
            $table->dropIndex(['insurance_provider_id', 'queue_date']);
            $table->dropConstrainedForeignId('reception_shift_id');
            $table->dropConstrainedForeignId('reception_department_session_id');
            $table->dropConstrainedForeignId('insurance_provider_id');
            $table->dropConstrainedForeignId('insurance_claim_id');
            $table->dropColumn(['patient_amount', 'insurance_company_amount', 'discount_amount']);
        });
    }
};
