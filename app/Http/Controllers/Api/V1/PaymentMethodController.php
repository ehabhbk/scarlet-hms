<?php

namespace App\Http\Controllers\Api\V1;

use App\Domains\Accounting\Models\Account;
use App\Domains\Accounting\Models\PaymentMethod;
use App\Http\Controllers\Controller;
use App\Support\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PaymentMethodController extends Controller
{
    /**
     * Only leaf asset accounts can receive postings; parent accounts are roll-ups.
     *
     * @return array<int, int>
     */
    private function leafAssetAccountIds(): array
    {
        $parentIds = Account::query()
            ->whereNotNull('parent_id')
            ->pluck('parent_id')
            ->unique()
            ->all();

        return Account::query()
            ->where('type', 'asset')
            ->where('is_active', true)
            ->whereNotIn('id', $parentIds)
            ->orderBy('code')
            ->pluck('id')
            ->all();
    }

    private function accountRule(bool $required = true): array
    {
        return [
            'account_id' => [
                $required ? 'required' : 'sometimes',
                'integer',
                Rule::in($this->leafAssetAccountIds()),
            ],
        ];
    }

    private function payload(): array
    {
        $accountIds = $this->leafAssetAccountIds();
        $accounts = Account::query()
            ->whereIn('id', $accountIds)
            ->orderBy('code')
            ->get(['id', 'code', 'name_ar', 'name_en', 'type', 'is_active']);

        return [
            'payment_methods' => PaymentMethod::query()
                ->with(['account:id,code,name_ar,name_en,type'])
                ->orderBy('code')
                ->get(),
            'accounts' => $accounts,
        ];
    }

    public function index(Request $request): JsonResponse
    {
        $payload = $this->payload();

        if ($request->boolean('active_only')) {
            $payload['payment_methods'] = $payload['payment_methods']->where('is_active', true)->values();
        }

        return ApiResponse::success($payload);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(array_merge([
            'code' => ['required', 'string', 'max:40', 'unique:payment_methods,code'],
            'name_ar' => ['required', 'string', 'max:100'],
            'name_en' => ['nullable', 'string', 'max:100'],
            'is_active' => ['nullable', 'boolean'],
        ], $this->accountRule()));

        $method = PaymentMethod::create($data);

        return ApiResponse::created($method->load('account:id,code,name_ar,name_en,type'), 'Payment method created.');
    }

    public function show(PaymentMethod $paymentMethod): JsonResponse
    {
        return ApiResponse::success($paymentMethod->load('account:id,code,name_ar,name_en,type'));
    }

    public function update(Request $request, PaymentMethod $paymentMethod): JsonResponse
    {
        $data = $request->validate(array_merge([
            'code' => ['sometimes', 'string', 'max:40', Rule::unique('payment_methods', 'code')->ignore($paymentMethod->id)],
            'name_ar' => ['sometimes', 'string', 'max:100'],
            'name_en' => ['sometimes', 'nullable', 'string', 'max:100'],
            'is_active' => ['sometimes', 'boolean'],
        ], $this->accountRule(false)));

        $paymentMethod->update($data);

        return ApiResponse::success($paymentMethod->fresh()->load('account:id,code,name_ar,name_en,type'), 'Payment method updated.');
    }

    public function destroy(PaymentMethod $paymentMethod): JsonResponse
    {
        if (DB::table('expenses')->where('payment_method', $paymentMethod->code)->exists()
            || DB::table('reception_visits')->where('payment_method_id', $paymentMethod->id)->exists()) {
            return ApiResponse::error('This payment method is already used and cannot be deleted.', null, 422);
        }

        $paymentMethod->delete();

        return ApiResponse::success(null, 'Payment method deleted.');
    }
}
