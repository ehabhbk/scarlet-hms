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
            $table->string('kind', 20)->default('registration')->after('receipt_number');
            $table->foreignId('parent_visit_id')->nullable()->after('kind')->constrained('reception_visits')->nullOnDelete();

            $table->foreignId('service_id')->nullable()->change();
            $table->string('service_name_ar')->nullable()->change();
            $table->decimal('service_price', 12, 2)->nullable()->default(0)->change();
            $table->foreignId('payment_method_id')->nullable()->change();
            $table->string('payment_method_code', 40)->nullable()->change();
            $table->string('payment_method_name_ar')->nullable()->change();

            $table->index(['kind', 'queue_date']);
            $table->index('parent_visit_id');
        });

        DB::table('reception_visits')
            ->whereNotNull('service_id')
            ->where('amount', '>', 0)
            ->update(['kind' => 'service']);
    }

    public function down(): void
    {
        Schema::table('reception_visits', function (Blueprint $table) {
            $table->dropIndex(['kind', 'queue_date']);
            $table->dropIndex(['parent_visit_id']);
            $table->dropColumn(['kind', 'parent_visit_id']);
        });
    }
};
