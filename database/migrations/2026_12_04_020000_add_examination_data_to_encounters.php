<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('encounters', function (Blueprint $table) {
            if (! Schema::hasColumn('encounters', 'examination_data')) {
                $table->json('examination_data')->nullable()->after('examination');
            }
        });
    }

    public function down(): void
    {
        Schema::table('encounters', function (Blueprint $table) {
            if (Schema::hasColumn('encounters', 'examination_data')) {
                $table->dropColumn('examination_data');
            }
        });
    }
};
