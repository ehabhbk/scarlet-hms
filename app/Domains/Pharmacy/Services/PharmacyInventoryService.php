<?php

namespace App\Domains\Pharmacy\Services;

use App\Domains\Pharmacy\Models\Medication;
use App\Domains\Pharmacy\Models\MedicationBatch;
use App\Domains\Pharmacy\Models\PharmacyWarehouse;
use App\Domains\Pharmacy\Models\StockMovement;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Batch-level stock engine with FEFO (First Expired, First Out) allocation.
 * All operations must run inside a DB transaction so stock and movements stay consistent.
 */
class PharmacyInventoryService
{
    public function defaultWarehouse(int $branchId): PharmacyWarehouse
    {
        $warehouse = PharmacyWarehouse::query()
            ->where('branch_id', $branchId)
            ->where('is_active', true)
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->first();

        if (! $warehouse) {
            $warehouse = PharmacyWarehouse::create([
                'branch_id' => $branchId,
                'code' => 'MAIN-'.$branchId,
                'name_ar' => 'المخزن الرئيسي',
                'name_en' => 'Main Warehouse',
                'is_default' => true,
                'is_active' => true,
            ]);
        }

        return $warehouse;
    }

    /**
     * @return array<int, array{batch: MedicationBatch, quantity: float}>
     */
    public function allocateFefo(
        int $medicationId,
        int $warehouseId,
        float $quantity,
        ?int $batchId = null,
        bool $allowExpired = false,
        bool $allowNegative = false,
    ): array {
        if ($quantity <= 0) {
            return [];
        }

        $query = MedicationBatch::query()
            ->where('medication_id', $medicationId)
            ->where('warehouse_id', $warehouseId)
            ->where('is_active', true)
            ->orderByRaw('CASE WHEN expires_at IS NULL THEN 1 ELSE 0 END')
            ->orderBy('expires_at')
            ->orderBy('id')
            ->lockForUpdate();

        if ($batchId !== null) {
            $query->where('id', $batchId);
        }

        if (! $allowExpired) {
            $query->where(function ($q) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>=', today());
            });
        }

        $batches = $query->get();
        $remaining = $quantity;
        $allocation = [];

        foreach ($batches as $batch) {
            if ($remaining <= 0) {
                break;
            }
            $available = (float) $batch->quantity_on_hand - (float) $batch->quantity_reserved;
            if ($available <= 0) {
                continue;
            }
            $take = min($available, $remaining);
            $allocation[] = ['batch' => $batch, 'quantity' => round($take, 3)];
            $remaining = round($remaining - $take, 3);
        }

        if ($remaining > 0.0001 && ! $allowNegative) {
            $name = Medication::query()->whereKey($medicationId)->value('name_ar');
            throw ValidationException::withMessages([
                'items' => ['Insufficient available stock for '.$name.' (short by '.round($remaining, 3).').'],
            ]);
        }

