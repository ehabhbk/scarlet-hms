<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lab_tests', function (Blueprint $table) {
            if (! Schema::hasColumn('lab_tests', 'default_value')) {
                $table->string('default_value', 80)->nullable();
            }
        });

        Schema::table('lab_test_parameters', function (Blueprint $table) {
            if (! Schema::hasColumn('lab_test_parameters', 'default_value')) {
                $table->string('default_value', 80)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('lab_tests', function (Blueprint $table) {
            if (Schema::hasColumn('lab_tests', 'default_value')) {
                $table->dropColumn('default_value');
            }
        });

        Schema::table('lab_test_parameters', function (Blueprint $table) {
            if (Schema::hasColumn('lab_test_parameters', 'default_value')) {
                $table->dropColumn('default_value');
            }
        });
    }
};
