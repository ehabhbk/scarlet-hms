<?php

namespace App\Http\Controllers\Api\V1;

use App\Domains\Settings\Models\Setting;
use App\Http\Controllers\Controller;
use App\Support\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class SettingAssetController extends Controller
{
    /**
     * Settings that may hold an uploaded image and where they belong.
     *
     * @var array<string, array{group: string, is_public: bool}>
     */
    private const ALLOWED_KEYS = [
        'hospital_logo_url' => ['group' => 'hospital', 'is_public' => true],
        'lab_report_header_image_url' => ['group' => 'laboratory', 'is_public' => true],
        'lab_report_footer_image_url' => ['group' => 'laboratory', 'is_public' => true],
        'lab_report_watermark_image_url' => ['group' => 'laboratory', 'is_public' => true],
    ];

    public function upload(Request $request): JsonResponse
    {
        $data = $request->validate([
            'key' => ['required', 'string', Rule::in(array_keys(self::ALLOWED_KEYS))],
            'file' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,gif,svg,webp', 'max:4096'],
        ]);

        $key = $data['key'];
        $config = self::ALLOWED_KEYS[$key];
        $file = $request->file('file');

        $path = $file->store(
            'settings/'.$key.'/'.now()->format('Y/m'),
            ['disk' => 'public']
        );

        $url = Storage::disk('public')->url($path);

        Setting::put($key, $url, $config['group'], $config['is_public']);

        return ApiResponse::success([
            'key' => $key,
            'url' => $url,
        ], __('settings.updated'));
    }
}