        return $allocation;
    }

    public function upsertBatch(
        int $medicationId,
        int $warehouseId,
        string $batchNumber,
        float $quantity,
        float $unitCost = 0,
        float $salePrice = 0,
        ?string $expiresAt = null,
        ?string $manufacturedAt = null,
    ): MedicationBatch {
        $batch = MedicationBatch::query()->firstOrCreate(
            ['medication_id' => $medicationId, 'warehouse_id' => $warehouseId, 'batch_number' => $batchNumber],
            [
                'expires_at' => $expiresAt,
                'manufactured_at' => $manufacturedAt,
                'purchase_price' => $unitCost,
                'sale_price' => $salePrice,
                'quantity_on_hand' => 0,
            ]
        );

        $batch->update([
            'expires_at' => $expiresAt ?: $batch->expires_at,
            'manufactured_at' => $manufacturedAt ?: $batch->manufactured_at,
            'purchase_price' => $unitCost > 0 ? $unitCost : $batch->purchase_price,
            'sale_price' => $salePrice > 0 ? $salePrice : ($batch->sale_price ?: $batch->purchase_price),
            'is_active' => true,
        ]);

        return MedicationBatch::query()->whereKey($batch->id)->lockForUpdate()->firstOrFail();
    }

    public function recordMovement(array $attributes): StockMovement
    {
        $movement = new StockMovement($attributes);
        $movement->occurred_at = $attributes['occurred_at'] ?? now();
        $movement->save();

        $medication = Medication::query()->lockForUpdate()->find($attributes['medication_id']);
        if ($medication) {
            $totalAvailable = (int) MedicationBatch::query()
                ->where('medication_id', $medication->id)
                ->where('is_active', true)
                ->where(function ($q) {
                    $q->whereNull('expires_at')->orWhere('expires_at', '>=', today());
                })
                ->selectRaw('COALESCE(SUM(quantity_on_hand - quantity_reserved), 0) as total')
                ->value('total');
            $medication->update(['stock_quantity' => max(0, $totalAvailable)]);
        }

        return $movement;
    }

    /**
     * Decrease batch stock with FEFO and write stock movement rows.
     *
     * @return array<int, array{batch: MedicationBatch, quantity: float}>
     */
    public function consume(
        int $branchId,
        int $warehouseId,
        int $medicationId,
        float $quantity,
        string $movementType,
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?int $userId = null,
        ?int $batchId = null,
        bool $allowExpired = false,
        bool $allowNegative = false,
        ?string $notes = null,
    ): array {
        $allocations = $this->allocateFefo($medicationId, $warehouseId, $quantity, $batchId, $allowExpired, $allowNegative);
        $medication = Medication::query()->findOrFail($medicationId);

        foreach ($allocations as $allocation) {
            /** @var MedicationBatch $batch */
            $batch = $allocation['batch'];
            $qty = $allocation['quantity'];
            $batch->decrement('quantity_on_hand', $qty);

            $this->recordMovement([
                'branch_id' => $branchId,
                'warehouse_id' => $warehouseId,
                'medication_id' => $medicationId,
                'medication_batch_id' => $batch->id,
                'movement_type' => $movementType,
                'quantity' => -$qty,
                'unit_cost' => $batch->purchase_price,
                'unit_price' => $batch->sale_price ?: $medication->effective_sale_price,
                'reference_type' => $referenceType,
                'reference_id' => $referenceId,
                'notes' => $notes,
                'performed_by' => $userId,
            ]);
        }

        return $allocations;
    }

    public function receive(
        int $branchId,
        int $warehouseId,
        int $medicationId,
        float $quantity,
        string $batchNumber,
        ?string $expiresAt,
        float $unitCost,
        float $salePrice = 0,
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?int $userId = null,
        ?string $manufacturedAt = null,
        ?string $notes = null,
    ): MedicationBatch {
        $batch = $this->upsertBatch($medicationId, $warehouseId, $batchNumber, $quantity, $unitCost, $salePrice, $expiresAt, $manufacturedAt);
        $batch->increment('quantity_on_hand', $quantity);

        $this->recordMovement([
            'branch_id' => $branchId,
            'warehouse_id' => $warehouseId,
            'medication_id' => $medicationId,
            'medication_batch_id' => $batch->id,
            'movement_type' => 'purchase_in',
            'quantity' => $quantity,
            'unit_cost' => $unitCost,
            'unit_price' => $salePrice,
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
            'notes' => $notes,
            'performed_by' => $userId,
        ]);

        return $batch;
    }

    public function adjust(
        int $branchId,
        int $warehouseId,
        int $medicationId,
        ?int $batchId,
        float $newQuantity,
        ?string $reason = null,
        ?int $userId = null,
    ): void {
        if ($batchId) {
            $batch = MedicationBatch::query()->whereKey($batchId)->where('medication_id', $medicationId)->lockForUpdate()->firstOrFail();
            $diff = round($newQuantity - (float) $batch->quantity_on_hand, 3);
            if (abs($diff) < 0.0001) {
                return;
            }
            $batch->update(['quantity_on_hand' => $newQuantity]);
            $this->recordMovement([
                'branch_id' => $branchId, 'warehouse_id' => $warehouseId, 'medication_id' => $medicationId,
                'medication_batch_id' => $batch->id, 'movement_type' => $diff > 0 ? 'adjust_in' : 'adjust_out',
                'quantity' => $diff, 'unit_cost' => $batch->purchase_price, 'unit_price' => $batch->sale_price,
                'notes' => $reason, 'performed_by' => $userId,
            ]);
        } else {
            $current = (float) MedicationBatch::query()->where('medication_id', $medicationId)->where('warehouse_id', $warehouseId)->sum('quantity_on_hand');
            $diff = round($newQuantity - $current, 3);
            if (abs($diff) < 0.0001) {
                return;
            }
            if ($diff > 0) {
                $batch = $this->upsertBatch($medicationId, $warehouseId, 'ADJ-'.now()->format('YmdHis'), $diff);
                $batch->increment('quantity_on_hand', $diff);
                $this->recordMovement([
                    'branch_id' => $branchId, 'warehouse_id' => $warehouseId, 'medication_id' => $medicationId,
                    'medication_batch_id' => $batch->id, 'movement_type' => 'adjust_in',
                    'quantity' => $diff, 'unit_cost' => $batch->purchase_price, 'unit_price' => $batch->sale_price,
                    'notes' => $reason, 'performed_by' => $userId,
                ]);
            } else {
                $allocations = $this->allocateFefo($medicationId, $warehouseId, abs($diff), null, true, true);
                foreach ($allocations as $allocation) {
                    $batch = $allocation['batch'];
                    $batch->decrement('quantity_on_hand', $allocation['quantity']);
                    $this->recordMovement([
                        'branch_id' => $branchId, 'warehouse_id' => $warehouseId, 'medication_id' => $medicationId,
                        'medication_batch_id' => $batch->id, 'movement_type' => 'adjust_out',
                        'quantity' => -$allocation['quantity'], 'unit_cost' => $batch->purchase_price,
                        'unit_price' => $batch->sale_price, 'notes' => $reason, 'performed_by' => $userId,
                    ]);
                }
            }
        }
    }
}
