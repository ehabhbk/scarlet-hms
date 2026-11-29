<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('queue_tickets', function (Blueprint $table) {
            $table->unsignedBigInteger('reception_shift_id')->default(0)->after('department_id');
            $table->dropUnique(['queue_date', 'branch_id', 'department_id', 'number']);
            $table->unique(
                ['reception_shift_id', 'queue_date', 'branch_id', 'department_id', 'number'],
                'queue_tickets_shift_date_dept_number_unique',
            );
        });
    }

    public function down(): void
    {
        Schema::table('queue_tickets', function (Blueprint $table) {
            $table->dropUnique('queue_tickets_shift_date_dept_number_unique');
            $table->unique(['queue_date', 'branch_id', 'department_id', 'number']);
            $table->dropColumn('reception_shift_id');
        });
    }
};
