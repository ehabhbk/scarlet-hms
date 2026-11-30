<?php

namespace App\Http\Controllers\Api\V1;

use App\Domains\Accounting\Models\Account;
use App\Domains\Services\Models\Service;
use App\Http\Controllers\Controller;
use App\Support\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ServiceController extends Controller
{
    /**
     * @return array<int, int>
     */
    private function leafRevenueAccountIds(): array
    {
        $parentIds = Account::query()
            ->whereNotNull('parent_id')
            ->pluck('parent_id')
            ->unique()
            ->all();

        return Account::query()
            ->where('type', 'revenue')
            ->where('is_active', true)
            ->whereNotIn('id', $parentIds)
            ->orderBy('code')
            ->pluck('id')
            ->all();
    }

    /** @return array<string, array<int, mixed>> */
    private function entitlementRules(): array
    {
        return [
            'entitlements' => ['nullable', 'array', 'max:2'],
            'entitlements.*.staff_type' => ['required', Rule::in(['doctor', 'nurse'])],
            'entitlements.*.due_mode' => ['required', Rule::in(['percent', 'fixed'])],
            'entitlements.*.due_value' => ['required', 'numeric', 'min:0'],
            'entitlements.*.insured_due_mode' => ['nullable', Rule::in(['percent', 'fixed'])],
            'entitlements.*.insured_due_value' => ['nullable', 'numeric', 'min:0'],
        ];
    }

    /** @param  array<int, array<string, mixed>>  $rows */
    private function syncEntitlements(Service $service, array $rows): void
    {
        $types = array_map(fn (array $row) => (string) $row['staff_type'], $rows);
        abort_unless(count($types) === count(array_unique($types)), 422, 'لا يمكن إضافة أكثر من استحقاق لنفس النوع.');

        $service->entitlements()->delete();
        foreach ($rows as $row) {
            $insuredMode = $row['insured_due_mode'] ?? null;
            $service->entitlements()->create([
                'staff_type' => $row['staff_type'],
                'due_mode' => $row['due_mode'],
                'due_value' => $row['due_value'],
                'insured_due_mode' => $insuredMode,
                'insured_due_value' => $insuredMode ? ($row['insured_due_value'] ?? null) : null,
            ]);
        }
    }

    public function index(Request $request): JsonResponse
    {
        $services = Service::query()
            ->with('entitlements')
            ->when($request->string('search')->toString(), fn ($q, $s) => $q->where('name_ar', 'like', '%'.$s.'%')->orWhere('name_en', 'like', '%'.$s.'%')->orWhere('code', 'like', '%'.$s.'%'))
            ->when($request->has('is_active'), fn ($q) => $q->where('is_active', $request->boolean('is_active')))
            ->orderBy('name_ar')
            ->paginate(min(max($request->integer('per_page', 25), 5), 100));

        return ApiResponse::paginated($services, $services);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(array_merge([
            'code' => ['nullable', 'string', 'max:40', 'unique:services,code'],
            'name_ar' => ['required', 'string', 'max:255'],
            'is_price_variable' => ['nullable', 'boolean'],
            'name_en' => ['nullable', 'string', 'max:255'],
            'category' => ['nullable', 'string', 'max:60'],
            'price' => ['nullable', 'numeric', 'min:0'],
            'doctor_due_mode' => ['nullable', Rule::in(['percent', 'fixed'])],
            'doctor_due_value' => ['nullable', 'numeric', 'min:0'],
            'doctor_insured_due_mode' => ['nullable', Rule::in(['percent', 'fixed'])],
            'doctor_insured_due_value' => ['nullable', 'numeric', 'min:0'],
            'nurse_due_mode' => ['nullable', Rule::in(['percent', 'fixed'])],
            'nurse_due_value' => ['nullable', 'numeric', 'min:0'],
            'nurse_insured_due_mode' => ['nullable', Rule::in(['percent', 'fixed'])],
            'nurse_insured_due_value' => ['nullable', 'numeric', 'min:0'],
            'revenue_account_id' => [
                'nullable',
                Rule::in($this->leafRevenueAccountIds()),
            ],
            'is_active' => ['nullable', 'boolean'],
        ], $this->entitlementRules()));

        $entitlements = $data['entitlements'] ?? [];
        unset($data['entitlements']);

        if (empty($data['code'])) {
            do {
                $data['code'] = 'SVC-'.Str::upper(Str::random(6));
            } while (Service::query()->where('code', $data['code'])->exists());
        }

        $service = DB::transaction(function () use ($data, $entitlements): Service {
            $service = Service::create($data);
            if ($entitlements !== []) {
                $this->syncEntitlements($service, $entitlements);
            }

            return $service;
        });

        return ApiResponse::created($service->load('entitlements'), 'Service created.');
    }

    public function show(Service $service): JsonResponse
    {
        return ApiResponse::success($service->load('entitlements'));
    }

    public function update(Request $request, Service $service): JsonResponse
    {
        $data = $request->validate(array_merge([
            'code' => ['sometimes', 'string', 'max:40', 'unique:services,code,'.$service->id],
            'name_ar' => ['sometimes', 'string', 'max:255'],
            'name_en' => ['nullable', 'string', 'max:255'],
            'category' => ['nullable', 'string', 'max:60'],
            'price' => ['nullable', 'numeric', 'min:0'],
            'doctor_due_mode' => ['nullable', Rule::in(['percent', 'fixed'])],
            'doctor_due_value' => ['nullable', 'numeric', 'min:0'],
            'doctor_insured_due_mode' => ['nullable', Rule::in(['percent', 'fixed'])],
            'doctor_insured_due_value' => ['nullable', 'numeric', 'min:0'],
            'nurse_due_mode' => ['nullable', Rule::in(['percent', 'fixed'])],
            'nurse_due_value' => ['nullable', 'numeric', 'min:0'],
            'nurse_insured_due_mode' => ['nullable', Rule::in(['percent', 'fixed'])],
            'nurse_insured_due_value' => ['nullable', 'numeric', 'min:0'],
            'revenue_account_id' => [
                'nullable',
                Rule::in($this->leafRevenueAccountIds()),
            ],
            'is_active' => ['nullable', 'boolean'],
        ], $this->entitlementRules()));

        $hasEntitlements = array_key_exists('entitlements', $data);
        $entitlements = $data['entitlements'] ?? [];
        unset($data['entitlements']);

        DB::transaction(function () use ($service, $data, $hasEntitlements, $entitlements): void {
            $service->update($data);
            if ($hasEntitlements) {
                $this->syncEntitlements($service, $entitlements);
            }
        });

        return ApiResponse::success($service->load('entitlements'), 'Service updated.');
    }

    public function destroy(Service $service): JsonResponse
    {
        $service->delete();
        return ApiResponse::success(null, 'Service deleted.');
    }
}
