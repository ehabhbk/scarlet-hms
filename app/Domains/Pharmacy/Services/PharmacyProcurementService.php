<?php

namespace App\Domains\Pharmacy\Services;

use App\Domains\Identity\Models\User;
use App\Domains\Pharmacy\Models\GoodsReceipt;
use App\Domains\Pharmacy\Models\GoodsReceiptItem;
use App\Domains\Pharmacy\Models\Medication;
use App\Domains\Pharmacy\Models\PurchaseOrder;
use App\Domains\Pharmacy\Models\Supplier;
use App\Domains\Pharmacy\Models\SupplierPayment;
use App\Domains\Pharmacy\Models\PharmacyWarehouse;
use App\Support\Sequences\SequenceService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PharmacyProcurementService
{
    public function __construct(
        private readonly SequenceService $sequences,
        private readonly PharmacyInventoryService $inventory,
        private readonly PharmacyAccountingService $accounting,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function createOrder(array $payload, User $actor): PurchaseOrder
    {
        return DB::transaction(function () use ($payload, $actor) {
            $branchId = (int) ($payload['branch_id'] ?: $actor->branch_id);
            $warehouse = ! empty($payload['warehouse_id'])
                ? PharmacyWarehouse::query()->findOrFail((int) $payload['warehouse_id'])
                : $this->inventory->defaultWarehouse($branchId);
            Supplier::query()->findOrFail((int) $payload['supplier_id']);

            $subtotal = 0;
            $taxTotal = 0;
            $discountTotal = 0;
            $lines = [];

            foreach ($payload['items'] as $row) {
                $medication = Medication::query()->findOrFail((int) $row['medication_id']);
                $qty = (float) $row['quantity'];
                if ($qty <= 0) {
                    throw ValidationException::withMessages(['items' => ['Order quantity must be greater than zero.']]);
                }
                $cost = (float) ($row['unit_cost'] ?? $medication->purchase_price);
                $discount = (float) ($row['discount_amount'] ?? 0);
                $tax = (float) ($row['tax_amount'] ?? 0);
                $lineTotal = round(($cost * $qty) - $discount + $tax, 2);
                $subtotal += $cost * $qty;
                $discountTotal += $discount;
                $taxTotal += $tax;
                $lines[] = [
                    'medication_id' => $medication->id,
                    'quantity' => $qty,
                    'unit_cost' => $cost,
                    'discount_amount' => $discount,
                    'tax_amount' => $tax,
                    'line_total' => $lineTotal,
                ];
            }

            $order = PurchaseOrder::create([
                'po_number' => $this->sequences->next('pharmacy_po', 'PO', 6),
                'branch_id' => $branchId,
                'warehouse_id' => $warehouse->id,
                'supplier_id' => (int) $payload['supplier_id'],
                'status' => PurchaseOrder::STATUS_DRAFT,
                'ordered_at' => $payload['ordered_at'] ?? today(),
                'expected_at' => $payload['expected_at'] ?? null,
                'subtotal' => round($subtotal, 2),
                'discount_total' => round($discountTotal, 2),
                'tax_total' => round($taxTotal, 2),
                'total' => round($subtotal - $discountTotal + $taxTotal, 2),
                'notes' => $payload['notes'] ?? null,
                'created_by' => $actor->id,
            ]);

            foreach ($lines as $line) {
                $order->items()->create($line);
            }

            return $order->load(['supplier', 'items.medication']);
        });
    }

    public function approve(int $orderId, User $actor): PurchaseOrder
    {
        return DB::transaction(function () use ($orderId, $actor) {
            $order = PurchaseOrder::query()->lockForUpdate()->findOrFail($orderId);
            if ($order->status !== PurchaseOrder::STATUS_DRAFT) {
                throw ValidationException::withMessages(['status' => ['Only draft purchase orders can be approved.']]);
            }
            $order->update(['status' => PurchaseOrder::STATUS_APPROVED, 'approved_by' => $actor->id]);

            return $order->load(['supplier', 'items.medication']);
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function receive(array $payload, User $actor): GoodsReceipt
    {
        return DB::transaction(function () use ($payload, $actor) {
            $order = ! empty($payload['purchase_order_id'])
                ? PurchaseOrder::query()->with('items')->lockForUpdate()->findOrFail((int) $payload['purchase_order_id'])
                : null;

            if ($order && in_array($order->status, [PurchaseOrder::STATUS_CANCELLED, PurchaseOrder::STATUS_RECEIVED], true)) {
                throw ValidationException::withMessages(['purchase_order_id' => ['This purchase order cannot be received.']]);
            }

            $supplierId = $payload['supplier_id'] ?? $order?->supplier_id;
            if (! $supplierId) {
                throw ValidationException::withMessages(['supplier_id' => ['A supplier is required for a direct goods receipt.']]);
            }
            $supplier = Supplier::query()->findOrFail((int) $supplierId);
            $branchId = (int) ($payload['branch_id'] ?? $order?->branch_id ?? $actor->branch_id);
            $warehouse = ! empty($payload['warehouse_id'])
                ? PharmacyWarehouse::query()->findOrFail((int) $payload['warehouse_id'])
                : ($order?->warehouse_id
                    ? PharmacyWarehouse::query()->findOrFail($order->warehouse_id)
                    : $this->inventory->defaultWarehouse($branchId));

            $subtotal = 0;
            $discountTotal = 0;
            $taxTotal = 0;
            $total = 0;
            $prepared = [];

            foreach ($payload['items'] as $row) {
                $medication = Medication::query()->lockForUpdate()->findOrFail((int) $row['medication_id']);
                $quantity = (float) ($row['quantity'] ?? 0);
                $free = (float) ($row['free_quantity'] ?? 0);
                $cost = (float) ($row['unit_cost'] ?? $medication->purchase_price);
                $salePrice = (float) ($row['sale_price'] ?? ($medication->effective_sale_price ?: $cost));
                $discount = (float) ($row['discount_amount'] ?? 0);
                $tax = (float) ($row['tax_amount'] ?? 0);
                $lineTotal = round(($cost * ($quantity + $free)) - $discount + $tax, 2);
                $batchNumber = (string) ($row['batch_number'] ?? 'NB-'.now()->format('Ymd'));
                $expiresAt = $row['expires_at'] ?? null;

                if ($expiresAt && now()->parse($expiresAt)->isPast()) {
                    throw ValidationException::withMessages(['items' => ['Cannot receive expired batch for '.$medication->name_ar.'.']]);
                }

                $poItemId = null;
                if ($order && ! empty($row['purchase_order_item_id'])) {
                    $poItem = $order->items()->lockForUpdate()->findOrFail((int) $row['purchase_order_item_id']);
                    $poItemId = $poItem->id;
                    $remaining = (float) $poItem->quantity - (float) $poItem->received_quantity;
                    if ($quantity > $remaining + 0.0001) {
                        throw ValidationException::withMessages(['items' => ['Received quantity exceeds remaining quantity on PO for '.$medication->name_ar.'.']]);
                    }
                    $poItem->increment('received_quantity', $quantity);
                }

                $receivedQty = $quantity + $free;
                if ($receivedQty > 0) {
                    $this->inventory->receive(
                        $branchId, $warehouse->id, $medication->id, $receivedQty,
                        $batchNumber, $expiresAt, $cost, $salePrice,
                        'PHARMACY_GRN', null, $actor->id, $row['manufactured_at'] ?? null,
                        'استلام بضاعة من '.$supplier->name
                    );
                }

                $subtotal += $cost * $receivedQty;
                $discountTotal += $discount;
                $taxTotal += $tax;
                $total += $lineTotal;

                $prepared[] = [
                    'purchase_order_item_id' => $poItemId,
                    'medication_id' => $medication->id,
                    'batch_number' => $batchNumber,
                    'expires_at' => $expiresAt,
                    'quantity' => $quantity,
                    'free_quantity' => $free,
                    'unit_cost' => $cost,
                    'sale_price' => $salePrice,
                    'discount_amount' => $discount,
                    'tax_amount' => $tax,
                    'line_total' => $lineTotal,
                ];
            }

            if ($prepared === []) {
                throw ValidationException::withMessages(['items' => ['At least one receipt item is required.']]);
            }

            $total = round($total, 2);
            $paid = round((float) ($payload['paid_amount'] ?? 0), 2);
            if ($paid > $total + 0.01) {
                $paid = $total;
            }
            $due = round(max(0, $total - $paid), 2);
            $method = (string) ($payload['payment_type'] ?? ($due > 0 ? 'credit' : 'cash'));

            $receipt = GoodsReceipt::create([
                'grn_number' => $this->sequences->next('pharmacy_grn', 'GRN', 6),
                'purchase_order_id' => $order?->id,
                'supplier_id' => $supplier->id,
                'branch_id' => $branchId,
                'warehouse_id' => $warehouse->id,
                'invoice_number' => $payload['invoice_number'] ?? null,
                'received_at' => $payload['received_at'] ?? today(),
                'payment_type' => $method,
                'status' => 'received',
                'subtotal' => round($subtotal, 2),
                'discount_total' => round($discountTotal, 2),
                'tax_total' => round($taxTotal, 2),
                'total' => $total,
                'paid_amount' => $paid,
                'due_amount' => $due,
                'notes' => $payload['notes'] ?? null,
                'received_by' => $actor->id,
            ]);

            foreach ($prepared as $line) {
                $saved = $receipt->items()->create($line);
                $batch = $this->inventory->upsertBatch(
                    $line['medication_id'], $warehouse->id, $line['batch_number'], 0,
                    $line['unit_cost'], $line['sale_price'], $line['expires_at']
                );
                $saved->update(['medication_batch_id' => $batch->id]);
            }

            if ($paid > 0) {
                $payment = SupplierPayment::create([
                    'supplier_id' => $supplier->id,
                    'goods_receipt_id' => $receipt->id,
                    'amount' => $paid,
                    'method' => $method === 'credit' ? 'cash' : $method,
                    'reference' => $payload['payment_reference'] ?? null,
                    'paid_at' => now(),
                    'paid_by' => $actor->id,
                ]);
                $this->accounting->postSupplierPayment($payment->id, $paid, $payment->method, $actor->id);
            }

            if ($order) {
                $freshItems = $order->items()->get();
                $allReceived = $freshItems->every(fn ($item) => (float) $item->received_quantity >= (float) $item->quantity - 0.0001);
                $anyReceived = $freshItems->contains(fn ($item) => (float) $item->received_quantity > 0);
                $order->update(['status' => $allReceived ? PurchaseOrder::STATUS_RECEIVED : ($anyReceived ? PurchaseOrder::STATUS_PARTIAL : PurchaseOrder::STATUS_APPROVED)]);
            }

            $this->accounting->postPurchase($receipt->id, $receipt->grn_number, $total, $paid, $method === 'credit' ? 'cash' : $method, $actor->id);

            return $receipt->load(['supplier', 'items.medication']);
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function paySupplier(array $payload, User $actor): SupplierPayment
    {
        return DB::transaction(function () use ($payload, $actor) {
            $receipt = ! empty($payload['goods_receipt_id'])
                ? GoodsReceipt::query()->lockForUpdate()->findOrFail((int) $payload['goods_receipt_id'])
                : null;
            $supplier = Supplier::query()->findOrFail((int) ($payload['supplier_id'] ?? $receipt?->supplier_id));
            $amount = round((float) $payload['amount'], 2);
            if ($amount <= 0) {
                throw ValidationException::withMessages(['amount' => ['Payment amount must be greater than zero.']]);
            }

            if ($receipt) {
                $max = max(0, round((float) $receipt->due_amount, 2));
                if ($amount > $max + 0.01) {
                    throw ValidationException::withMessages(['amount' => ['Payment exceeds outstanding due amount.']]);
                }
                $receipt->increment('paid_amount', $amount);
                $receipt->decrement('due_amount', $amount);
                if ((float) $receipt->due_amount <= 0.01) {
                    $receipt->update(['status' => 'paid']);
                }
            }

            $payment = SupplierPayment::create([
                'supplier_id' => $supplier->id,
                'goods_receipt_id' => $receipt?->id,
                'amount' => $amount,
                'method' => $payload['method'] ?? 'cash',
                'reference' => $payload['reference'] ?? null,
                'paid_at' => now(),
                'paid_by' => $actor->id,
                'notes' => $payload['notes'] ?? null,
            ]);

            $this->accounting->postSupplierPayment($payment->id, $amount, $payment->method, $actor->id);

            return $payment;
        });
    }
}
