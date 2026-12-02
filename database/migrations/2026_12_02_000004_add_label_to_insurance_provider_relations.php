<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('insurance_provider_relations', function (Blueprint $table) {
            if (! Schema::hasColumn('insurance_provider_relations', 'label')) {
                $table->string('label', 120)->nullable()->after('relation_type');
            }
        });

        Schema::table('insurance_provider_relations', function (Blueprint $table) {
            $table->foreignId('related_provider_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('insurance_provider_relations', function (Blueprint $table) {
            if (Schema::hasColumn('insurance_provider_relations', 'label')) {
                $table->dropColumn('label');
            }
        });
    }
};
