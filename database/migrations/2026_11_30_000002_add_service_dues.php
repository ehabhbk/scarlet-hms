<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('services', function (Blueprint $table) {
            $table->string('doctor_due_mode', 10)->default('percent')->after('price');
            $table->decimal('doctor_due_value', 12, 2)->default(100)->after('doctor_due_mode');
            $table->string('doctor_insured_due_mode', 10)->nullable()->after('doctor_due_value');
            $table->decimal('doctor_insured_due_value', 12, 2)->nullable()->after('doctor_insured_due_mode');
            $table->string('nurse_due_mode', 10)->default('percent')->after('doctor_insured_due_value');
            $table->decimal('nurse_due_value', 12, 2)->default(100)->after('nurse_due_mode');
            $table->string('nurse_insured_due_mode', 10)->nullable()->after('nurse_due_value');
            $table->decimal('nurse_insured_due_value', 12, 2)->nullable()->after('nurse_insured_due_mode');
        });
    }

    public function down(): void
    {
        Schema::table('services', function (Blueprint $table) {
            $table->dropColumn([
                'doctor_due_mode',
                'doctor_due_value',
                'doctor_insured_due_mode',
                'doctor_insured_due_value',
                'nurse_due_mode',
                'nurse_due_value',
                'nurse_insured_due_mode',
                'nurse_insured_due_value',
            ]);
        });
    }
};
