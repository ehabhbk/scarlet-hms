<?php

namespace App\Domains\Pharmacy\Services;

use App\Domains\Accounting\Models\Account;
use App\Domains\Accounting\Models\JournalEntry;
use App\Support\Sequences\SequenceService;
use Illuminate\Support\Facades\DB;

/**
 * Posts pharmacy financial events into the hospital's central ledger using the
 * existing JournalEntry / JournalLine structure. Posting is idempotent per
 * (reference_type, reference_id), so re-approving an operation never duplicates entries.
 */
class PharmacyAccountingService
{
    public function __construct(private readonly SequenceService $sequences) {}

    public function account(string $code, string $nameAr, string $nameEn, string $type): Account
    {
        return Account::query()->firstOrCreate(['code' => $code], [
            'name_ar' => $nameAr,
            'name_en' => $nameEn,
            'type' => $type,
            'is_active' => true,
        ]);
    }

    public function cashAccount(string $method): Account
    {
        return match (strtolower($method)) {
            'card', 'bank', 'bank_transfer', 'electronic' => $this->account('1012', 'البنوك', 'Bank accounts', 'asset'),
            default => $this->account('1011', 'النقدية بالصندوق', 'Cash on hand', 'asset'),
        };
    }

    public function post(string $referenceType, int $referenceId, string $description, array $lines, ?int $userId = null): ?JournalEntry
    {
        if (JournalEntry::query()->where('reference_type', $referenceType)->where('reference_id', $referenceId)->exists()) {
            return null;
        }

        $balancedLines = array_values(array_filter($lines, static fn (array $line) => round(((float) $line['debit']) - ((float) $line['credit']), 2) != 0));
        if ($balancedLines === []) {
            return null;
        }

        return DB::transaction(function () use ($referenceType, $referenceId, $description, $balancedLines, $userId) {
            $entry = JournalEntry::create([
                'entry_number' => $this->sequences->next('journal_entry', 'JE', 6),
                'entry_date' => today()->toDateString(),
                'description' => $description,
                'reference_type' => $referenceType,
                'reference_id' => $referenceId,
                'status' => 'posted',
                'posted_by' => $userId,
            ]);

            foreach ($balancedLines as $line) {
                $entry->lines()->create([
                    'account_id' => $line['account_id'],
                    'debit' => round((float) ($line['debit'] ?? 0), 2),
                    'credit' => round((float) ($line['credit'] ?? 0), 2),
                    'description' => $line['description'] ?? $description,
                    'reference_type' => $referenceType,
                    'reference_id' => $referenceId,
                ]);
            }

            return $entry;
        });
    }

    public function postSale(int $saleId, string $saleNumber, float $revenue, float $cogs, float $patientCash, float $insuranceAmount, float $receivable, string $method, ?int $userId = null): void
    {
        $inventory = $this->account('1030', 'مخزون الصيدلية', 'Pharmacy inventory', 'asset');
        $cogsAccount = $this->account('5055', 'تكلفة البضاعة المباعة - الصيدلية', 'Pharmacy cost of goods sold', 'expense');
        $revenueAccount = $this->account('4050', 'إيرادات الصيدلية', 'Pharmacy revenue', 'revenue');
        $patientReceivable = $this->account('1013', 'ذمم المرضى', 'Accounts receivable', 'asset');
        $insuranceReceivable = $this->account('1014', 'ذمم شركات التأمين', 'Insurance receivables', 'asset');

        $lines = [];
        if ($patientCash > 0) {
            $lines[] = ['account_id' => $this->cashAccount($method)->id, 'debit' => $patientCash, 'credit' => 0];
        }
        if ($receivable > 0) {
            $lines[] = ['account_id' => $patientReceivable->id, 'debit' => $receivable, 'credit' => 0];
        }
        if ($insuranceAmount > 0) {
            $lines[] = ['account_id' => $insuranceReceivable->id, 'debit' => $insuranceAmount, 'credit' => 0];
        }
        if ($revenue > 0) {
            $lines[] = ['account_id' => $revenueAccount->id, 'debit' => 0, 'credit' => $revenue];
        }
        if ($cogs > 0) {
            $lines[] = ['account_id' => $cogsAccount->id, 'debit' => $cogs, 'credit' => 0];
            $lines[] = ['account_id' => $inventory->id, 'debit' => 0, 'credit' => $cogs];
        }

        $this->post('PHARMACY_SALE', $saleId, 'فاتورة مبيعات صيدلية '.$saleNumber, $lines, $userId);
    }

