<?php

namespace App\Http\Controllers\Api\V1;

use App\Domains\Dashboard\Services\DashboardService;
use App\Domains\Identity\Models\User;
use App\Domains\Reception\Models\ReceptionVisit;
use App\Domains\Reception\Models\ReceptionVisitItem;
use App\Domains\Services\Models\Service;
use App\Http\Controllers\Controller;
use App\Support\Http\ApiResponse;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReportController extends Controller
{
    public function __construct(private readonly DashboardService $dashboardService) {}

    public function commissions(Request $request): JsonResponse
    {
        $rows = DB::table('invoices')
            ->join('encounters', 'encounters.id', '=', 'invoices.encounter_id')
            ->join('users', 'users.id', '=', 'encounters.doctor_id')
            ->select('users.id', 'users.name', DB::raw('SUM(invoices.paid) as revenue'), DB::raw('COUNT(invoices.id) as invoices'))
            ->where('invoices.status', '!=', 'cancelled')
            ->groupBy('users.id', 'users.name')
            ->get();

        return ApiResponse::success($rows);
    }

    public function departmentStats(Request $request): JsonResponse
    {
        [$from, $to, $branchId] = $this->range($request);

        $rows = DB::table('reception_visits as rv')
            ->leftJoin('departments as d', 'd.id', '=', 'rv.department_id')
            ->whereNotNull('rv.department_id')
            ->when($branchId, fn ($q) => $q->where('rv.branch_id', $branchId))
            ->when($from, fn ($q) => $q->whereDate('rv.created_at', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('rv.created_at', '<=', $to))
            ->groupBy('rv.department_id', 'd.name_ar', 'd.name_en')
            ->selectRaw('rv.department_id as id, d.name_ar, d.name_en')
            ->selectRaw('COUNT(DISTINCT rv.id) as visits_count')
            ->selectRaw('COUNT(DISTINCT rv.patient_id) as patients_count')
            ->selectRaw('COALESCE(SUM(rv.amount),0) as gross')
            ->selectRaw('COALESCE(SUM(rv.discount_amount),0) as discount')
            ->selectRaw('COALESCE(SUM(rv.patient_amount),0) as patient_amount')
            ->selectRaw('COALESCE(SUM(rv.insurance_company_amount),0) as insurance_amount')
            ->selectRaw('COALESCE(SUM(rv.amount - rv.discount_amount),0) as net')
            ->orderByDesc('net')
            ->get();

        $totals = [
            'visits_count' => (int) $rows->sum('visits_count'),
            'patients_count' => (int) $rows->sum('patients_count'),
            'gross' => round((float) $rows->sum('gross'), 2),
            'discount' => round((float) $rows->sum('discount'), 2),
            'patient_amount' => round((float) $rows->sum('patient_amount'), 2),
            'insurance_amount' => round((float) $rows->sum('insurance_amount'), 2),
            'net' => round((float) $rows->sum('net'), 2),
        ];

        return ApiResponse::success(['rows' => $rows, 'totals' => $totals, 'from' => $from, 'to' => $to]);
    }

    public function serviceStats(Request $request): JsonResponse
    {
        [$from, $to, $branchId] = $this->range($request);
        $serviceId = $request->integer('service_id') ?: null;

        $rows = DB::table('reception_visit_items as rvi')
            ->join('reception_visits as rv', 'rv.id', '=', 'rvi.reception_visit_id')
            ->leftJoin('services as s', function ($join) {
                $join->on('s.id', '=', 'rvi.reference_id')->where('rvi.type', '=', ReceptionVisitItem::TYPE_SERVICE);
            })
            ->where('rvi.type', ReceptionVisitItem::TYPE_SERVICE)
            ->when($branchId, fn ($q) => $q->where('rv.branch_id', $branchId))
            ->when($from, fn ($q) => $q->whereDate('rv.created_at', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('rv.created_at', '<=', $to))
            ->when($serviceId, fn ($q) => $q->where('rvi.reference_id', $serviceId))
            ->groupBy('rvi.reference_id', 'rvi.code', 'rvi.name_ar', 'rvi.name_en', 's.category')
            ->selectRaw('rvi.reference_id as id, rvi.code, rvi.name_ar, rvi.name_en, s.category')
            ->selectRaw('COALESCE(SUM(rvi.quantity), COUNT(rvi.id)) as count')
            ->selectRaw('COALESCE(SUM(rvi.price * rvi.quantity),0) as gross')
            ->selectRaw('COALESCE(SUM(rvi.discount_amount),0) as discount')
            ->selectRaw('COALESCE(SUM(rvi.net_price),0) as net')
            ->selectRaw('COALESCE(SUM(rvi.patient_amount),0) as patient_amount')
            ->selectRaw('COALESCE(SUM(rvi.insurance_amount),0) as insurance_amount')
            ->orderByDesc('count')
            ->get();

        $totals = [
            'count' => (int) $rows->sum('count'),
            'gross' => round((float) $rows->sum('gross'), 2),
            'discount' => round((float) $rows->sum('discount'), 2),
            'net' => round((float) $rows->sum('net'), 2),
            'patient_amount' => round((float) $rows->sum('patient_amount'), 2),
            'insurance_amount' => round((float) $rows->sum('insurance_amount'), 2),
        ];

        return ApiResponse::success(['rows' => $rows, 'totals' => $totals, 'from' => $from, 'to' => $to]);
    }

    public function radiologyStats(Request $request): JsonResponse
    {
        [$from, $to, $branchId] = $this->range($request);
        $modality = $request->string('modality')->toString() ?: null;
        $status = $request->string('status')->toString() ?: null;

        $baseOrders = DB::table('radiology_orders as ro')
            ->leftJoin('radiology_studies as rs', 'rs.id', '=', 'ro.radiology_study_id')
            ->when($branchId, fn ($q) => $q->where('ro.branch_id', $branchId))
            ->when($from, fn ($q) => $q->whereDate('ro.created_at', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('ro.created_at', '<=', $to))
            ->when($modality, fn ($q) => $q->where(function($qq) use ($modality){ $qq->where('ro.modality', $modality)->orWhere('rs.name_ar', $modality)->orWhere('rs.name_en', $modality); }))
            ->when($status, fn ($q) => $q->where('ro.status', $status));

        $totals = (clone $baseOrders)
            ->selectRaw('COUNT(*) as total_orders')
            ->selectRaw('COUNT(DISTINCT ro.patient_id) as patients_count')
            ->selectRaw("SUM(CASE WHEN ro.status = 'ordered' THEN 1 ELSE 0 END) as ordered")
            ->selectRaw("SUM(CASE WHEN ro.status = 'result_received' THEN 1 ELSE 0 END) as result_received")
            ->selectRaw("SUM(CASE WHEN ro.status = 'completed' THEN 1 ELSE 0 END) as completed")
            ->selectRaw("SUM(CASE WHEN ro.status = 'cancelled' THEN 1 ELSE 0 END) as cancelled")
            ->first();

        $amounts = DB::table('reception_visit_items as rvi')
            ->join('reception_visits as rv', 'rv.id', '=', 'rvi.reception_visit_id')
            ->leftJoin('radiology_orders as ro', function ($j) { $j->on('ro.id', '=', 'rvi.reference_id'); })
            ->leftJoin('radiology_studies as rs', 'rs.id', '=', 'ro.radiology_study_id')
            ->where('rvi.type', 'radiology')
            ->when($branchId, fn ($q) => $q->where('rv.branch_id', $branchId))
            ->when($from, fn ($q) => $q->whereDate('rv.created_at', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('rv.created_at', '<=', $to))
            ->when($modality, fn ($q) => $q->where(function($qq) use ($modality){ $qq->where('ro.modality', $modality)->orWhere('rs.name_ar', $modality)->orWhere('rvi.name_ar', $modality); }))
            ->when($status, fn ($q) => $q->where('ro.status', $status))
            ->selectRaw('COALESCE(SUM(rvi.net_price),0) as total_income')
            ->first();

        $rows = (clone $baseOrders)
            ->groupBy('ro.modality', 'rs.name_ar', 'rs.name_en')
            ->selectRaw("COALESCE(ro.modality, rs.name_ar, '—') as modality")
            ->selectRaw('MAX(rs.name_ar) as name_ar, MAX(rs.name_en) as name_en')
            ->selectRaw('COUNT(ro.id) as total_orders')
            ->selectRaw('COUNT(DISTINCT ro.patient_id) as patients_count')
            ->selectRaw("SUM(CASE WHEN ro.status = 'ordered' THEN 1 ELSE 0 END) as ordered")
            ->selectRaw("SUM(CASE WHEN ro.status = 'result_received' THEN 1 ELSE 0 END) as result_received")
            ->selectRaw("SUM(CASE WHEN ro.status = 'completed' THEN 1 ELSE 0 END) as completed")
            ->selectRaw("SUM(CASE WHEN ro.status = 'cancelled' THEN 1 ELSE 0 END) as cancelled")
            ->orderByDesc('total_orders')
            ->get();

        $totalsArr = (array) $totals;
        $totalsArr['total_income'] = round((float) ($amounts->total_income ?? 0), 2);

        return ApiResponse::success(['rows' => $rows, 'totals' => $totalsArr, 'from' => $from, 'to' => $to]);
    }

    public function labStats(Request $request): JsonResponse
    {
        [$from, $to, $branchId] = $this->range($request);
        $labTestId = $request->integer('lab_test_id') ?: null;

        $base = DB::table('lab_orders as lo')
            ->when($branchId, fn ($q) => $q->where('lo.branch_id', $branchId))
            ->when($from, fn ($q) => $q->whereDate('lo.created_at', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('lo.created_at', '<=', $to));

        $totals = (clone $base)
            ->selectRaw('COUNT(*) as total_orders')
            ->selectRaw("SUM(CASE WHEN lo.status = 'ordered' THEN 1 ELSE 0 END) as ordered")
            ->selectRaw("SUM(CASE WHEN lo.status = 'in_progress' THEN 1 ELSE 0 END) as in_progress")
            ->selectRaw("SUM(CASE WHEN lo.status = 'completed' THEN 1 ELSE 0 END) as completed")
            ->selectRaw("SUM(CASE WHEN lo.status = 'cancelled' THEN 1 ELSE 0 END) as cancelled")
            ->selectRaw('COUNT(DISTINCT lo.patient_id) as patients_count')
            ->first();

        $income = DB::table('reception_visit_items as rvi')
            ->join('reception_visits as rv', 'rv.id', '=', 'rvi.reception_visit_id')
            ->where('rvi.type', 'lab')
            ->when($branchId, fn ($q) => $q->where('rv.branch_id', $branchId))
            ->when($from, fn ($q) => $q->whereDate('rv.created_at', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('rv.created_at', '<=', $to))
            ->when($labTestId, fn ($q) => $q->where('rvi.reference_id', $labTestId))
            ->selectRaw('COALESCE(SUM(rvi.net_price),0) as total_income')
            ->selectRaw('COALESCE(SUM(rvi.quantity), COUNT(rvi.id)) as items_count')
            ->first();

        $byTest = DB::table('lab_order_items as loi')
            ->join('lab_orders as lo', 'lo.id', '=', 'loi.lab_order_id')
            ->leftJoin('lab_tests as lt', 'lt.id', '=', 'loi.lab_test_id')
            ->when($branchId, fn ($q) => $q->where('lo.branch_id', $branchId))
            ->when($from, fn ($q) => $q->whereDate('lo.created_at', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('lo.created_at', '<=', $to))
            ->when($labTestId, fn ($q) => $q->where('loi.lab_test_id', $labTestId))
            ->groupBy('loi.lab_test_id', 'lt.name_ar', 'lt.name_en', 'lt.code', 'lt.price')
            ->selectRaw('loi.lab_test_id as id, lt.code, lt.name_ar, lt.name_en, lt.price as test_price')
            ->selectRaw('COUNT(loi.id) as orders_count')
            ->selectRaw('COUNT(DISTINCT lo.patient_id) as patients_count')
            ->selectRaw("SUM(CASE WHEN loi.status = 'completed' THEN 1 ELSE 0 END) as completed")
            ->selectRaw("SUM(CASE WHEN loi.status != 'completed' THEN 1 ELSE 0 END) as pending")
            ->orderByDesc('orders_count')
            ->limit(200)
            ->get();

        $incomeByTest = DB::table('reception_visit_items as rvi')
            ->join('reception_visits as rv', 'rv.id', '=', 'rvi.reception_visit_id')
            ->where('rvi.type', 'lab')
            ->when($branchId, fn ($q) => $q->where('rv.branch_id', $branchId))
            ->when($from, fn ($q) => $q->whereDate('rv.created_at', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('rv.created_at', '<=', $to))
            ->when($labTestId, fn ($q) => $q->where('rvi.reference_id', $labTestId))
            ->groupBy('rvi.reference_id')
            ->selectRaw('rvi.reference_id as id, COALESCE(SUM(rvi.net_price),0) as total_income')
            ->pluck('total_income', 'id');

        $rows = $byTest->map(function ($r) use ($incomeByTest) {
            $arr = (array) $r;
            $arr['test_price'] = round((float) ($arr['test_price'] ?? 0), 2);
            $arr['total_income'] = round((float) ($incomeByTest[$r->id] ?? 0), 2);
            $arr['total'] = $arr['total_income'];
            return $arr;
        })->values();

        $totalsArr = (array) $totals;
        $totalsArr['total_income'] = round((float) ($income->total_income ?? 0), 2);
        $totalsArr['items_count'] = (int) ($income->items_count ?? 0);

        return ApiResponse::success(['rows' => $rows, 'totals' => $totalsArr, 'from' => $from, 'to' => $to]);
    }

    public function staffStats(Request $request): JsonResponse
    {
        [$from, $to, $branchId] = $this->range($request);
        $staffId = $request->integer('staff_id') ?: null;

        $visits = ReceptionVisit::query()
            ->with(['items'])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($from, fn ($q) => $q->whereDate('created_at', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('created_at', '<=', $to))
            ->get(['id', 'patient_id', 'insurance_provider_id', 'insurance_company_amount']);

        $serviceIds = $visits->flatMap(fn ($v) => $v->items->where('type', ReceptionVisitItem::TYPE_SERVICE)->pluck('reference_id'))
            ->filter()->unique()->values()->all();
        $services = $serviceIds ? Service::query()->with('entitlements')->whereIn('id', $serviceIds)->get()->keyBy('id') : collect();

        $staffTotals = [];
        foreach ($visits as $visit) {
            $insuredVisit = $visit->insurance_provider_id !== null || (float) $visit->insurance_company_amount > 0;
            foreach ($visit->items as $item) {
                if ($item->type !== ReceptionVisitItem::TYPE_SERVICE) continue;
                $net = round((float) $item->net_price, 2);
                if ($net <= 0) continue;
                $service = $item->reference_id ? $services->get((int) $item->reference_id) : null;
                $insured = $insuredVisit || (float) $item->insurance_amount > 0;
                $dues = $service ? $this->serviceEntitlements($service, $net, $insured) : ['doctor' => $net, 'nurse' => $net];

                $doctorId = !empty($item->doctor_id) ? (int) $item->doctor_id : null;
                $nurseIds = array_values(array_unique(array_filter(array_map('intval', array_merge($item->nurse_ids ?? [], $item->nurse_id ? [$item->nurse_id] : [])))));

                if ($doctorId && (!$staffId || $staffId === $doctorId)) {
                    $staffTotals[$doctorId]['role'] = 'doctor';
                    $staffTotals[$doctorId]['entitlement'] = ($staffTotals[$doctorId]['entitlement'] ?? 0) + $dues['doctor'];
                    $staffTotals[$doctorId]['total_income'] = ($staffTotals[$doctorId]['total_income'] ?? 0) + $net;
                    $staffTotals[$doctorId]['services_count'] = ($staffTotals[$doctorId]['services_count'] ?? 0) + 1;
                    $staffTotals[$doctorId]['patients'][$visit->patient_id] = true;
                }
                if ($nurseIds) {
                    $share = round($dues['nurse'] / count($nurseIds), 2);
                    $incomeShare = round($net / count($nurseIds), 2);
                    foreach ($nurseIds as $nid) {
                        if ($staffId && $staffId !== $nid) continue;
                        $staffTotals[$nid]['role'] = $staffTotals[$nid]['role'] ?? 'nurse';
                        $staffTotals[$nid]['entitlement'] = ($staffTotals[$nid]['entitlement'] ?? 0) + $share;
                        $staffTotals[$nid]['total_income'] = ($staffTotals[$nid]['total_income'] ?? 0) + $incomeShare;
                        $staffTotals[$nid]['services_count'] = ($staffTotals[$nid]['services_count'] ?? 0) + 1;
                        $staffTotals[$nid]['patients'][$visit->patient_id] = true;
                    }
                }
            }
        }

        $users = $staffTotals
            ? User::query()
                ->with('roles:id,name')
                ->whereIn('id', array_keys($staffTotals))
                ->get(['id', 'name', 'username', 'staff_type', 'specialty'])
                ->keyBy('id')
            : collect();

        $clinicalRoles = ['doctor', 'medical_director', 'nurse', 'metron'];
        $rows = collect($staffTotals)->map(function ($v, $id) use ($users, $clinicalRoles) {
            $u = $users->get($id);

            // Only clinical staff belong in this entitlement report; an
            // administrative account is never a doctor/nurse by itself.
            $isClinical = $u
                && (in_array($u->staff_type, ['doctor', 'nurse'], true)
                    || $u->roles->whereIn('name', $clinicalRoles)->isNotEmpty());
            if (! $isClinical) {
                return null;
            }

            $totalIncome = round((float) ($v['total_income'] ?? 0), 2);
            $entitlement = round((float) ($v['entitlement'] ?? 0), 2);
            return [
                'id' => (int) $id,
                'name' => $u->name ?? $u->username ?? '—',
                'role' => $v['role'] ?? 'doctor',
                'staff_type' => $u->staff_type ?? null,
                'specialty' => $u->specialty ?? null,
                'patients_count' => count($v['patients'] ?? []),
                'services_count' => (int) ($v['services_count'] ?? 0),
                'total_income' => $totalIncome,
                'entitlement' => $entitlement,
                'net' => round($totalIncome - $entitlement, 2),
            ];
        })->filter()->sortByDesc('entitlement')->values();

        $totals = [
            'patients_count' => (int) $rows->sum('patients_count'),
            'services_count' => (int) $rows->sum('services_count'),
            'total_income' => round((float) $rows->sum('total_income'), 2),
            'entitlement' => round((float) $rows->sum('entitlement'), 2),
            'net' => round((float) $rows->sum('net'), 2),
            'doctors' => (int) $rows->where('role', 'doctor')->count(),
            'nurses' => (int) $rows->where('role', 'nurse')->count(),
        ];

        return ApiResponse::success(['rows' => $rows, 'totals' => $totals, 'from' => $from, 'to' => $to]);
    }

    public function insuranceStats(Request $request): JsonResponse
    {
        [$from, $to, $branchId] = $this->range($request);

        $rows = DB::table('reception_visits as rv')
            ->join('insurance_providers as ip', 'ip.id', '=', 'rv.insurance_provider_id')
            ->whereNotNull('rv.insurance_provider_id')
            ->when($branchId, fn ($q) => $q->where('rv.branch_id', $branchId))
            ->when($from, fn ($q) => $q->whereDate('rv.created_at', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('rv.created_at', '<=', $to))
            ->groupBy('rv.insurance_provider_id', 'ip.name', 'ip.code')
            ->selectRaw('rv.insurance_provider_id as id, ip.name, ip.code')
            ->selectRaw('COUNT(DISTINCT rv.id) as visits_count')
            ->selectRaw('COUNT(DISTINCT rv.patient_id) as patients_count')
            ->selectRaw('COALESCE(SUM(rv.amount),0) as gross')
            ->selectRaw('COALESCE(SUM(rv.patient_amount),0) as patient_amount')
            ->selectRaw('COALESCE(SUM(rv.insurance_company_amount),0) as insurance_amount')
            ->orderByDesc('insurance_amount')
            ->get();

        $totals = [
            'visits_count' => (int) $rows->sum('visits_count'),
            'patients_count' => (int) $rows->sum('patients_count'),
            'gross' => round((float) $rows->sum('gross'), 2),
            'patient_amount' => round((float) $rows->sum('patient_amount'), 2),
            'insurance_amount' => round((float) $rows->sum('insurance_amount'), 2),
        ];

        return ApiResponse::success(['rows' => $rows, 'totals' => $totals, 'from' => $from, 'to' => $to]);
    }

    private function range(Request $request): array
    {
        $from = $request->string('from')->toString() ?: null;
        $to = $request->string('to')->toString() ?: null;
        $branchId = $request->integer('branch_id') ?: null;
        return [$from, $to, $branchId];
    }

    /** @return array{doctor: float, nurse: float} */
    private function serviceEntitlements(Service $service, float $net, bool $insured): array
    {
        $rules = $service->relationLoaded('entitlements') ? $service->entitlements : collect();
        $amount = fn (string $mode, float $value): float => round($mode === 'fixed' ? $value : $net * $value / 100, 2);
        $resolve = function (string $type) use ($rules, $service, $insured, $amount): float {
            $rule = $rules->firstWhere('staff_type', $type);
            if ($rule) {
                $mode = $insured && $rule->insured_due_mode ? (string) $rule->insured_due_mode : (string) ($rule->due_mode ?: 'percent');
                $value = $insured && $rule->insured_due_mode ? (float) ($rule->insured_due_value ?? $rule->due_value ?? 0) : (float) ($rule->due_value ?? 0);
                return $amount($mode, $value);
            }
            $mode = $insured && $service->{$type.'_insured_due_mode'} ? (string) $service->{$type.'_insured_due_mode'} : (string) ($service->{$type.'_due_mode'} ?: 'percent');
            $value = $insured && $service->{$type.'_insured_due_mode'} ? (float) ($service->{$type.'_insured_due_value'} ?? $service->{$type.'_due_value'} ?? 100) : (float) ($service->{$type.'_due_value'} ?? 100);
            return $amount($mode, $value);
        };
        return ['doctor' => max(0, $resolve('doctor')), 'nurse' => max(0, $resolve('nurse'))];
    }

    public function export(Request $request)
    {
        $format = $request->string('format', 'csv')->toString();
        $branchId = $request->integer('branch_id') ?: null;
        $summary = $this->dashboardService->summary($request->user(), $branchId);

        $appointmentCounts = DB::table('appointments')
            ->select('status', DB::raw('COUNT(*) as count'))
            ->when($request->string('date')->toString(), fn ($q, $d) => $q->whereDate('scheduled_at', $d))
            ->groupBy('status')
            ->pluck('count', 'status')
            ->toArray();

        $rows = [];
        $rows[] = ['Scarlet HMS Report'];
        $rows[] = ['Generated at', now()->toDateTimeString()];
        $rows[] = [];
        $rows[] = ['Metric', 'Value'];
        $rows[] = ['Total patients', $summary['stats']['total_patients'] ?? 0];
        $rows[] = ['New patients today', $summary['stats']['new_patients_today'] ?? 0];
        $rows[] = ['Appointments today', $summary['stats']['appointments_today'] ?? 0];
        $rows[] = ['Checked in today', $summary['stats']['checked_in_today'] ?? 0];
        $rows[] = ['Completed appointments', $summary['stats']['completed_appointments'] ?? 0];
        $rows[] = ['Waiting now', $summary['stats']['waiting_now'] ?? 0];
        $rows[] = ['In consultation', $summary['stats']['in_consultation'] ?? 0];
        $rows[] = ['Open encounters', $summary['stats']['open_encounters'] ?? 0];
        $rows[] = [];
        $rows[] = ['Appointment status', 'Count'];
        foreach ($appointmentCounts as $status => $count) {
            $rows[] = [$status, $count];
        }
        $rows[] = [];
        $rows[] = ['Department', 'Patient count'];
        foreach ($summary['department_load'] as $row) {
            $rows[] = [$row['name_ar'].' / '.$row['name_en'], $row['count']];
        }

        if ($format === 'pdf') {
            $html = '<h1>Scarlet HMS Report</h1><table border="1" cellpadding="4"><tr><th>Metric</th><th>Value</th></tr>';
            foreach (array_slice($rows, 3, 9) as $row) {
                if (count($row) === 2) {
                    $html .= '<tr><td>'.e($row[0]).'</td><td>'.e($row[1]).'</td></tr>';
                }
            }
            $html .= '</table>';

            $pdf = Pdf::loadHTML($html);

            return $pdf->download('scarlet-report-'.now()->format('Y-m-d').'.pdf');
        }

        $csv = '';
        foreach ($rows as $row) {
            $csv .= implode(',', array_map(fn ($v) => '"'.str_replace('"', '""', (string) $v).'"', $row))."\r\n";
        }

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="scarlet-report-'.now()->format('Y-m-d').'.csv"',
        ]);
    }
}
