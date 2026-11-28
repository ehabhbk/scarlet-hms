<?php

namespace Database\Seeders;

use App\Domains\Accounting\Models\PaymentMethod;
use App\Domains\Identity\Models\Department;
use App\Domains\Identity\Models\User;
use App\Domains\Reception\Models\ReceptionVisit;
use App\Domains\Services\Models\Service;
use App\Http\Controllers\Api\V1\ReceptionController;
use Illuminate\Database\Seeder;
use Illuminate\Http\Request;

class DemoReceptionSeeder extends Seeder
{
    public function run(): void
    {
        if (ReceptionVisit::query()->exists()) {
            $this->command?->warn('Demo reception data skipped: visits already exist.');

            return;
        }

        $actor = User::query()->where('username', 'reception')->first();
        $departments = Department::query()->where('is_active', true)->orderBy('id')->limit(2)->get();
        $services = Service::query()->where('is_active', true)->orderBy('id')->limit(2)->get();
        $cash = PaymentMethod::query()->where('code', 'cash')->first();
        $card = PaymentMethod::query()->where('code', 'card')->first();

        if (! $actor || $departments->count() < 2 || $services->count() < 2 || ! $cash || ! $card) {
            $this->command?->warn('Demo reception data skipped: required catalog data is missing.');

            return;
        }

        $records = [
            [
                'name' => 'نور العبدالله',
                'gender' => 'female',
                'age' => 34,
                'phone' => '0551234567',
                'address' => 'الخرطوم - المرضى',
                'department_id' => $departments[0]->id,
                'service_id' => $services[0]->id,
                'payment_method_id' => $cash->id,
            ],
            [
                'name' => 'خالد منصور',
                'gender' => 'male',
                'age' => 39,
                'phone' => '0557654321',
                'address' => 'أم درمان - الوسط',
                'department_id' => $departments[1]->id,
                'service_id' => $services[1]->id,
                'payment_method_id' => $card->id,
            ],
            [
                'name' => 'سارة أحمد',
                'gender' => 'female',
                'age' => 28,
                'phone' => '0553344556',
                'address' => 'الخرطوم - النيل',
                'department_id' => $departments[0]->id,
            ],
        ];

        foreach ($records as $record) {
            $request = Request::create('/api/v1/reception/visits', 'POST', $record);
            $request->setUserResolver(fn () => $actor);

            $response = app(ReceptionController::class)->store($request);

            if (! $response->isSuccessful()) {
                $this->command?->warn('Demo reception visit failed: '.$response->getContent());
            }
        }

        $this->command?->info('Demo reception data seeded: '.count($records).' visits.');
    }
}
