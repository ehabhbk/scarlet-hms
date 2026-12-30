<?php

namespace App\Domains\Pharmacy\Services;

use App\Domains\Identity\Models\User;
use App\Domains\Pharmacy\Models\PharmacySale;
use App\Domains\Pharmacy\Models\PharmacySaleReturn;
use App\Domains\Pharmacy\Models\PharmacyShift;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PharmacyShiftService
{
    public function open(array $payload, User $actor): PharmacyShift
    {
        return DB::transaction(function () use ($payload, $actor) {
            $branchId = (int) ($payload['branch_id'] ?: $actor->branch_id);
            $existing = PharmacyShift::query()->where('branch_id', $branchId)->where('status', PharmacyShift::STATUS_OPEN)->lockForUpdate()->first();
            if ($existing) {
                throw ValidationException::withMessages(['shift' => ['An open pharmacy shift already exists for this branch.']]);
            }

            return PharmacyShift::create([
                'branch_id' => $branchId,
                'warehouse_id' => $payload['warehouse_id'] ?? null,
                'opened_by' => $actor->id,
                'opening_cash' => (float) ($payload['opening_cash'] ?? 0),
                'status' => PharmacyShift::STATUS_OPEN,
                'opened_at' => now(),
                'notes' => $payload['notes'] ?? null,
            ]);
        });
    }

    public function close(int $shiftId, array $payload, User $actor): PharmacyShift
    {
        return DB::transaction(function () use ($shiftId, $payload, $actor) {
            $shift = PharmacyShift::query()->lockForUpdate()->findOrFail($shiftId);
            if ($shift->status !== PharmacyShift::STATUS_OPEN) {
                throw ValidationException::withMessages(['shift' => ['This shift is already closed.']]);
            }

            $cashSales = (float) PharmacySale::query()->where('shift_id', $shift->id)
                ->whereIn('payment_method', ['cash'])
                ->sum('paid_amount');
            $cashReturns = (float) PharmacySaleReturn::query()->where('shift_id', $shift->id)
                ->sum('patient_amount');
            $expected = round((float) $shift->opening_cash + $cashSales - $cashReturns, 2);
            $actual = array_key_exists('actual_cash', $payload) && $payload['actual_cash'] !== null
                ? round((float) $payload['actual_cash'], 2)
                : $expected;

            $shift->update([
                'expected_cash' => $expected,
                'actual_cash' => $actual,
                'variance' => round($actual - $expected, 2),
                'status' => PharmacyShift::STATUS_CLOSED,
                'closed_by' => $actor->id,
                'closed_at' => now(),
                'notes' => $payload['notes'] ?? $shift->notes,
            ]);

            return $shift;
        });
    }
}
