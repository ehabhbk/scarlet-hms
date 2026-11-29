<?php

use App\Domains\Settings\Models\Setting;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * @var array<string, array{group: string, is_public: bool}>
     */
    private array $settings = [
        'hospital_logo_url' => ['group' => 'hospital', 'is_public' => true],
        'lab_report_header_image_url' => ['group' => 'laboratory', 'is_public' => true],
        'lab_report_footer_image_url' => ['group' => 'laboratory', 'is_public' => true],
        'lab_report_watermark_image_url' => ['group' => 'laboratory', 'is_public' => true],
    ];

    public function up(): void
    {
        foreach ($this->settings as $key => $config) {
            Setting::put($key, '', $config['group'], $config['is_public']);
        }
    }

    public function down(): void
    {
        Setting::query()
            ->whereIn('key', array_keys($this->settings))
            ->delete();
    }
};
