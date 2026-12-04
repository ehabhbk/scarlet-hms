<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('encounters', function (Blueprint $table) {
            if (! Schema::hasColumn('encounters', 'history_data')) {
                $table->json('history_data')->nullable()->after('history');
            }
        });
    }

    public function down(): void
    {
        Schema::table('encounters', function (Blueprint $table) {
            if (Schema::hasColumn('encounters', 'history_data')) {
                $table->dropColumn('history_data');
            }
        });
    }
};
