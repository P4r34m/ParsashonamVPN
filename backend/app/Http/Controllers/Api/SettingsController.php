<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AppSetting;
use Illuminate\Http\JsonResponse;

/**
 * GET /api/v1/settings — تنظیمات ریموت اپ (عمومی، بدون رمزنگاری چون حساس نیست).
 * اپ در هر اجرا می‌خواند: نسخه/اجبار بروزرسانی، شناسه‌های ادموب، اطلاعیه، حالت نگهداری.
 */
class SettingsController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $s = AppSetting::current();

        return response()->json([
            'min_version'    => $s->min_version,
            'latest_version' => $s->latest_version,
            'force_update'   => (bool) $s->force_update,
            'update_url'     => $s->update_url,
            'ads' => [
                'enabled'         => (bool) $s->ads_enabled,
                'banner_id'       => $s->admob_banner_id,
                'interstitial_id' => $s->admob_interstitial_id,
                'rewarded_id'     => $s->admob_rewarded_id,
            ],
            'announcement' => $s->announcement_enabled
                ? ['enabled' => true, 'text' => $s->announcement, 'image_url' => $s->announcement_image_url]
                : ['enabled' => false],
            'entry_banner' => $s->entry_banner_enabled
                ? ['enabled' => true, 'text' => $s->entry_banner_text, 'image_url' => $s->entry_banner_image_url]
                : ['enabled' => false],
            'maintenance' => [
                'enabled' => (bool) $s->maintenance_mode,
                'message' => $s->maintenance_message,
            ],
            'config_rotation_id' => (int) $s->config_rotation_id,
        ])->header('Cache-Control', 'no-store');
    }
}
