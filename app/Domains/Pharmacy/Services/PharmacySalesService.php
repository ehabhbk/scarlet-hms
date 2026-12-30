<?php

namespace App\Domains\Pharmacy\Services;

use App\Domains\Identity\Models\User;
use App\Domains\Insurance\Models\InsuranceContract;
use App\Domains\Insurance\Models\InsuranceContractService;
use App\Domains\Insurance\Models\PatientInsurance;
use App\Domains\Pharmacy\Models\Dispense;
use App\Domains\Pharmacy\Models\Medication;
use App\Domains\Pharmacy\Models\PharmacySale;
use App\Domains\Pharmacy\Models\PharmacySaleItem;
use App\Domains\Pharmacy\Models\PharmacySalePayment;
use App\Domains\Pharmacy\Models\PharmacySaleReturn;
use App\Domains\Pharmacy\Models\PharmacySaleReturnItem;
use App\Domains\Pharmacy\Models\PharmacyShift;
use App\Domains\Pharmacy\Models\Prescription;
use App\Domains\Pharmacy\Models\PrescriptionItem;
use App\Support\Audit\AuditLogger;
use App\Support\Sequences\SequenceService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PharmacySalesService
{
    public function __construct(
        private readonly SequenceService $sequences,
        private readonly PharmacyInventoryService $inventory,
        private readonly PharmacyAccountingService $accounting,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function createSale(array $payload, User $actor, bool $requireOpenShift = true): PharmacySale
    {
        return DB::transaction(function () use ($payload, $actor, $requireOpenShift) {
            $branchId = (int) ($payload['branch_id'] ?: $actor->branch_id);
            $warehouse = ! empty($payload['warehouse_id'])
                ? \App\Domains\Pharmacy\Models\PharmacyWarehouse::query()->findOrFail((int) $payload['warehouse_id'])
                : $this->inventory->defaultWarehouse($branchId);

            $shift = null;
            if (! empty($payload['shift_id'])) {
                $shift = PharmacyShift::query()->whereKey((int) $payload['shift_id'])->lockForUpdate()->firstOrFail();
                if ($shift->status !== PharmacyShift::STATUS_OPEN) {
                    throw ValidationException::withMessages(['shift_id' => ['Selected shift is closed.']]);
                }
            } else {
                $shift = PharmacyShift::query()->where('branch_id', $branchId)->where('status', PharmacyShift::STATUS_OPEN)->latest('id')->first();
                if (! $shift && $requireOpenShift) {
                    throw ValidationException::withMessages(['shift' => ['Open a pharmacy shift before starting sales.']]);
                }
            }

            $prescription = ! empty($payload['prescription_id'])
                ? Prescription::query()->with(['items', 'patient.insurances.provider', 'doctor', 'encounter.department'])->lockForUpdate()->findOrFail((int) $payload['prescription_id'])
                : null;

            if ($prescription && in_array($prescription->status, [Prescription::STATUS_CANCELLED, Prescription::STATUS_DISPENSED], true)) {
                throw ValidationException::withMessages(['prescription_id' => ['This prescription cannot be dispensed again.']]);
            }

            $patientId = $payload['patient_id'] ?? $prescription?->patient_id ?? null;
            $itemsInput = $payload['items'] ?? [];

            if ($prescription && empty($payload['items'])) {
                $itemsInput = $prescription->items()
                    ->where('status', '!=', PrescriptionItem::STATUS_CANCELLED)
                    ->get()
                    ->map(fn (PrescriptionItem $item) => [
                        'prescription_item_id' => $item->id,
                        'medication_id' => $item->medication_id,
                        'quantity' => $item->remaining_quantity,
                    ])
                    ->filter(fn (array $row) => $row['quantity'] > 0)
                    ->values()
                    ->all();
            }

            if ($itemsInput === []) {
                throw ValidationException::withMessages(['items' => ['At least one sale item is required.']]);
            }

            $insurance = $this->resolveInsurance($patientId, $prescription?->insurance_provider_id ?? null, $payload['insurance_provider_id'] ?? null);
            $provider = $insurance['provider'];
            $coveragePercent = (float) ($payload['coverage_percent'] ?? $insurance['coverage_percent']);
            $coveragePercent = max(0, min(100, $coveragePercent));

            $subtotal = 0;
            $discountTotal = 0;
            $taxTotal = 0;
            $total = 0;
            $insuranceAmount = 0;
            $cogs = 0;
            $prepared = [];

            foreach ($itemsInput as $row) {
                $medication = Medication::query()->lockForUpdate()->findOrFail((int) $row['medication_id']);
                $qty = (float) ($row['quantity'] ?? 0);
                if ($qty <= 0) {
                    continue;
                }

                $prescriptionItem = null;
                if (! empty($row['prescription_item_id'])) {
                    $prescriptionItem = PrescriptionItem::query()->where('prescription_id', $prescription?->id)->lockForUpdate()->findOrFail((int) $row['prescription_item_id']);
                    $alreadyDispensed = (float) Dispense::query()->where('prescription_item_id', $prescriptionItem->id)->sum('quantity');
                    $maxQty = (float) $prescriptionItem->quantity - $alreadyDispensed;
                    if ($qty > $maxQty + 0.0001) {
                        throw ValidationException::withMessages(['items' => ['Cannot dispense more than remaining quantity for '.$medication->name_ar.'.']]);
                    }
                }

                $allocations = $this->inventory->consume(
                    $branchId,
                    $warehouse->id,
                    $medication->id,
                    $qty,
                    $prescription ? 'dispense_out' : 'sale_out',
                    $prescription ? 'PRESCRIPTION' : 'PHARMACY_SALE',
                    $prescription?->id,
                    $actor->id,
                    isset($row['batch_id']) && $row['batch_id'] ? (int) $row['batch_id'] : null,
                    (bool) ($payload['allow_expired'] ?? false),
                    (bool) ($payload['allow_negative_stock'] ?? false),
                    $row['notes'] ?? null
                );

                $unitPrice = isset($row['unit_price']) && $row['unit_price'] !== null && $row['unit_price'] !== ''
                    ? (float) $row['unit_price']
                    : (float) $medication->effective_sale_price;
                $discount = (float) ($row['discount_amount'] ?? 0);
                $tax = (float) ($row['tax_amount'] ?? 0);
                $lineTotal = round(max(0, ($unitPrice * $qty) - $discount + $tax), 2);

                $lineCoverage = $this->lineCoveragePercent($medication->id, $provider?->id, $coveragePercent);
                if (isset($row['covered'])) {
                    $lineCoverage = (bool) $row['covered'] ? $lineCoverage : 0;
                }
                $coveredAmount = round($lineTotal * ($lineCoverage / 100), 2);
                $patientShare = round($lineTotal - $coveredAmount, 2);

                $subtotal += $unitPrice * $qty;
                $discountTotal += $discount;
                $taxTotal += $tax;
                $total += $lineTotal;
                $insuranceAmount += $coveredAmount;

                foreach ($allocations as $allocation) {
                    $cogs += (float) $allocation['quantity'] * (float) $allocation['batch']->purchase_price;
                }

                $prepared[] = [
                    'medication_id' => $medication->id,
                    'prescription_item_id' => $prescriptionItem?->id,
                    'batch_id' => $allocations[0]['batch']->id ?? null,
                    'quantity' => $qty,
                    'unit_price' => $unitPrice,
                    'discount_amount' => $discount,
                    'tax_amount' => $tax,
                    'line_total' => $lineTotal,
                    'insurance_covered' => $coveredAmount,
                    'patient_share' => $patientShare,
                ];
            }

            if ($prepared === []) {
                throw ValidationException::withMessages(['items' => ['No dispensable items.']]);
            }

            $total = round($total, 2);
            $insuranceAmount = min($total, round($insuranceAmount, 2));
            $patientAmount = round($total - $insuranceAmount, 2);
            $paidAmount = round((float) ($payload['paid_amount'] ?? $patientAmount), 2);
            if ($paidAmount < 0 || $paidAmount > $patientAmount + 0.01) {
                $paidAmount = $patientAmount;
            }
            $dueAmount = round(max(0, $patientAmount - $paidAmount), 2);
            $method = (string) ($payload['payment_method'] ?? 'cash');

            $sale = PharmacySale::create([
                'sale_number' => $this->sequences->next('pharmacy_sale', 'PSL', 6),
                'branch_id' => $branchId,
                'warehouse_id' => $warehouse->id,
                'shift_id' => $shift?->id,
                'patient_id' => $patientId,
                'prescription_id' => $prescription?->id,
                'doctor_id' => $payload['doctor_id'] ?? $prescription?->doctor_id ?? null,
                'insurance_provider_id' => $provider?->id,
                'sale_type' => $prescription ? PharmacySale::TYPE_PRESCRIPTION : PharmacySale::TYPE_WALK_IN,
                'status' => 'completed',
                'subtotal' => round($subtotal, 2),
                'discount_total' => round($discountTotal, 2),
                'tax_total' => round($taxTotal, 2),
                'total' => $total,
                'insurance_amount' => $insuranceAmount,
                'patient_amount' => $patientAmount,
                'paid_amount' => $paidAmount,
                'due_amount' => $dueAmount,
                'payment_method' => $method,
                'notes' => $payload['notes'] ?? null,
                'sold_by' => $actor->id,
                'sold_at' => now(),
            ]);

            foreach ($prepared as $item) {
                $saleItem = $sale->items()->create($item);
                if ($saleItem->prescription_item_id) {
                    $rxItem = PrescriptionItem::query()->lockForUpdate()->findOrFail($saleItem->prescription_item_id);
                    $rxItem->increment('dispensed_quantity', $saleItem->quantity);
                    $remaining = (float) $rxItem->quantity - (float) $rxItem->dispensed_quantity;
                    $rxItem->update([
                        'status' => $remaining <= 0.0001 ? PrescriptionItem::STATUS_DISPENSED : PrescriptionItem::STATUS_PARTIAL,
                        'unit_price' => $saleItem->unit_price,
                        'dispense_notes' => $payload['dispense_notes'] ?? $rxItem->dispense_notes,
                    ]);

                    Dispense::create([
                        'prescription_id' => $prescription->id,
                        'prescription_item_id' => $rxItem->id,
                        'medication_id' => $saleItem->medication_id,
                        'quantity' => $saleItem->quantity,
                        'unit_price' => $saleItem->unit_price,
                        'total_price' => $saleItem->line_total,
                        'dispensed_by' => $actor->id,
                        'dispensed_at' => now(),
                    ]);
                }
            }

            if ($paidAmount > 0) {
                $sale->payments()->create([
                    'method' => $method,
                    'amount' => $paidAmount,
                    'reference' => $payload['payment_reference'] ?? null,
                    'paid_at' => now(),
                    'received_by' => $actor->id,
                ]);
            }

            if ($prescription) {
                $this->refreshPrescriptionStatus($prescription, $payload['dispense_notes'] ?? null);
            }

            $this->accounting->postSale(
                $sale->id, $sale->sale_number, $total, round($cogs, 2),
                $paidAmount, $insuranceAmount, $dueAmount, $method, $actor->id
            );
            $this->audit->log('pharmacy.sale.created', $sale, [], $sale->getAttributes(), 'Pharmacy sale '.$sale->sale_number, $actor->id);

            return $sale->load(['items.medication', 'payments', 'prescription.patient', 'prescription.doctor']);
        });
    }

    private function refreshPrescriptionStatus(Prescription $prescription, ?string $dispenseNotes = null): void
    {
        $items = $prescription->items()->get();
        $pending = $items->contains(fn (PrescriptionItem $i) => $i->dispensed_quantity < $i->quantity && $i->status !== PrescriptionItem::STATUS_CANCELLED);
        $dispensedAny = $items->contains(fn (PrescriptionItem $i) => $i->dispensed_quantity > 0);

        $prescription->update([
            'status' => $pending ? ($dispensedAny ? Prescription::STATUS_PARTIAL : Prescription::STATUS_PENDING) : Prescription::STATUS_DISPENSED,
            'dispensed_at' => $pending ? null : now(),
            'dispensed_by' => $pending ? null : auth()->id(),
            'sent_to_pharmacy_at' => $prescription->sent_to_pharmacy_at ?? now(),
            'pharmacist_notes' => $dispenseNotes ?? $prescription->pharmacist_notes,
        ]);
    }

    /**
     * @return array{provider: ?\App\Domains\Insurance\Models\InsuranceProvider, coverage_percent: float}
     */
    public function resolveInsurance(?int $patientId, ?int $prescriptionProviderId = null, ?int $overrideProviderId = null): array
    {
        $providerId = $overrideProviderId ?: $prescriptionProviderId;
        if (! $providerId && $patientId) {
            $policy = PatientInsurance::query()
                ->with('provider')
                ->where('patient_id', $patientId)
                ->where('status', 'active')
                ->where(function ($q) {
                    $q->whereNull('valid_from')->orWhere('valid_from', '<=', today());
                })
                ->where(function ($q) {
                    $q->whereNull('valid_to')->orWhere('valid_to', '>=', today());
                })
                ->orderByDesc('id')
                ->first();
            if ($policy) {
                $providerId = $policy->insurance_provider_id;
            }
        }

        if (! $providerId) {
            return ['provider' => null, 'coverage_percent' => 0];
        }

        $provider = \App\Domains\Insurance\Models\InsuranceProvider::query()->find($providerId);
        if (! $provider) {
            return ['provider' => null, 'coverage_percent' => 0];
        }

        $contract = InsuranceContract::query()
            ->where('insurance_provider_id', $provider->id)
            ->where('status', 'active')
            ->orderByDesc('id')
            ->first();

        $percent = (float) ($contract->company_share_percent ?? $provider->company_share_percent ?? 0);

        return ['provider' => $provider, 'coverage_percent' => max(0, min(100, $percent))];
    }

    private function lineCoveragePercent(int $medicationId, ?int $providerId, float $defaultPercent): float
    {
        if (! $providerId || $defaultPercent <= 0) {
            return 0;
        }

        $contract = InsuranceContract::query()
            ->where('insurance_provider_id', $providerId)
            ->where('status', 'active')
            ->orderByDesc('id')
            ->first();

        if (! $contract) {
            return $defaultPercent;
        }

        $covered = InsuranceContractService::query()
            ->where('insurance_contract_id', $contract->id)
            ->where('category', 'pharmacy')
            ->where('item_id', $medicationId)
            ->first();

        if (! $covered) {
            return 0;
        }

        return (float) ($covered->company_share_percent ?? $defaultPercent);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function createReturn(array $payload, User $actor): PharmacySaleReturn
    {
        return DB::transaction(function () use ($payload, $actor) {
            $sale = PharmacySale::query()->with('items')->lockForUpdate()->findOrFail((int) $payload['pharmacy_sale_id']);
            $shiftId = $payload['shift_id'] ?? $sale->shift_id;
            $warehouseId = $sale->warehouse_id ?: $this->inventory->defaultWarehouse($sale->branch_id)->id;

            $totalAmount = 0;
            $insuranceAmount = 0;
            $patientAmount = 0;
            $cogs = 0;
            $lines = [];

            foreach ($payload['items'] as $row) {
                $saleItem = $sale->items()->lockForUpdate()->findOrFail((int) $row['pharmacy_sale_item_id']);
                $qty = (float) ($row['quantity'] ?? 0);
                $maxQty = (float) $saleItem->quantity - (float) $saleItem->returned_quantity;
                if ($qty <= 0 || $qty > $maxQty + 0.0001) {
                    throw ValidationException::withMessages(['items' => ['Invalid return quantity for '.$saleItem->medication?->name_ar.'.']]);
                }

                $condition = $row['condition'] ?? 'good';
                $restock = (bool) ($row['restock'] ?? ($condition === 'good'));
                if ($condition !== 'good') {
                    $restock = false;
                }

                $ratio = $qty / max(0.0001, (float) $saleItem->quantity);
                $lineTotal = round((float) $saleItem->line_total * $ratio, 2);
                $ins = round((float) $saleItem->insurance_covered * $ratio, 2);
                $pat = round($lineTotal - $ins, 2);

                $totalAmount += $lineTotal;
                $insuranceAmount += $ins;
                $patientAmount += $pat;

                $saleItem->increment('returned_quantity', $qty);

                if ($restock) {
                    $batch = $saleItem->medication_batch_id
                        ? \App\Domains\Pharmacy\Models\MedicationBatch::query()->find($saleItem->medication_batch_id)
                        : null;
                    $expired = $batch && $batch->expires_at && $batch->expires_at->isPast();
                    if ($expired) {
                        $restock = false;
                    } else {
                        if (! $batch) {
                            $batch = $this->inventory->upsertBatch($saleItem->medication_id, $warehouseId, 'RET-'.$sale->sale_number, $qty, 0, (float) $saleItem->unit_price);
                        }
                        $batch->increment('quantity_on_hand', $qty);
                        $unitCost = (float) $batch->purchase_price;
                        $cogs += $unitCost * $qty;
                        $this->inventory->recordMovement([
                            'branch_id' => $sale->branch_id, 'warehouse_id' => $warehouseId,
                            'medication_id' => $saleItem->medication_id, 'medication_batch_id' => $batch->id,
                            'movement_type' => 'return_in', 'quantity' => $qty,
                            'unit_cost' => $unitCost, 'unit_price' => $saleItem->unit_price,
                            'reference_type' => 'PHARMACY_SALE_RETURN', 'notes' => $payload['reason'] ?? null,
                            'performed_by' => $actor->id,
                        ]);
                    }
                }

                $lines[] = [
                    'pharmacy_sale_item_id' => $saleItem->id,
                    'medication_id' => $saleItem->medication_id,
                    'medication_batch_id' => $restock ? ($batch->id ?? null) : $saleItem->medication_batch_id,
                    'quantity' => $qty,
                    'restock' => $restock,
                    'condition' => $condition,
                    'line_total' => $lineTotal,
                ];
            }

            $return = PharmacySaleReturn::create([
                'return_number' => $this->sequences->next('pharmacy_return', 'PRT', 6),
                'pharmacy_sale_id' => $sale->id,
                'branch_id' => $sale->branch_id,
                'shift_id' => $shiftId,
                'total_amount' => round($totalAmount, 2),
                'insurance_amount' => round($insuranceAmount, 2),
                'patient_amount' => round($patientAmount, 2),
                'reason' => $payload['reason'] ?? null,
                'status' => 'completed',
                'returned_by' => $actor->id,
                'returned_at' => now(),
            ]);

            foreach ($lines as $line) {
                $return->items()->create($line);
            }

            $allReturned = $sale->items()->get()->every(fn (PharmacySaleItem $i) => $i->returned_quantity >= $i->quantity - 0.0001);
            $sale->update(['status' => $allReturned ? 'returned' : 'partial_return']);

            $this->accounting->postSaleReturn(
                $return->id, $return->return_number, round($patientAmount, 2),
                round($insuranceAmount, 2), round($cogs, 2), $sale->payment_method ?? 'cash', $actor->id
            );
            $this->audit->log('pharmacy.sale_return.created', $return, [], $return->getAttributes(), 'Pharmacy sale return '.$return->return_number, $actor->id);

            return $return->load(['items.medication', 'sale']);
        });
    }
}
