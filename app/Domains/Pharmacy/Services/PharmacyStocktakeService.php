<?php

namespace App\Domains\Pharmacy\Services;

use App\Domains\Identity\Models\User;
use App\Domains\Pharmacy\Models\MedicationBatch;
use App\Domains\Pharmacy\Models\Stocktake;
use App\Domains\Pharmacy\Models\StocktakeItem;
use App\Support\Sequences\SequenceService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PharmacyStocktakeService
{
    public function __construct(
        private readonly SequenceService $sequences,
        private readonly PharmacyInventoryService $inventory,
        private readonly PharmacyAccountingService $accounting,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function create(array $payload, User $actor): Stocktake
    {
        return DB::transaction(function () use ($payload, $actor) {
            $branchId = (int) ($payload['branch_id'] ?: $actor->branch_id);
            $warehouseId = $payload['warehouse_id'] ?? $this->inventory->defaultWarehouse($branchId)->id;

            $stocktake = Stocktake::create([
                'stocktake_number' => $this->sequences->next('pharmacy_stocktake', 'STK', 6),
                'branch_id' => $branchId,
                'warehouse_id' => $warehouseId,
                'status' => Stocktake::STATUS_DRAFT,
                'is_partial' => (bool) ($payload['is_partial'] ?? false),
                'notes' => $payload['notes'] ?? null,
                'created_by' => $actor->id,
            ]);

            $batchQuery = MedicationBatch::query()->where('warehouse_id', $warehouseId)->where('is_active', true);
            if (! empty($payload['medication_ids'])) {
                $batchQuery->whereIn('medication_id', $payload['medication_ids']);
            }
            $batches = $batchQuery->get();

            if (empty($payload['items'])) {
                foreach ($batches as $batch) {
                    $stocktake->items()->create([
                        'medication_id' => $batch->medication_id,
                        'medication_batch_id' => $batch->id,
                        'system_quantity' => $batch->quantity_on_hand,
                        'unit_cost' => $batch->purchase_price,
                    ]);
                }
            } else {
                foreach ($payload['items'] as $row) {
                    $batchId = $row['medication_batch_id'] ?? null;
                    $systemQty = 0;
                    $unitCost = 0;
                    if ($batchId) {
                        $batch = $batches->firstWhere('id', (int) $batchId);
                        $systemQty = (float) ($batch?->quantity_on_hand ?? 0);
                        $unitCost = (float) ($batch?->purchase_price ?? 0);
                    } else {
                        $systemQty = (float) $batches->where('medication_id', (int) $row['medication_id'])->sum('quantity_on_hand');
                    }
                    $stocktake->items()->create([
                        'medication_id' => (int) $row['medication_id'],
                        'medication_batch_id' => $batchId,
                        'system_quantity' => $systemQty,
                        'counted_quantity' => $row['counted_quantity'] ?? null,
                        'unit_cost' => $unitCost,
                    ]);
                }
            }

            return $stocktake->load('items.medication');
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function recordCounts(int $stocktakeId, array $items): Stocktake
    {
        return DB::transaction(function () use ($stocktakeId, $items) {
            $stocktake = Stocktake::query()->lockForUpdate()->findOrFail($stocktakeId);
            if (in_array($stocktake->status, [Stocktake::STATUS_APPROVED, Stocktake::STATUS_CANCELLED], true)) {
                throw ValidationException::withMessages(['status' => ['This stocktake is closed.']]);
            }

            foreach ($items as $row) {
                $item = $stocktake->items()->lockForUpdate()->findOrFail((int) $row['stocktake_item_id']);
                $counted = $row['counted_quantity'] !== null ? (float) $row['counted_quantity'] : null;
                $variance = $counted !== null ? round($counted - (float) $item->system_quantity, 3) : 0;
                $item->update([
                    'counted_quantity' => $counted,
                    'variance_quantity' => $variance,
                    'variance_value' => round($variance * (float) $item->unit_cost, 2),
                    'reason' => $row['reason'] ?? $item->reason,
                ]);
            }

            $stocktake->update(['status' => 'in_progress']);

            return $stocktake->load('items.medication');
        });
    }

    public function approve(int $stocktakeId, User $actor): Stocktake
    {
        return DB::transaction(function () use ($stocktakeId, $actor) {
            $stocktake = Stocktake::query()->lockForUpdate()->findOrFail($stocktakeId);
            if ($stocktake->status === Stocktake::STATUS_APPROVED) {
                throw ValidationException::withMessages(['status' => ['Stocktake already approved.']]);
            }
            if ($stocktake->status === Stocktake::STATUS_CANCELLED) {
                throw ValidationException::withMessages(['status' => ['Cancelled stocktake cannot be approved.']]);
            }

            $netValue = 0;
            $items = $stocktake->items()->lockForUpdate()->get();
            foreach ($items as $item) {
                if ($item->counted_quantity === null) {
                    continue;
                }
                $variance = round((float) $item->counted_quantity - (float) $item->system_quantity, 3);
                if (abs($variance) < 0.0001) {
                    continue;
                }
                $unitCost = (float) $item->unit_cost;
                $netValue += $variance * $unitCost;

                if ($item->medication_batch_id) {
                    $batch = MedicationBatch::query()->whereKey($item->medication_batch_id)->lockForUpdate()->first();
                    if ($batch) {
                        $batch->update(['quantity_on_hand' => (float) $item->counted_quantity]);
                    }
                } else {
                    $this->inventory->adjust(
                        $stocktake->branch_id, (int) $stocktake->warehouse_id,
                        (int) $item->medication_id, null, (float) $item->counted_quantity,
                        'جرد '.$stocktake->stocktake_number, $actor->id
                    );
                    continue;
                }

                $this->inventory->recordMovement([
                    'branch_id' => $stocktake->branch_id,
                    'warehouse_id' => $stocktake->warehouse_id,
                    'medication_id' => $item->medication_id,
                    'medication_batch_id' => $item->medication_batch_id,
                    'movement_type' => $variance > 0 ? 'adjust_in' : 'adjust_out',
                    'quantity' => $variance,
                    'unit_cost' => $unitCost,
                    'reference_type' => 'PHARMACY_STOCKTAKE',
                    'reference_id' => $stocktake->id,
                    'notes' => $item->reason ?: 'جرد '.$stocktake->stocktake_number,
                    'performed_by' => $actor->id,
                ]);
            }

            $stocktake->update([
                'status' => Stocktake::STATUS_APPROVED,
                'approved_by' => $actor->id,
                'approved_at' => now(),
            ]);

            $this->accounting->postStocktakeVariance($stocktake->id, $stocktake->stocktake_number, round($netValue, 2));

            return $stocktake->load('items.medication');
        });
    }

    public function cancel(int $stocktakeId): Stocktake
    {
        $stocktake = Stocktake::query()->findOrFail($stocktakeId);
        if ($stocktake->status === Stocktake::STATUS_APPROVED) {
            throw ValidationException::withMessages(['status' => ['Approved stocktake cannot be cancelled.']]);
        }
        $stocktake->update(['status' => Stocktake::STATUS_CANCELLED]);

        return $stocktake->load('items.medication');
    }
}
