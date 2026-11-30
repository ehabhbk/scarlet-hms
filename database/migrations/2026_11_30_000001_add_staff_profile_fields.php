<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('staff_type', 20)->nullable()->after('job_title');
            $table->string('specialty', 150)->nullable()->after('staff_type');
            $table->string('salary_mode', 20)->default('none')->after('specialty');
            $table->foreignId('salary_account_id')->nullable()->after('salary_mode')->constrained('accounts')->nullOnDelete();
        });

        Schema::table('employees', function (Blueprint $table) {
            $table->string('staff_type', 20)->nullable()->after('name');
            $table->string('specialty', 150)->nullable()->after('staff_type');
            $table->foreignId('department_id')->nullable()->after('specialty')->constrained('departments')->nullOnDelete();
            $table->string('salary_mode', 20)->default('none')->after('department_id');
            $table->foreignId('salary_account_id')->nullable()->after('salary_mode')->constrained('accounts')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->dropConstrainedForeignId('salary_account_id');
            $table->dropConstrainedForeignId('department_id');
            $table->dropColumn(['salary_mode', 'specialty', 'staff_type']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('salary_account_id');
            $table->dropColumn(['salary_mode', 'specialty', 'staff_type']);
        });
    }
};
