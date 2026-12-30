<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('medications', function (Blueprint $table) {
            $table->string('barcode', 80)->nullable()->unique()->after('code');
            $table->string('brand_name')->nullable()->after('name_en');
            $table->string('scientific_name')->nullable()->after('generic_name');
            $table->string('category', 80)->nullable()->after('scientific_name');
            $table->string('drug_class', 80)->nullable()->after('category');
            $table->string('active_ingredient')->nullable()->after('drug_class');
            $table->string('dosage_form', 60)->nullable()->after('form');
            $table->string('manufacturer')->nullable()->after('dosage_form');
            $table->string('origin_country', 80)->nullable()->after('manufacturer');
            $table->string('purchase_unit', 30)->nullable()->after('unit');
            $table->string('sale_unit', 30)->nullable()->after('purchase_unit');
            $table->decimal('conversion_factor', 12, 4)->default(1)->after('sale_unit');
            $table->decimal('purchase_price', 12, 2)->default(0)->after('unit_price');
            $table->decimal('sale_price', 12, 2)->default(0)->after('purchase_price');
            $table->integer('min_stock')->default(0)->after('reorder_level');
            $table->integer('max_stock')->default(0)->after('min_stock');
            $table->string('rack_location', 80)->nullable()->after('max_stock');
            $table->string('item_type', 20)->default('drug')->after('rack_location'); // drug | supply
            $table->string('status', 20)->default('active')->after('is_active');
            $table->text('notes')->nullable()->after('status');
            $table->index(['category', 'is_active']);
            $table->index(['item_type', 'status']);
        });

        Schema::table('prescriptions', function (Blueprint $table) {
            $table->string('source', 30)->default('clinic')->after('status'); // clinic | external
            $table->timestamp('sent_to_pharmacy_at')->nullable()->after('prescribed_at');
            $table->text('pharmacist_notes')->nullable()->after('notes');
            $table->foreignId('insurance_provider_id')->nullable()->after('doctor_id')->constrained('insurance_providers')->nullOnDelete();
            $table->index(['branch_id', 'status', 'created_at']);
        });

        Schema::table('prescription_items', function (Blueprint $table) {
            $table->integer('dispensed_quantity')->default(0)->after('quantity');
            $table->string('status', 20)->default('pending')->after('dispensed_quantity'); // pending|partial|dispensed|cancelled|unavailable
            $table->decimal('unit_price', 12, 2)->nullable()->after('instructions');
            $table->text('dispense_notes')->nullable()->after('unit_price');
        });
    }

    public function down(): void
    {
        Schema::table('prescription_items', function (Blueprint $table) {
            $table->dropColumn(['dispensed_quantity', 'status', 'unit_price', 'dispense_notes']);
        });
        Schema::table('prescriptions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('insurance_provider_id');
            $table->dropIndex(['branch_id', 'status', 'created_at']);
            $table->dropColumn(['source', 'sent_to_pharmacy_at', 'pharmacist_notes']);
        });
        Schema::table('medications', function (Blueprint $table) {
            $table->dropUnique(['barcode']);
            $table->dropIndex(['category', 'is_active']);
            $table->dropIndex(['item_type', 'status']);
            $table->dropColumn([
                'barcode','brand_name','scientific_name','category','drug_class','active_ingredient','dosage_form',
                'manufacturer','origin_country','purchase_unit','sale_unit','conversion_factor','purchase_price','sale_price',
                'min_stock','max_stock','rack_location','item_type','status','notes'
            ]);
        });
    }
};
