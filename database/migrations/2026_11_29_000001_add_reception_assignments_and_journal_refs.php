<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reception_visit_items', function (Blueprint $table) {
            $table->foreignId('doctor_id')->nullable()->after('revenue_account_id')->constrained('users')->nullOnDelete();
            $table->foreignId('nurse_id')->nullable()->after('doctor_id')->constrained('users')->nullOnDelete();
            $table->foreignId('encounter_id')->nullable()->after('nurse_id')->constrained('encounters')->nullOnDelete();
            $table->decimal('patient_amount', 12, 2)->default(0)->after('net_price');
            $table->decimal('insurance_amount', 12, 2)->default(0)->after('patient_amount');
        });

        Schema::table('journal_lines', function (Blueprint $table) {
            $table->string('reference_type', 40)->nullable()->after('description');
            $table->unsignedBigInteger('reference_id')->nullable()->after('reference_type');
            $table->index(['reference_type', 'reference_id'], 'jl_ref_type_ref_id_idx');
        });

        Schema::table('encounters', function (Blueprint $table) {
            $table->foreignId('nurse_id')->nullable()->after('doctor_id')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('encounters', function (Blueprint $table) {
            $table->dropConstrainedForeignId('nurse_id');
        });

        Schema::table('journal_lines', function (Blueprint $table) {
            $table->dropIndex('jl_ref_type_ref_id_idx');
            $table->dropColumn(['reference_type', 'reference_id']);
        });

        Schema::table('reception_visit_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('doctor_id');
            $table->dropConstrainedForeignId('nurse_id');
            $table->dropConstrainedForeignId('encounter_id');
            $table->dropColumn(['patient_amount', 'insurance_amount']);
        });
    }
};