    public function postPurchase(int $receiptId, string $grnNumber, float $total, float $paid, string $method, ?int $userId = null): void
    {
        $inventory = $this->account('1030', 'مخزون الصيدلية', 'Pharmacy inventory', 'asset');
        $payable = $this->account('2011', 'ذمم الموردين', 'Accounts payable', 'liability');
        $due = max(0, round($total - $paid, 2));

        $lines = [['account_id' => $inventory->id, 'debit' => $total, 'credit' => 0]];
        if ($paid > 0) {
            $lines[] = ['account_id' => $this->cashAccount($method)->id, 'debit' => 0, 'credit' => $paid];
        }
        if ($due > 0) {
            $lines[] = ['account_id' => $payable->id, 'debit' => 0, 'credit' => $due];
        }

        $this->post('PHARMACY_PURCHASE', $receiptId, 'استلام مشتريات صيدلية '.$grnNumber, $lines, $userId);
    }

    public function postSupplierPayment(int $paymentId, float $amount, string $method, ?int $userId = null): void
    {
        $this->post('PHARMACY_SUPPLIER_PAYMENT', $paymentId, 'سداد مورد صيدلية', [
            ['account_id' => $this->account('2011', 'ذمم الموردين', 'Accounts payable', 'liability')->id, 'debit' => $amount, 'credit' => 0],
            ['account_id' => $this->cashAccount($method)->id, 'debit' => 0, 'credit' => $amount],
        ], $userId);
    }

    public function postSaleReturn(int $returnId, string $returnNumber, float $patientRefund, float $insuranceRefund, float $cogs, string $method, ?int $userId = null): void
    {
        $returnAccount = $this->account('4055', 'مردودات مبيعات الصيدلية', 'Pharmacy sales returns', 'revenue');
        $inventory = $this->account('1030', 'مخزون الصيدلية', 'Pharmacy inventory', 'asset');
        $cogsAccount = $this->account('5055', 'تكلفة البضاعة المباعة - الصيدلية', 'Pharmacy cost of goods sold', 'expense');
        $insuranceReceivable = $this->account('1014', 'ذمم شركات التأمين', 'Insurance receivables', 'asset');

        $lines = [];
        if ($patientRefund + $insuranceRefund > 0) {
            $lines[] = ['account_id' => $returnAccount->id, 'debit' => $patientRefund + $insuranceRefund, 'credit' => 0];
        }
        if ($patientRefund > 0) {
            $lines[] = ['account_id' => $this->cashAccount($method)->id, 'debit' => 0, 'credit' => $patientRefund];
        }
        if ($insuranceRefund > 0) {
            $lines[] = ['account_id' => $insuranceReceivable->id, 'debit' => 0, 'credit' => $insuranceRefund];
        }
        if ($cogs > 0) {
            $lines[] = ['account_id' => $inventory->id, 'debit' => $cogs, 'credit' => 0];
            $lines[] = ['account_id' => $cogsAccount->id, 'debit' => 0, 'credit' => $cogs];
        }

        $this->post('PHARMACY_SALE_RETURN', $returnId, 'مرتجع مبيعات صيدلية '.$returnNumber, $lines, $userId);
    }

    public function postStocktakeVariance(int $stocktakeId, string $number, float $netValue): void
    {
        if (abs($netValue) < 0.01) {
            return;
        }
        $inventory = $this->account('1030', 'مخزون الصيدلية', 'Pharmacy inventory', 'asset');
        $variance = $this->account('5085', 'فروقات جرد الصيدلية', 'Pharmacy stocktake variance', 'expense');

        $this->post('PHARMACY_STOCKTAKE', $stocktakeId, 'تسوية جرد صيدلية '.$number, [
            ['account_id' => $netValue > 0 ? $inventory->id : $variance->id, 'debit' => abs($netValue), 'credit' => 0],
            ['account_id' => $netValue > 0 ? $variance->id : $inventory->id, 'debit' => 0, 'credit' => abs($netValue)],
        ]);
    }
}
