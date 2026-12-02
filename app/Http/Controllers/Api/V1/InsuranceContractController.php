<?php

namespace App\Http\Controllers\Api\V1;

use App\Domains\Insurance\Models\InsuranceContract;
use App\Domains\Insurance\Models\InsuranceContractService;
use App\Domains\Insurance\Models\InsuranceProvider;
use App\Domains\Insurance\Models\InsuranceProviderCoverage;
use App\Domains\Laboratory\Models\LabTest;
use App\Domains\Pharmacy\Models\Medication;
use App\Domains\Services\Models\Service;
use App\Http\Controllers\Controller;
use App\Support\Http\ApiResponse;
use App\Support\Sequences\SequenceService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InsuranceContractController extends Controller
{
    private const CATEGORIES = ['service', 'lab', 'radiology', 'pharmacy'];

    public function __construct(private readonly SequenceService $sequences) {}

    public function index(Request $request): JsonResponse
    {
        $contracts = InsuranceContract::query()
            ->with(['provider:id,name,code', 'services'])
            ->when($request->integer('insurance_provider_id'), fn ($query, $providerId) => $query->where('insurance_provider_id', $providerId))
            ->orderByDesc('created_at')
            ->paginate(min(max($request->integer('per_page', 20), 5), 100));

        return ApiResponse::paginated($contracts, $contracts);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'insurance_provider_id' => ['required', 'integer', 'exists:insurance_providers,id'],
            'contract_number' => ['nullable', 'string', 'max:60', 'unique:insurance_contracts,contract_number'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date'],
            'patient_share_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'company_share_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'terms' => ['nullable', 'string'],
            'status' => ['nullable', 'string', 'max:20'],
        ]);

        $provider = InsuranceProvider::query()->findOrFail($data['insurance_provider_id']);
        [$patientShare, $companyShare] = $this->shares(
            $data,
            (float) ($provider->patient_share_percent ?? 0),
            (float) ($provider->company_share_percent ?? 100),
        );

        $contract = InsuranceContract::create([
            'insurance_provider_id' => $provider->id,
            'contract_number' => $data['contract_number'] ?? $this->sequences->next('insurance_contract', 'CNT', 6),
            'start_date' => $data['start_date'] ?? null,
            'end_date' => $data['end_date'] ?? null,
            'patient_share_percent' => $patientShare,
            'company_share_percent' => $companyShare,
            'terms' => $data['terms'] ?? null,
            'status' => $data['status'] ?? 'active',
        ]);

        return ApiResponse::created($contract->load(['provider', 'services']), 'Insurance contract created.');
    }

    public function show(InsuranceContract $contract): JsonResponse
    {
        return ApiResponse::success($contract->load(['provider', 'services']));
    }

    public function addService(Request $request, InsuranceContract $contract): JsonResponse
    {
        $item = $this->makeContractItem($request, $contract);

        return ApiResponse::created($item, 'Contract item added.');
    }

    /**
     * Add a contract item directly from a provider (creates the contract on demand).
     */
    public function addProviderItem(Request $request, InsuranceProvider $provider): JsonResponse
    {
        $contract = InsuranceContract::query()
            ->where('insurance_provider_id', $provider->id)
            ->where('status', 'active')
            ->orderBy('id')
            ->first();

        if (! $contract) {
            $contract = DB::transaction(fn () => InsuranceContract::create([
                'insurance_provider_id' => $provider->id,
                'contract_number' => $this->sequences->next('insurance_contract', 'CNT', 6),
                'start_date' => now()->toDateString(),
                'patient_share_percent' => $provider->patient_share_percent ?? 0,
                'company_share_percent' => $provider->company_share_percent ?? 100,
                'status' => 'active',
            ]));
        }

        $item = $this->makeContractItem($request, $contract);

        return ApiResponse::created($item, 'Contract item added.');
    }

    /**
     * Copy an insurance contract (and its covered services) to another
     * provider, optionally overriding the split percentages or the period.
     */
    public function copy(Request $request, InsuranceProvider $provider): JsonResponse
    {
        $data = $request->validate([
            'contract_id' => ['required', 'integer', 'exists:insurance_contracts,id'],
            'category' => ['nullable', 'in:service,lab,radiology,pharmacy'],
            'patient_share_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'company_share_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'status' => ['nullable', 'string', 'max:20'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date'],
            'terms' => ['nullable', 'string'],
        ]);

        $source = InsuranceContract::query()->with('services')->findOrFail((int) $data['contract_id']);
        $patientShare = isset($data['patient_share_percent'])
            ? round((float) $data['patient_share_percent'], 2)
            : (float) ($source->patient_share_percent ?? 0);
        $companyShare = isset($data['company_share_percent'])
            ? round((float) $data['company_share_percent'], 2)
            : (float) ($source->company_share_percent ?? 100);

        $contract = InsuranceContract::create([
            'insurance_provider_id' => $provider->id,
            'contract_number' => $this->sequences->next('insurance_contract', 'CNT', 6),
            'start_date' => $data['start_date'] ?? $source->start_date,
            'end_date' => $data['end_date'] ?? $source->end_date,
            'patient_share_percent' => $patientShare,
            'company_share_percent' => $companyShare,
            'terms' => $data['terms'] ?? $source->terms,
            'status' => $data['status'] ?? $source->status ?? 'active',
        ]);

        foreach ($source->services as $item) {
            if (! empty($data['category']) && ($item->category ?? 'service') !== $data['category']) {
                continue;
            }
            $contract->services()->create([
                'category' => $item->category,
                'item_id' => $item->item_id,
                'service_code' => $item->service_code,
                'service_name' => $item->service_name,
                'price' => $item->price,
                'patient_share_percent' => $item->patient_share_percent ?? $patientShare,
                'company_share_percent' => $item->company_share_percent ?? $companyShare,
                'requires_approval' => (bool) ($item->requires_approval ?? false),
            ]);
        }

        return ApiResponse::created($contract->load(['provider', 'services']), 'Insurance contract copied.');
    }

    /**
     * Import every catalog item for a category into the provider contract so the
     * officer can adjust price, shares and approval per item afterwards.
     */
    public function import(Request $request, InsuranceProvider $provider): JsonResponse
    {
        $data = $request->validate([
            'category' => ['required', 'in:service,lab,radiology,pharmacy'],
            'patient_share_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'company_share_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'requires_approval' => ['nullable', 'boolean'],
            'replace_existing' => ['nullable', 'boolean'],
        ]);

        $contract = DB::transaction(function () use ($provider, $data) {
            $contract = InsuranceContract::query()
                ->where('insurance_provider_id', $provider->id)
                ->where('status', 'active')
                ->orderBy('id')
                ->first();

            if (! $contract) {
                $contract = InsuranceContract::create([
                    'insurance_provider_id' => $provider->id,
                    'contract_number' => $this->sequences->next('insurance_contract', 'CNT', 6),
                    'start_date' => now()->toDateString(),
                    'patient_share_percent' => $provider->patient_share_percent ?? 0,
                    'company_share_percent' => $provider->company_share_percent ?? 100,
                    'status' => 'active',
                ]);
            }

            $patientShare = isset($data['patient_share_percent'])
                ? round((float) $data['patient_share_percent'], 2)
                : round((float) ($contract->patient_share_percent ?? $provider->patient_share_percent ?? 0), 2);
            $companyShare = isset($data['company_share_percent'])
                ? round((float) $data['company_share_percent'], 2)
                : round((float) ($contract->company_share_percent ?? $provider->company_share_percent ?? 100), 2);

            if (abs(($patientShare + $companyShare) - 100) > 0.01) {
                throw ValidationException::withMessages([
                    'company_share_percent' => ['Patient share and company share must add up to 100%.'],
                ]);
            }

            $category = $data['category'];
            if (! empty($data['replace_existing'])) {
                $contract->services()->where('category', $category)->delete();
            }

            $catalog = $this->catalogItems($category);
            foreach ($catalog as $item) {
                $contract->services()->updateOrCreate(
                    ['category' => $category, 'item_id' => $item['id']],
                    [
                        'service_code' => $item['code'],
                        'service_name' => $item['name'],
                        'price' => $item['price'],
                        'patient_share_percent' => $patientShare,
                        'company_share_percent' => $companyShare,
                        'requires_approval' => (bool) ($data['requires_approval'] ?? false),
                    ],
                );
            }

            return $contract;
        });

        return ApiResponse::success(
            $contract->fresh()->load(['provider', 'services']),
            'Contract catalog imported.'
        );
    }

    /**
     * Export an insurance contract (its covered services) as an Excel/CSV file.
     */
    public function export(Request $request, InsuranceContract $contract)
    {
        $category = $request->query('category');
        $items = $contract->services()
            ->when(in_array($category, self::CATEGORIES, true), fn ($q) => $q->where('category', $category))
            ->orderBy('id')
            ->get();

        $rows = [
            ['contract_number', 'category', 'service_code', 'service_name', 'price', 'patient_share_percent', 'company_share_percent', 'requires_approval'],
        ];
        foreach ($items as $item) {
            $rows[] = [
                (string) $contract->contract_number,
                (string) $item->category,
                (string) ($item->service_code ?? ''),
                (string) ($item->service_name ?? ''),
                (string) $item->price,
                (string) $item->patient_share_percent,
                (string) $item->company_share_percent,
                $item->requires_approval ? '1' : '0',
            ];
        }

        $csv = '';
        foreach ($rows as $row) {
            $csv .= implode(',', array_map(fn ($value) => '"'.str_replace('"', '""', (string) $value).'"', $row))."\r\n";
        }

        $suffix = in_array($category, self::CATEGORIES, true) ? '-'.$category : '';
        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="insurance-contract-'.$contract->contract_number.$suffix.'.csv"',
        ]);
    }

    /**
     * Render (and download) an insurance contract as a PDF file.
     */
    public function pdf(Request $request, InsuranceContract $contract): Response
    {
        $category = $request->query('category');
        $items = $contract->services()
            ->when(in_array($category, self::CATEGORIES, true), fn ($q) => $q->where('category', $category))
            ->orderBy('id')
            ->get();

        $categoryLabels = [
            'service' => 'عقد خدمات',
            'lab' => 'عقد مختبر',
            'radiology' => 'عقد أشعة',
            'pharmacy' => 'عقد صيدلية',
        ];
        $title = $categoryLabels[$category] ?? 'عقد تأمين';
        $providerName = e((string) ($contract->provider?->name ?? ''));

        $html = '<div dir="rtl" style="font-family: DejaVu Sans, sans-serif; font-size:12px;">';
        $html .= '<h2 style="margin:0 0 8px 0;">'.$title.' - '.$providerName.'</h2>';
        $html .= '<p style="margin:0 0 12px 0;">رقم العقد: '.e((string) $contract->contract_number).'</p>';
        $html .= '<table border="1" cellpadding="6" cellspacing="0" width="100%" style="border-collapse:collapse;">';
        $html .= '<thead><tr style="background:#f3f4f6;"><th>الرمز</th><th>العنصر</th><th>السعر</th><th>تحمل المريض %</th><th>تحمل الشركة %</th><th>يتطلب موافقة</th></tr></thead><tbody>';
        foreach ($items as $service) {
            $html .= '<tr>';
            $html .= '<td>'.e((string) ($service->service_code ?? '')).'</td>';
            $html .= '<td>'.e((string) ($service->service_name ?? '')).'</td>';
            $html .= '<td>'.(float) $service->price.'</td>';
            $html .= '<td>'.(float) $service->patient_share_percent.'</td>';
            $html .= '<td>'.(float) $service->company_share_percent.'</td>';
            $html .= '<td>'.($service->requires_approval ? 'نعم' : 'لا').'</td>';
            $html .= '</tr>';
        }
        $html .= '</tbody></table></div>';

        $suffix = in_array($category, self::CATEGORIES, true) ? '-'.$category : '';
        return Pdf::loadHTML($html)->download('insurance-contract-'.$contract->contract_number.$suffix.'.pdf');
    }

    public function updateService(Request $request, InsuranceContractService $service): JsonResponse
    {
        $data = $request->validate([
            'category' => ['sometimes', 'in:service,lab,radiology,pharmacy'],
            'item_id' => ['nullable', 'integer'],
            'service_code' => ['sometimes', 'string', 'max:60'],
            'service_name' => ['sometimes', 'string', 'max:255'],
            'price' => ['sometimes', 'numeric', 'min:0'],
            'patient_share_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'company_share_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'requires_approval' => ['sometimes', 'boolean'],
        ]);

        if (array_key_exists('patient_share_percent', $data) && array_key_exists('company_share_percent', $data)
            && abs(((float) $data['patient_share_percent'] + (float) $data['company_share_percent']) - 100) > 0.01) {
            throw ValidationException::withMessages([
                'company_share_percent' => ['Patient share and company share must add up to 100%.'],
            ]);
        }

        $service->update($data);

        return ApiResponse::success($service->fresh(), 'Contract item updated.');
    }

    public function destroyService(InsuranceContractService $service): JsonResponse
    {
        $service->delete();

        return ApiResponse::success(null, 'Contract item deleted.');
    }

    private function makeContractItem(Request $request, InsuranceContract $contract): InsuranceContractService
    {
        $data = $request->validate([
            'category' => ['required', 'in:service,lab,radiology,pharmacy'],
            'item_id' => ['nullable', 'integer'],
            'service_code' => ['nullable', 'string', 'max:60'],
            'service_name' => ['nullable', 'string', 'max:255'],
            'price' => ['nullable', 'numeric', 'min:0'],
            'patient_share_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'company_share_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'requires_approval' => ['nullable', 'boolean'],
        ]);

        $catalog = $this->resolveCatalogItem($data['category'], $data['item_id'] ?? null);

        $name = $data['service_name'] ?? $catalog['name'] ?? null;
        if (! $name) {
            throw ValidationException::withMessages([
                'service_name' => ['Choose a catalog item or enter the item name.'],
            ]);
        }

        return $contract->services()->create([
            'category' => $data['category'],
            'item_id' => $catalog['id'] ?? ($data['item_id'] ?? null),
            'service_code' => $data['service_code'] ?? $catalog['code'] ?? '-',
            'service_name' => $name,
            'price' => $data['price'] ?? $catalog['price'] ?? 0,
            'patient_share_percent' => $data['patient_share_percent'] ?? $contract->patient_share_percent,
            'company_share_percent' => $data['company_share_percent'] ?? $contract->company_share_percent,
            'requires_approval' => (bool) ($data['requires_approval'] ?? false),
        ]);
    }

    /**
     * @return array<int, array{id: int, code: string, name: string, price: float}>
     */
    private function catalogItems(string $category): array
    {
        $models = match ($category) {
            'service' => Service::query()->where('is_active', true)->orderBy('name_ar')->get(),
            'lab' => LabTest::query()->where('is_active', true)->orderBy('name_ar')->get(),
            'radiology' => \App\Domains\Radiology\Models\RadiologyStudy::query()->where('is_active', true)->orderBy('name_ar')->get(),
            'pharmacy' => Medication::query()->where('is_active', true)->orderBy('name_ar')->get(),
            default => collect(),
        };

        return $models->map(function ($model) use ($category) {
            $price = $category === 'pharmacy'
                ? ($model->unit_price ?? 0)
                : ($model->price ?? 0);

            return [
                'id' => (int) $model->id,
                'code' => (string) ($model->code ?? '-'),
                'name' => (string) ($model->name_ar ?? $model->name ?? '-'),
                'price' => round((float) $price, 2),
            ];
        })->values()->all();
    }

    /**
     * @return array{id: int, code: string, name: string, price: float}|null
     */
    private function resolveCatalogItem(string $category, ?int $itemId): ?array
    {
        if (! $itemId) {
            return null;
        }

        $model = match ($category) {
            'service' => Service::query()->find($itemId),
            'lab' => LabTest::query()->find($itemId),
            'radiology' => \App\Domains\Radiology\Models\RadiologyStudy::query()->find($itemId),
            'pharmacy' => Medication::query()->find($itemId),
            default => null,
        };

        if (! $model) {
            throw ValidationException::withMessages([
                'item_id' => ['The selected catalog item was not found.'],
            ]);
        }

        return [
            'id' => (int) $model->id,
            'code' => (string) ($model->code ?? '-'),
            'name' => (string) ($model->name_ar ?? $model->name ?? '-'),
            'price' => round((float) ($model->price ?? $model->unit_price ?? 0), 2),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: float, 1: float}
     */
    private function shares(array $data, float $defaultPatient, float $defaultCompany): array
    {
        $patient = round((float) ($data['patient_share_percent'] ?? $defaultPatient), 2);
        $company = round((float) ($data['company_share_percent'] ?? $defaultCompany), 2);

        if (abs(($patient + $company) - 100) > 0.01) {
            throw ValidationException::withMessages([
                'patient_share_percent' => ['Patient share and company share must add up to 100%.'],
            ]);
        }

        return [$patient, $company];
    }
}
