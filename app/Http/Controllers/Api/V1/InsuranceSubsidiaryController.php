<?php

namespace App\Http\Controllers\Api\V1;

use App\Domains\Insurance\Models\InsuranceProvider;
use App\Domains\Insurance\Models\InsuranceSubsidiary;
use App\Http\Controllers\Controller;
use App\Support\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InsuranceSubsidiaryController extends Controller
{
    public function index(InsuranceProvider $provider): JsonResponse
    {
        return ApiResponse::success(
            $provider->subsidiaries()->orderBy('name')->get(),
        );
    }

    public function store(Request $request, InsuranceProvider $provider): JsonResponse
    {
        $data = $request->validate([
            'code' => ['nullable', 'string', 'max:40'],
            'name' => ['required', 'string', 'max:255'],
            'contact_phone' => ['nullable', 'string', 'max:30'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $subsidiary = $provider->subsidiaries()->create([
            'code' => $data['code'] ?? null,
            'name' => $data['name'],
            'contact_phone' => $data['contact_phone'] ?? null,
            'is_active' => $data['is_active'] ?? true,
        ]);

        return ApiResponse::created($subsidiary, 'Insurance subsidiary created.');
    }

    public function update(Request $request, InsuranceSubsidiary $subsidiary): JsonResponse
    {
        $data = $request->validate([
            'code' => ['nullable', 'string', 'max:40'],
            'name' => ['sometimes', 'string', 'max:255'],
            'contact_phone' => ['nullable', 'string', 'max:30'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $subsidiary->update($data);

        return ApiResponse::success($subsidiary->fresh(), 'Insurance subsidiary updated.');
    }

    public function destroy(InsuranceSubsidiary $subsidiary): JsonResponse
    {
        $subsidiary->delete();

        return ApiResponse::success(null, 'Insurance subsidiary deleted.');
    }
}
