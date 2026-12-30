<?php

namespace App\Http\Controllers\Api\V1;

use App\Domains\Pharmacy\Models\GoodsReceipt;
use App\Domains\Pharmacy\Models\Medication;
use App\Domains\Pharmacy\Models\MedicationBatch;
use App\Domains\Pharmacy\Models\PharmacySale;
use App\Domains\Pharmacy\Models\PharmacySaleReturn;
use App\Domains\Pharmacy\Models\Prescription;
use App\Domains\Pharmacy\Models\StockMovement;
use App\Http\Controllers\Controller;
use App\Support\Http\ApiResponse;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PharmacyReportController extends Controller
{
    public function dashboard(Request $request): JsonResponse
    {
        $branchId = $request->integer('branch_id') ?: $request->user()->branch_id;
        $from = $request->string('date_from')->toString() ?: today()->toDateString();
        $to = $request->string('date_to')->toString() ?: today()->toDateString();

        $sales = PharmacySale::query()->where('branch_id', $branchId)->whereBetween('sold_at', [$from.' 00:00:00', $to.' 23:59:59']);
        $returns = PharmacySaleReturn::query()->where('branch_id', $branchId)->whereBetween('returned_at', [$from.' 00:00:00', $to.' 23:59:59']);
        $receipts = GoodsReceipt::query()->where('branch_id', $branchId)->whereBetween('received_at', [$from, $to]);

        $totals = (clone $sales)->selectRaw(
            'COUNT(*) as count, COALESCE(SUM(total),0) as total, COALESCE(SUM(insurance_amount),0) as insurance_amount, COALESCE(SUM(patient_amount),0) as patient_amount, COALESCE(SUM(paid_amount),0) as paid_amount'
        )->first();
        $returnTotals = (clone $returns)->selectRaw('COUNT(*) as count, COALESCE(SUM(total_amount),0) as total')->first();

        $expiringSoon = MedicationBatch::query()->whereHas('warehouse', fn ($q) => $q->where('branch_id', $branchId))
            ->where('quantity_on_hand', '>', 0)->whereNotNull('expires_at')
            ->where('expires_at', '>=', today())->where('expires_at', '<=', today()->addDays(90))->count();
        $expired = MedicationBatch::query()->whereHas('warehouse', fn ($q) => $q->where('branch_id', $branchId))
            ->where('quantity_on_hand', '>', 0)->whereNotNull('expires_at')->where('expires_at', '<', today())->count();
        $lowStock = Medication::query()->where('is_active', true)
            ->whereColumn('stock_quantity', '<=', DB::raw('GREATEST(reorder_level, min_stock)'))->count();

        $pendingPrescriptions = Prescription::query()->where('branch_id', $branchId)
            ->whereIn('status', [Prescription::STATUS_PENDING, Prescription::STATUS_PARTIAL])->count();

        return ApiResponse::success([
            'period' => ['from' => $from, 'to' => $to],
            'sales' => [
                'count' => (int) $totals->count,
                'total' => round((float) $totals->total, 2),
                'insurance_amount' => round((float) $totals->insurance_amount, 2),
                'patient_amount' => round((float) $totals->patient_amount, 2),
                'paid_amount' => round((float) $totals->paid_amount, 2),
            ],
            'returns' => ['count' => (int) $returnTotals->count, 'total' => round((float) $returnTotals->total, 2)],
            'purchases' => [
                'count' => (clone $receipts)->count(),
                'total' => round((float) (clone $receipts)->sum('total'), 2),
                'due' => round((float) (clone $receipts)->sum('due_amount'), 2),
            ],
            'alerts' => ['expiring_90_days' => $expiringSoon, 'expired' => $expired, 'low_stock' => $lowStock],
            'pending_prescriptions' => $pendingPrescriptions,
            'top_medications' => $this->topMedications($branchId, $from, $to),
            'daily_sales' => $this->dailySales($branchId, $from, $to),
        ]);
    }

    public function analytics(Request $request): JsonResponse
    {
        $branchId = $request->integer('branch_id') ?: $request->user()->branch_id;
        $from = $request->string('date_from')->toString() ?: today()->subDays(30)->toDateString();
        $to = $request->string('date_to')->toString() ?: today()->toDateString();
        $type = $request->string('type', 'sales')->toString();

        $data = match ($type) {
            'inventory' => $this->inventoryReport($branchId),
            'purchases' => $this->purchasesReport($branchId, $from, $to),
            'movements' => $this->movementsReport($branchId, $from, $to),
            'prescriptions' => $this->prescriptionsReport($branchId, $from, $to),
            default => [
                'daily_sales' => $this->dailySales($branchId, $from, $to),
                'top_medications' => $this->topMedications($branchId, $from, $to),
                'insurance_split' => $this->insuranceSplit($branchId, $from, $to),
            ],
        };

        return ApiResponse::success(['type' => $type, 'from' => $from, 'to' => $to, 'data' => $data]);
    }

    public function export(Request $request)
    {
        $request->validate([
            'type' => ['nullable', 'in:sales,inventory,purchases,movements,prescriptions'],
            'format' => ['nullable', 'in:csv,pdf'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
        ]);

        $branchId = $request->integer('branch_id') ?: $request->user()->branch_id;
        $from = $request->string('date_from')->toString() ?: today()->subDays(30)->toDateString();
        $to = $request->string('date_to')->toString() ?: today()->toDateString();
        $type = $request->string('type', 'sales')->toString();
        $format = $request->string('format', 'csv')->toString();

        [$headers, $rows] = match ($type) {
            'inventory' => $this->exportInventory($branchId),
            'purchases' => $this->exportPurchases($branchId, $from, $to),
            'movements' => $this->exportMovements($branchId, $from, $to),
            'prescriptions' => $this->exportPrescriptions($branchId, $from, $to),
            default => $this->exportSales($branchId, $from, $to),
        };

        if ($format === 'pdf') {
            $html = '<h1>Scarlet HMS - Pharmacy '.$type.' report</h1>'
                .'<p>Period: '.e($from).' to '.e($to).'</p>'
                .'<table border="1" cellpadding="5" cellspacing="0"><thead><tr>';
            foreach ($headers as $header) {
                $html .= '<th>'.e($header).'</th>';
            }
            $html .= '</tr></thead><tbody>';
            foreach (array_slice($rows, 0, 500) as $row) {
                $html .= '<tr>';
                foreach ($row as $cell) {
                    $html .= '<td>'.e((string) $cell).'</td>';
                }
                $html .= '</tr>';
            }
            $html .= '</tbody></table>';

            return Pdf::loadHTML($html)->download('pharmacy-'.$type.'-'.now()->format('Y-m-d').'.pdf');
        }

        $csv = "\xEF\xBB\xBF";
        $csv .= implode(',', array_map(fn ($h) => '"'.str_replace('"', '""', (string) $h).'"', $headers))."\r\n";
        foreach ($rows as $row) {
            $csv .= implode(',', array_map(fn ($v) => '"'.str_replace('"', '""', (string) $v).'"', $row))."\r\n";
        }

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="pharmacy-'.$type.'-'.now()->format('Y-m-d').'.csv"',
        ]);
    }

    /** @return array<int, array<string, mixed>> */
    private function dailySales(int $branchId, string $from, string $to): array
    {
        return PharmacySale::query()->where('branch_id', $branchId)
            ->whereBetween('sold_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->selectRaw('DATE(sold_at) as day, COUNT(*) as sales_count, SUM(total) as total, SUM(insurance_amount) as insurance_amount')
            ->groupByRaw('DATE(sold_at)')->orderBy('day')->get()->toArray();
    }

    /** @return array<int, array<string, mixed>> */
    private function topMedications(int $branchId, string $from, string $to): array
    {
        return DB::table('pharmacy_sale_items')
            ->join('pharmacy_sales', 'pharmacy_sales.id', '=', 'pharmacy_sale_items.pharmacy_sale_id')
            ->join('medications', 'medications.id', '=', 'pharmacy_sale_items.medication_id')
            ->where('pharmacy_sales.branch_id', $branchId)
            ->whereBetween('pharmacy_sales.sold_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->select('medications.id', 'medications.code', 'medications.name_ar', 'medications.name_en')
            ->selectRaw('SUM(pharmacy_sale_items.quantity) as quantity, SUM(pharmacy_sale_items.line_total) as revenue')
            ->groupBy('medications.id', 'medications.code', 'medications.name_ar', 'medications.name_en')
            ->orderByDesc('quantity')->limit(15)->get()->toArray();
    }

    /** @return array<int, array<string, mixed>> */
    private function insuranceSplit(int $branchId, string $from, string $to): array
    {
        return DB::table('pharmacy_sales')
            ->leftJoin('insurance_providers', 'insurance_providers.id', '=', 'pharmacy_sales.insurance_provider_id')
            ->where('pharmacy_sales.branch_id', $branchId)
            ->whereBetween('pharmacy_sales.sold_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->select('insurance_providers.name as provider')
            ->selectRaw('COUNT(*) as sales_count, SUM(pharmacy_sales.total) as total, SUM(pharmacy_sales.insurance_amount) as insurance_amount, SUM(pharmacy_sales.patient_amount) as patient_amount')
            ->groupBy('insurance_providers.id', 'insurance_providers.name')->get()->toArray();
    }

    /** @return array<string, mixed> */
    private function inventoryReport(int $branchId): array
    {
        $batches = MedicationBatch::query()->with(['medication:id,code,name_ar,name_en,min_stock,reorder_level', 'warehouse:id,name_ar'])
            ->whereHas('warehouse', fn ($q) => $q->where('branch_id', $branchId))->get();

        return [
            'batches_count' => $batches->count(),
            'total_quantity' => round($batches->sum('quantity_on_hand'), 3),
            'cost_value' => round($batches->sum(fn ($b) => $b->quantity_on_hand * $b->purchase_price), 2),
            'sale_value' => round($batches->sum(fn ($b) => $b->quantity_on_hand * $b->sale_price), 2),
            'expired_value' => round($batches->filter(fn ($b) => $b->is_expired)->sum(fn ($b) => $b->quantity_on_hand * $b->purchase_price), 2),
        ];
    }

    /** @return array<string, mixed> */
    private function purchasesReport(int $branchId, string $from, string $to): array
    {
        $receipts = GoodsReceipt::query()->with('supplier:id,name')
            ->where('branch_id', $branchId)->whereBetween('received_at', [$from, $to])->get();

        return [
            'count' => $receipts->count(),
            'total' => round($receipts->sum('total'), 2),
            'paid' => round($receipts->sum('paid_amount'), 2),
            'due' => round($receipts->sum('due_amount'), 2),
            'suppliers' => $receipts->groupBy('supplier_id')->map(fn ($rows) => [
                'supplier' => $rows->first()->supplier?->name,
                'count' => $rows->count(),
                'total' => round($rows->sum('total'), 2),
                'due' => round($rows->sum('due_amount'), 2),
            ])->values(),
        ];
    }

    /** @return array<string, mixed> */
    private function movementsReport(int $branchId, string $from, string $to): array
    {
        $movements = StockMovement::query()->where('branch_id', $branchId)
            ->whereBetween('occurred_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->selectRaw('movement_type, COUNT(*) as count, SUM(quantity) as quantity')
            ->groupBy('movement_type')->get();

        return ['by_type' => $movements];
    }

    /** @return array<string, mixed> */
    private function prescriptionsReport(int $branchId, string $from, string $to): array
    {
        $rows = Prescription::query()->where('branch_id', $branchId)
            ->whereBetween('created_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->selectRaw('status, COUNT(*) as count')->groupBy('status')->get();

        return ['by_status' => $rows];
    }

    /** @return array{0: array<int, string>, 1: array<int, array<int, mixed>>} */
    private function exportSales(int $branchId, string $from, string $to): array
    {
        $sales = PharmacySale::query()->with(['patient:id,mrn,first_name_ar,last_name_ar', 'insuranceProvider:id,name'])
            ->where('branch_id', $branchId)->whereBetween('sold_at', [$from.' 00:00:00', $to.' 23:59:59'])->orderBy('sold_at')->get();

        $rows = $sales->map(fn ($s) => [
            $s->sale_number, $s->sold_at->format('Y-m-d H:i'), $s->sale_type,
            $s->patient?->mrn, $s->patient?->first_name_ar.' '.$s->patient?->last_name_ar,
            $s->insuranceProvider?->name, $s->total, $s->insurance_amount, $s->patient_amount,
            $s->paid_amount, $s->due_amount, $s->payment_method,
        ])->all();

        return [['Sale #', 'Date', 'Type', 'MRN', 'Patient', 'Insurance', 'Total', 'Insurance Amount', 'Patient Amount', 'Paid', 'Due', 'Method'], $rows];
    }

    /** @return array{0: array<int, string>, 1: array<int, array<int, mixed>>} */
    private function exportInventory(int $branchId): array
    {
        $batches = MedicationBatch::query()->with(['medication:id,code,name_ar,name_en', 'warehouse:id,name_ar'])
            ->whereHas('warehouse', fn ($q) => $q->where('branch_id', $branchId))->orderBy('expires_at')->get();

        $rows = $batches->map(fn ($b) => [
            $b->medication?->code, $b->medication?->name_ar, $b->warehouse?->name_ar,
            $b->batch_number, $b->expires_at?->toDateString(), $b->quantity_on_hand,
            $b->purchase_price, $b->sale_price, round($b->quantity_on_hand * $b->purchase_price, 2),
        ])->all();

        return [['Code', 'Medication', 'Warehouse', 'Batch', 'Expiry', 'Qty', 'Cost', 'Price', 'Cost Value'], $rows];
    }

    /** @return array{0: array<int, string>, 1: array<int, array<int, mixed>>} */
    private function exportPurchases(int $branchId, string $from, string $to): array
    {
        $receipts = GoodsReceipt::query()->with('supplier:id,name')
            ->where('branch_id', $branchId)->whereBetween('received_at', [$from, $to])->orderBy('received_at')->get();

        $rows = $receipts->map(fn ($r) => [
            $r->grn_number, $r->received_at?->toDateString(), $r->supplier?->name,
            $r->invoice_number, $r->total, $r->paid_amount, $r->due_amount, $r->payment_type,
        ])->all();

        return [['GRN', 'Date', 'Supplier', 'Invoice', 'Total', 'Paid', 'Due', 'Payment Type'], $rows];
    }

    /** @return array{0: array<int, string>, 1: array<int, array<int, mixed>>} */
    private function exportMovements(int $branchId, string $from, string $to): array
    {
        $movements = StockMovement::query()->with(['medication:id,code,name_ar', 'batch:id,batch_number'])
            ->where('branch_id', $branchId)->whereBetween('occurred_at', [$from.' 00:00:00', $to.' 23:59:59'])->orderBy('occurred_at')->get();

        $rows = $movements->map(fn ($m) => [
            $m->occurred_at->format('Y-m-d H:i'), $m->medication?->code, $m->medication?->name_ar,
            $m->batch?->batch_number, $m->movement_type, $m->quantity, $m->unit_cost, $m->notes,
        ])->all();

        return [['Date', 'Code', 'Medication', 'Batch', 'Type', 'Quantity', 'Unit Cost', 'Notes'], $rows];
    }

    /** @return array{0: array<int, string>, 1: array<int, array<int, mixed>>} */
    private function exportPrescriptions(int $branchId, string $from, string $to): array
    {
        $prescriptions = Prescription::query()->with(['patient:id,mrn,first_name_ar,last_name_ar', 'doctor:id,name'])
            ->where('branch_id', $branchId)->whereBetween('created_at', [$from.' 00:00:00', $to.' 23:59:59'])->orderBy('created_at')->get();

        $rows = $prescriptions->map(fn ($p) => [
            $p->prescription_number, $p->created_at->format('Y-m-d H:i'),
            $p->patient?->mrn, $p->patient?->first_name_ar.' '.$p->patient?->last_name_ar,
            $p->doctor?->name, $p->status,
        ])->all();

        return [['Rx #', 'Date', 'MRN', 'Patient', 'Doctor', 'Status'], $rows];
    }
}
