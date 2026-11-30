<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_entitlements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('service_id')->constrained('services')->cascadeOnDelete();
            $table->string('staff_type', 10);
            $table->string('due_mode', 10)->default('percent');
            $table->decimal('due_value', 12, 2)->default(0);
            $table->string('insured_due_mode', 10)->nullable();
            $table->decimal('insured_due_value', 12, 2)->nullable();
            $table->timestamps();

            $table->unique(['service_id', 'staff_type']);
        });

        // Preserve the previous doctor/nurse behaviour for existing services.
        // Staff can edit or remove these dynamic rules from the service form.
        $rows = [];
        foreach (DB::table('services')->orderBy('id')->get() as $service) {
            foreach (['doctor', 'nurse'] as $type) {
                $rows[] = [
                    'service_id' => $service->id,
                    'staff_type' => $type,
                    'due_mode' => $service->{$type.'_due_mode'} ?: 'percent',
                    'due_value' => $service->{$type.'_due_value'} ?? 100,
                    'insured_due_mode' => $service->{$type.'_insured_due_mode'},
                    'insured_due_value' => $service->{$type.'_insured_due_value'},
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }
        }
        if ($rows !== []) {
            DB::table('service_entitlements')->insert($rows);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('service_entitlements');
    }
};
