<?php

namespace Database\Seeders;

use App\Domains\Accounting\Models\Account;
use App\Domains\Accounting\Models\PaymentMethod;
use Illuminate\Database\Seeder;

class PaymentMethodSeeder extends Seeder
{
    public function run(): void
    {
        $methods = [
            ['cash', 'نقداً', 'Cash', '1011'],
            ['bank', 'بنك', 'Bank', '1012'],
            ['card', 'بطاقة', 'Card', '1012'],
        ];

        foreach ($methods as [$code, $nameAr, $nameEn, $accountCode]) {
            $accountId = Account::query()->where('code', $accountCode)->value('id');
            if (! $accountId) {
                continue;
            }

            PaymentMethod::query()->updateOrCreate(
                ['code' => $code],
                [
                    'name_ar' => $nameAr,
                    'name_en' => $nameEn,
                    'account_id' => $accountId,
                    'is_active' => true,
                ]
            );
        }

        $this->command?->info('Payment methods seeded: '.count($methods).' entries.');
    }
}
