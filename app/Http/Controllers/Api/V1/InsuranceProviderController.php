<?php

namespace App\Http\Controllers\Api\V1;

use App\Domains\Insurance\Models\InsuranceProvider;
use App\Domains\Insurance\Models\InsuranceProviderClass;
use App\Domains\Insurance\Models\InsuranceProviderCoverage;
use App\Http\Controllers\Controller;
use App\Support\Http\ApiResponse;
use App\Support\Sequences\SequenceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class InsuranceProviderController extends Controller
{
    public function __construct(private readonly SequenceService $sequences) {}

    public function index(Request $request): JsonResponse
    {
        $providers = InsuranceProvider::query()
            ->withCount(['contracts', 'claims', 'subsidiaries'])
            ->when($request->string('search')->toString(), fn ($q, $s) => $q->where('name', 'like', '%'.$s.'%'))
            ->orderBy('name')
            ->paginate(min(max($request->integer('per_page', 25), 5), 100));

        return ApiResponse::paginated($providers, $providers);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['nullable', 'string', 'max:40', 'unique:insurance_providers,code'],
            'name' => ['required', 'string', 'max:255'],
            'contact_phone' => ['nullable', 'string', 'max:30'],
            'contact_email' => ['nullable', 'email'],
            'coverage_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'patient_share_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'company_share_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'is_active' => ['nullable', 'boolean'],
            'coverages' => ['nullable', 'array'],
            'coverages.*' => ['required', 'array'],
            'coverages.*.category' => ['required', 'string', 'max:20'],
            'coverages.*.patient_share_percent' => ['required', 'numeric', 'min:0', 'max:100'],
            'coverages.*.company_share_percent' => ['required', 'numeric', 'min:0', 'max:100'],
            'classes' => ['nullable', 'array'],
            'classes.*' => ['required', 'array'],
            'classes.*.name' => ['required', 'string', 'max:60'],
            'classes.*.patient_share_percent' => ['required', 'numeric', 'min:0', 'max:100'],
            'classes.*.company_share_percent' => ['required', 'numeric', 'min:0', 'max:100'],
        ]);

        [$patientShare, $companyShare] = $this->resolveShares($data);
        $code = $data['code'] ?? null;
        if (! $code) {
            $code = $this->sequences->next('insurance_provider', 'INS', 5);
        }

        $provider = InsuranceProvider::create([
            'code' => $code,
            'name' => $data['name'],
            'contact_phone' => $data['contact_phone'] ?? null,
            'contact_email' => $data['contact_email'] ?? null,
            'coverage_percent' => $companyShare,
            'patient_share_percent' => $patientShare,
            'company_share_percent' => $companyShare,
            'is_active' => $data['is_active'] ?? true,
        ]);

        foreach ($data['coverages'] ?? [] as $coverage) {
            if (abs(((float) $coverage['patient_share_percent'] + (float) $coverage['company_share_percent']) - 100) > 0.01) {
                throw ValidationException::withMessages([
                    'coverages' => ['Each coverage must have patient share and company share adding up to 100%.'],
                ]);
            }

            $provider->coverages()->updateOrCreate(
                ['insurance_provider_id' => $provider->id, 'category' => $coverage['category']],
                [
                    'patient_share_percent' => $coverage['patient_share_percent'],
                    'company_share_percent' => $coverage['company_share_percent'],
                    'is_active' => true,
                ],
            );
        }

        foreach ($data['classes'] ?? [] as $class) {
            if (abs(((float) $class['patient_share_percent'] + (float) $class['company_share_percent']) - 100) > 0.01) {
                throw ValidationException::withMessages([
                    'classes' => ['Each class must have patient share and company share adding up to 100%.'],
                ]);
            }

            $provider->classes()->updateOrCreate(
                ['insurance_provider_id' => $provider->id, 'name' => $class['name']],
                [
                    'patient_share_percent' => $class['patient_share_percent'],
                    'company_share_percent' => $class['company_share_percent'],
                    'is_active' => true,
                ],
            );
        }

        return ApiResponse::created($provider->load('classes'), 'Insurance provider created.');
    }

    public function show(InsuranceProvider $provider): JsonResponse
    {
        $provider->load([
            'contracts.services',
            'claims' => fn ($query) => $query
                ->with('patient:id,mrn,first_name_ar,last_name_ar')
                ->orderByDesc('created_at')
                ->limit(100),
            'subsidiaries' => fn ($query) => $query->orderBy('name'),
            'relations.relatedProvider:id,name,code',
            'coverages' => fn ($query) => $query->orderBy('category'),
            'classes' => fn ($query) => $query->orderBy('name'),
        ]);

        $provider->setAttribute('contract_items', $provider->contracts
            ->flatMap(fn ($contract) => $contract->services)
            ->values());

        return ApiResponse::success($provider);
    }

    public function indexCoverages(Request $request, InsuranceProvider $provider): JsonResponse
    {
        $coverages = $provider->coverages()
            ->orderBy('category')
            ->get();

        return ApiResponse::success($coverages);
    }

    public function storeCoverage(Request $request, InsuranceProvider $provider): JsonResponse
    {
        $data = $request->validate([
            'category' => ['required', 'string', 'max:20'],
            'patient_share_percent' => ['required', 'numeric', 'min:0', 'max:100'],
            'company_share_percent' => ['required', 'numeric', 'min:0', 'max:100'],
        ]);

        if (abs(((float) $data['patient_share_percent'] + (float) $data['company_share_percent']) - 100) > 0.01) {
            throw ValidationException::withMessages([
                'company_share_percent' => ['Patient share and company share must add up to 100%.'],
            ]);
        }

        $coverage = $provider->coverages()->updateOrCreate(
            ['insurance_provider_id' => $provider->id, 'category' => $data['category']],
            [
                'patient_share_percent' => $data['patient_share_percent'],
                'company_share_percent' => $data['company_share_percent'],
                'is_active' => true,
            ],
        );

        return ApiResponse::success($coverage, 'Insurance coverage saved.');
    }

    public function updateCoverage(Request $request, InsuranceProvider $provider, InsuranceProviderCoverage $coverage): JsonResponse
    {
        abort_if((int) $coverage->insurance_provider_id !== (int) $provider->id, 404);

        $data = $request->validate([
            'patient_share_percent' => ['required', 'numeric', 'min:0', 'max:100'],
            'company_share_percent' => ['required', 'numeric', 'min:0', 'max:100'],
        ]);

        if (abs(((float) $data['patient_share_percent'] + (float) $data['company_share_percent']) - 100) > 0.01) {
            throw ValidationException::withMessages([
                'company_share_percent' => ['Patient share and company share must add up to 100%.'],
            ]);
        }

        $coverage->update([
            'patient_share_percent' => $data['patient_share_percent'],
            'company_share_percent' => $data['company_share_percent'],
            'is_active' => $coverage->is_active ?? true,
        ]);

        return ApiResponse::success($coverage->fresh(), 'Insurance coverage updated.');
    }

    public function destroyCoverage(InsuranceProvider $provider, InsuranceProviderCoverage $coverage): JsonResponse
    {
        abort_if((int) $coverage->insurance_provider_id !== (int) $provider->id, 404);

        $coverage->delete();

        return ApiResponse::success(null, 'Insurance coverage deleted.');
    }

    public function indexClasses(InsuranceProvider $provider): JsonResponse
    {
        return ApiResponse::success($provider->classes()->orderBy('name')->get());
    }

    public function storeClass(Request $request, InsuranceProvider $provider): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'patient_share_percent' => ['required', 'numeric', 'min:0', 'max:100'],
            'company_share_percent' => ['required', 'numeric', 'min:0', 'max:100'],
        ]);

        $this->assertClassShares($data);

        $class = $provider->classes()->updateOrCreate(
            ['insurance_provider_id' => $provider->id, 'name' => trim($data['name'])],
            [
                'patient_share_percent' => $data['patient_share_percent'],
                'company_share_percent' => $data['company_share_percent'],
                'is_active' => true,
            ],
        );

        return ApiResponse::created($class, 'Insurance class saved.');
    }

    public function updateClass(Request $request, InsuranceProvider $provider, InsuranceProviderClass $class): JsonResponse
    {
        abort_if((int) $class->insurance_provider_id !== (int) $provider->id, 404);

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:60'],
            'patient_share_percent' => ['required', 'numeric', 'min:0', 'max:100'],
            'company_share_percent' => ['required', 'numeric', 'min:0', 'max:100'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $this->assertClassShares($data);

        $class->update([
            'name' => isset($data['name']) ? trim($data['name']) : $class->name,
            'patient_share_percent' => $data['patient_share_percent'],
            'company_share_percent' => $data['company_share_percent'],
            'is_active' => $data['is_active'] ?? $class->is_active,
        ]);

        return ApiResponse::success($class->fresh(), 'Insurance class updated.');
    }

    public function destroyClass(InsuranceProvider $provider, InsuranceProviderClass $class): JsonResponse
    {
        abort_if((int) $class->insurance_provider_id !== (int) $provider->id, 404);

        $class->delete();

        return ApiResponse::success(null, 'Insurance class deleted.');
    }

    public function update(Request $request, InsuranceProvider $provider): JsonResponse
    {
        $data = $request->validate([
            'code' => ['sometimes', 'string', 'max:40', 'unique:insurance_providers,code,'.$provider->id],
            'name' => ['sometimes', 'string', 'max:255'],
            'contact_phone' => ['nullable', 'string', 'max:30'],
            'contact_email' => ['nullable', 'email'],
            'coverage_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'patient_share_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'company_share_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        [$patientShare, $companyShare] = $this->resolveShares($data, $provider);

        $provider->update([
            ...collect($data)->only(['code', 'name', 'contact_phone', 'contact_email', 'is_active'])->all(),
            'coverage_percent' => $companyShare,
            'patient_share_percent' => $patientShare,
            'company_share_percent' => $companyShare,
        ]);

        return ApiResponse::success($provider->fresh(), 'Insurance provider updated.');
    }

    public function destroy(InsuranceProvider $provider): JsonResponse
    {
        abort_if($provider->claims()->exists(), 422, 'This provider has claims and cannot be deleted.');
        abort_if($provider->patientInsurances()->exists(), 422, 'This provider has patient policies and cannot be deleted.');

        $provider->delete();

        return ApiResponse::success(null, 'Insurance provider deleted.');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function assertClassShares(array $data): void
    {
        if (abs(((float) $data['patient_share_percent'] + (float) $data['company_share_percent']) - 100) > 0.01) {
            throw ValidationException::withMessages([
                'company_share_percent' => ['Patient share and company share must add up to 100%.'],
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: float, 1: float}
     */
    private function resolveShares(array $data, ?InsuranceProvider $provider = null): array
    {
        $hasPatient = isset($data['patient_share_percent']);
        $hasCompany = isset($data['company_share_percent']);
        $hasCoverage = isset($data['coverage_percent']);

        if ($hasPatient && $hasCompany) {
            $patient = round((float) $data['patient_share_percent'], 2);
            $company = round((float) $data['company_share_percent'], 2);

            if (abs(($patient + $company) - 100) > 0.01) {
                throw ValidationException::withMessages([
                    'patient_share_percent' => ['Patient share and company share must add up to 100%.'],
                ]);
            }

            return [$patient, $company];
        }

        if ($hasPatient) {
            $patient = round((float) $data['patient_share_percent'], 2);

            return [$patient, round(100 - $patient, 2)];
        }

        if ($hasCompany) {
            $company = round((float) $data['company_share_percent'], 2);

            return [round(100 - $company, 2), $company];
        }

        if ($hasCoverage) {
            $company = round((float) $data['coverage_percent'], 2);

            return [round(100 - $company, 2), $company];
        }

        return [
            round((float) ($provider?->patient_share_percent ?? 0), 2),
            round((float) ($provider?->company_share_percent ?? 100), 2),
        ];
    }
}
