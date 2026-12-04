<?php

require __DIR__.'/vendor/autoload.php';

$app = require_once __DIR__.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$encounter = App\Domains\Encounters\Models\Encounter::query()->latest('id')->first();

if (! $encounter) {
    echo "no encounter\n";
    exit(1);
}

$controller = $app->make(App\Http\Controllers\Api\V1\EncounterController::class);
$response = $controller->medicalFile($encounter);
$path = storage_path('app/test-medical.pdf');
file_put_contents($path, $response->getContent());

echo 'encounter='.$encounter->id.' bytes='.filesize($path)."\n";
