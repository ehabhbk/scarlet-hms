<?php

namespace App\Http\Controllers\Api\V1;

use App\Domains\Pharmacy\Models\GoodsReceipt;
use App\Domains\Pharmacy\Models\PurchaseOrder;
use App\Domains\Pharmacy\Models\Supplier;
use App\Domains\Pharmacy\Models\SupplierPayment;
use App\Domains\Pharmacy\Services\PharmacyProcurementService;
use App\Http\Controllers\Controller;
use App\Support\Audit\AuditLogger;
use App\Support\Http\ApiResponse;
use App\Support\Sequences\SequenceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PharmacyProcurementController extends Controller
{
    public function __construct(
        private readonly PharmacyProcurementService $procurement,
        private readonly SequenceService $sequences,
        private readonly AuditLogger $audit,
    ) {}

    public function suppliers(Request $request): JsonResponse
    {
        $query = Supplier::query();
        if ($search = $request->string('search')->toString()) {
            $like = '%'.$search.'%';
            $query->where(fn ($q) => $q->where('name', 'like', $like)->orWhere('code', 'like', $like)->orWhere('phone', 'like', $like));
        }
        if ($request->has('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        $suppliers = $query->orderBy('name')->paginate(min(max($request->integer('per_page', 25), 5), 100));

        return ApiResponse::paginated($suppliers, $suppliers);
    }

    public function storeSupplier(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:40', 'unique:suppliers,code'],
            'name' => ['required', 'string', 'max:255'],
            'contact_person' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'email', 'max:255'],
            'address' => ['nullable', 'string'],
            'tax_number' => ['nullable', 'string', 'max:60'],
            'opening_balance' => ['nullable', 'numeric', 'min:0'],
            'is_active' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string'],
        ]);

        $supplier = Supplier::create($data);
        $this->audit->log('pharmacy.supplier.created', $supplier, [], $supplier->getAttributes(), 'Supplier created');

        return ApiResponse::created($supplier, 'Supplier created.');
    }

    public function updateSupplier(Request $request, Supplier $supplier): JsonResponse
    {
        $old = $supplier->getAttributes();
        $data = $request->validate([
            'code' => ['sometimes', 'string', 'max:40', 'unique:suppliers,code,'.$supplier->id],
            'name' => ['sometimes', 'string', 'max:255'],
            'contact_person' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'email', 'max:255'],
            'address' => ['nullable', 'string'],
            'tax_number' => ['nullable', 'string', 'max:60'],
            'opening_balance' => ['nullable', 'numeric', 'min:0'],
            'is_active' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string'],
        ]);
        $supplier->update($data);
        $this->audit->log('pharmacy.supplier.updated', $supplier, $old, $supplier->getChanges(), 'Supplier updated');

        return ApiResponse::success($supplier, 'Supplier updated.');
    }

    public function orders(Request $request): JsonResponse
    {
        $query = PurchaseOrder::query()->with(['supplier:id,name,code', 'items.medication:id,code,name_ar,name_en']);
        if ($status = $request->string('status')->toString()) {
            $query->where('status', $status);
        }
        if ($supplierId = $request->integer('supplier_id')) {
            $query->where('supplier_id', $supplierId);
        }
        if ($branchId = $request->integer('branch_id')) {
            $query->where('branch_id', $branchId);
        }
        $orders = $query->orderByDesc('id')->paginate(min(max($request->integer('per_page', 20), 5), 100));

        return ApiResponse::paginated($orders, $orders);
    }

    public function storeOrder(Request $request): JsonResponse
    {
        $this->validateOrderPayload($request);
        $order = $this->procurement->createOrder($request->all(), $request->user());
        $this->audit->log('pharmacy.purchase_order.created', $order, [], $order->getAttributes(), 'Purchase order '.$order->po_number);

        return ApiResponse::created($order, 'Purchase order created.');
    }

    public function approveOrder(PurchaseOrder $purchaseOrder): JsonResponse
    {
        $order = $this->procurement->approve($purchaseOrder->id, request()->user());
        $this->audit->log('pharmacy.purchase_order.approved', $order, [], ['status' => $order->status], 'Purchase order approved');

        return ApiResponse::success($order, 'Purchase order approved.');
    }

    public function cancelOrder(PurchaseOrder $purchaseOrder): JsonResponse
    {
        if ($purchaseOrder->status === PurchaseOrder::STATUS_RECEIVED) {
            return ApiResponse::error('Received purchase order cannot be cancelled.', 422);
        }
        $purchaseOrder->update(['status' => PurchaseOrder::STATUS_CANCELLED]);
        $this->audit->log('pharmacy.purchase_order.cancelled', $purchaseOrder, [], ['status' => PurchaseOrder::STATUS_CANCELLED], 'Purchase order cancelled');

        return ApiResponse::success($purchaseOrder, 'Purchase order cancelled.');
    }

    public function receipts(Request $request): JsonResponse
    {
        $query = GoodsReceipt::query()->with(['supplier:id,name,code', 'items.medication:id,code,name_ar,name_en', 'items.batch:id,batch_number,expires_at']);
        if ($supplierId = $request->integer('supplier_id')) {
            $query->where('supplier_id', $supplierId);
        }
        if ($branchId = $request->integer('branch_id')) {
            $query->where('branch_id', $branchId);
        }
        if ($from = $request->string('date_from')->toString()) {
            $query->whereDate('received_at', '>=', $from);
        }
        if ($to = $request->string('date_to')->toString()) {
            $query->whereDate('received_at', '<=', $to);
        }
        $receipts = $query->orderByDesc('id')->paginate(min(max($request->integer('per_page', 20), 5), 100));

        return ApiResponse::paginated($receipts, $receipts);
    }

    public function storeReceipt(Request $request): JsonResponse
    {
        $this->validateReceiptPayload($request);
        $receipt = $this->procurement->receive($request->all(), $request->user());
        $this->audit->log('pharmacy.goods_receipt.created', $receipt, [], $receipt->getAttributes(), 'Goods receipt '.$receipt->grn_number);

        return ApiResponse::created($receipt, 'Goods receipt recorded.');
    }

    public function supplierPayments(Request $request): JsonResponse
    {
        $query = SupplierPayment::query()->with('supplier:id,name,code');
        if ($supplierId = $request->integer('supplier_id')) {
            $query->where('supplier_id', $supplierId);
        }
        if ($receiptId = $request->integer('goods_receipt_id')) {
            $query->where('goods_receipt_id', $receiptId);
        }
        $payments = $query->orderByDesc('id')->paginate(min(max($request->integer('per_page', 25), 5), 100));

        return ApiResponse::paginated($payments, $payments);
    }

    public function storeSupplierPayment(Request $request): JsonResponse
    {
        $data = $request->validate([
            'supplier_id' => ['nullable', 'integer', 'exists:suppliers,id'],
            'goods_receipt_id' => ['nullable', 'integer', 'exists:goods_receipts,id'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'method' => ['nullable', 'string', 'max:30'],
            'reference' => ['nullable', 'string', 'max:80'],
            'notes' => ['nullable', 'string'],
        ]);
        $payment = $this->procurement->paySupplier($data, $request->user());
        $this->audit->log('pharmacy.supplier_payment.created', $payment, [], $payment->getAttributes(), 'Supplier payment');

        return ApiResponse::created($payment, 'Supplier payment recorded.');
    }

    private function validateOrderPayload(Request $request): void
    {
        $request->validate([
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'warehouse_id' => ['nullable', 'integer', 'exists:pharmacy_warehouses,id'],
            'supplier_id' => ['required', 'integer', 'exists:suppliers,id'],
            'ordered_at' => ['nullable', 'date'],
            'expected_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.medication_id' => ['required', 'integer', 'exists:medications,id'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.001'],
            'items.*.unit_cost' => ['nullable', 'numeric', 'min:0'],
            'items.*.discount_amount' => ['nullable', 'numeric', 'min:0'],
            'items.*.tax_amount' => ['nullable', 'numeric', 'min:0'],
        ]);
    }

    private function validateReceiptPayload(Request $request): void
    {
        $request->validate([
            'purchase_order_id' => ['nullable', 'integer', 'exists:purchase_orders,id'],
            'supplier_id' => ['required_without:purchase_order_id', 'nullable', 'integer', 'exists:suppliers,id'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'warehouse_id' => ['nullable', 'integer', 'exists:pharmacy_warehouses,id'],
            'invoice_number' => ['nullable', 'string', 'max:60'],
            'received_at' => ['nullable', 'date'],
            'payment_type' => ['nullable', 'in:cash,card,bank,bank_transfer,credit'],
            'paid_amount' => ['nullable', 'numeric', 'min:0'],
            'payment_reference' => ['nullable', 'string', 'max:80'],
            'notes' => ['nullable', 'string'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.purchase_order_item_id' => ['nullable', 'integer', 'exists:purchase_order_items,id'],
            'items.*.medication_id' => ['required', 'integer', 'exists:medications,id'],
            'items.*.batch_number' => ['nullable', 'string', 'max:80'],
            'items.*.manufactured_at' => ['nullable', 'date'],
            'items.*.expires_at' => ['nullable', 'date'],
            'items.*.quantity' => ['required', 'numeric', 'min:0'],
            'items.*.free_quantity' => ['nullable', 'numeric', 'min:0'],
            'items.*.unit_cost' => ['nullable', 'numeric', 'min:0'],
            'items.*.sale_price' => ['nullable', 'numeric', 'min:0'],
            'items.*.discount_amount' => ['nullable', 'numeric', 'min:0'],
            'items.*.tax_amount' => ['nullable', 'numeric', 'min:0'],
        ]);
    }
}
