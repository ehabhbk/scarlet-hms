<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reception_visit_items', function (Blueprint $table) {
            if (! Schema::hasColumn('reception_visit_items', 'requested_by')) {
                $table->foreignId('requested_by')->nullable()->after('encounter_id')->constrained('users')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('reception_visit_items', function (Blueprint $table) {
            if (Schema::hasColumn('reception_visit_items', 'requested_by')) {
                $table->dropConstrainedForeignId('requested_by');
            }
        });
    }
};
