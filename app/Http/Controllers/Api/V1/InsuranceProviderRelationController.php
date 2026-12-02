<?php

namespace App\Http\Controllers\Api\V1;

use App\Domains\Insurance\Models\InsuranceProvider;
use App\Domains\Insurance\Models\InsuranceProviderRelation;
use App\Http\Controllers\Controller;
use App\Support\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class InsuranceProviderRelationController extends Controller
{
    public function index(InsuranceProvider $provider): JsonResponse
    {
        return ApiResponse::success(
            $provider->relations()
                ->with('relatedProvider:id,name,code')
                ->orderByDesc('created_at')
                ->get(),
        );
    }

    public function store(Request $request, InsuranceProvider $provider): JsonResponse
    {
        $data = $request->validate([
            'related_provider_id' => [
                'nullable',
                'integer',
                Rule::exists('insurance_providers', 'id'),
                Rule::notIn([(string) $provider->id]),
            ],
            'relation_type' => ['nullable', 'string', 'max:40'],
            'label' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'patient_share_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'company_share_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ]);

        if (empty($data['related_provider_id']) && empty($data['label'])) {
            throw ValidationException::withMessages([
                'label' => ['Either a relation label or a related company is required.'],
            ]);
        }

        if (isset($data['patient_share_percent'], $data['company_share_percent'])) {
            if (abs(((float) $data['patient_share_percent'] + (float) $data['company_share_percent']) - 100) > 0.01) {
                throw ValidationException::withMessages([
                    'company_share_percent' => ['Patient share and company share must add up to 100%.'],
                ]);
            }
        }

        $relation = $provider->relations()->create([
            'related_provider_id' => $data['related_provider_id'] ?? null,
            'relation_type' => $data['relation_type'] ?? $data['label'] ?? 'sister',
            'label' => $data['label'] ?? null,
            'notes' => $data['notes'] ?? null,
            'patient_share_percent' => $data['patient_share_percent'] ?? $provider->patient_share_percent ?? 0,
            'company_share_percent' => $data['company_share_percent'] ?? $provider->company_share_percent ?? 100,
        ]);

        return ApiResponse::created($relation->load('relatedProvider:id,name,code'), 'Insurance relation created.');
    }

    public function destroy(InsuranceProviderRelation $relation): JsonResponse
    {
        $relation->delete();

        return ApiResponse::success(null, 'Insurance relation deleted.');
    }
}
