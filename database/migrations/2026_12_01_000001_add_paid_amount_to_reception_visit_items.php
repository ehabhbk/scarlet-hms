<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reception_visit_items', function (Blueprint $table) {
            $table->decimal('paid_amount', 12, 2)->default(0)->after('patient_amount');
        });
    }

    public function down(): void
    {
        Schema::table('reception_visit_items', function (Blueprint $table) {
            $table->dropColumn('paid_amount');
        });
    }
};
