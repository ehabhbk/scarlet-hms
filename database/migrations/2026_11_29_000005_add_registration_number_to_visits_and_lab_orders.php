<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reception_visits', function (Blueprint $table): void {
            $table->unsignedBigInteger('registration_number')->nullable()->after('receipt_number');
            $table->index('registration_number', 'rv_registration_number_idx');
        });

        Schema::table('lab_orders', function (Blueprint $table): void {
            $table->unsignedBigInteger('registration_number')->nullable()->after('order_number');
            $table->index('registration_number', 'lab_orders_registration_number_idx');
        });

        // One global, never-repeating number per patient registration.
        // Child/extra visits inherit the root registration's number.
        $rootIds = DB::table('reception_visits')
            ->whereNull('parent_visit_id')
            ->orderBy('id')
            ->pluck('id');

        $lastNumber = 0;
        foreach ($rootIds as $rootId) {
            $lastNumber++;
            DB::table('reception_visits')->where('id', $rootId)->update([
                'registration_number' => $lastNumber,
            ]);
        }

        foreach (DB::table('reception_visits')
            ->whereNotNull('parent_visit_id')
            ->get(['id', 'parent_visit_id']) as $child) {
            $number = DB::table('reception_visits')
                ->where('id', $child->parent_visit_id)
                ->value('registration_number');

            if ($number) {
                DB::table('reception_visits')->where('id', $child->id)->update([
                    'registration_number' => $number,
                ]);
            }
        }

        // Link every reception-created lab order to its registration number and
        // use that number as the reference shown on receipts and barcodes.
        foreach (DB::table('reception_visit_items')
            ->where('type', 'lab')
            ->whereNotNull('reference_id')
            ->get(['id', 'reception_visit_id', 'reference_id']) as $item) {
            $number = DB::table('reception_visits')
                ->where('id', $item->reception_visit_id)
                ->value('registration_number');

            if (! $number) {
                continue;
            }

            DB::table('lab_orders')->where('id', $item->reference_id)->update([
                'registration_number' => $number,
            ]);
            DB::table('reception_visit_items')->where('id', $item->id)->update([
                'reference_number' => (string) $number,
            ]);
        }

        DB::table('document_sequences')->updateOrInsert(
            ['key' => 'reception_registration'],
            [
                'prefix' => '',
                'padding' => 1,
                'next_value' => $lastNumber + 1,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );
    }

    public function down(): void
    {
        Schema::table('reception_visits', function (Blueprint $table): void {
            $table->dropColumn('registration_number');
        });

        Schema::table('lab_orders', function (Blueprint $table): void {
            $table->dropColumn('registration_number');
        });
    }
};
