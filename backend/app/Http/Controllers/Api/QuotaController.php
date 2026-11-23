<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AppSetting;
use App\Services\Panel\SubscriptionService;
use App\Services\Security\DeviceRequestGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class QuotaController extends Controller
{
    public function __construct(
        private DeviceRequestGuard $guard,
        private SubscriptionService $subscriptions,
    ) {
    }

    /**
     * POST /api/v1/quota — وضعیت سهمیه‌ی دستگاه، برای نمایش در اپ.
     *
     * JSON ساده است نه پاکت رمزنگاری‌شده: هیچ کانفیگی در آن نیست. ولی احراز هویت
     * همان /configs را دارد (امضای دستگاه)، تا دستگاهی سهمیه‌ی دیگری را نخواند.
     *
     * sub_version کانالِ سبکِ هم‌گام‌سازی است: اپ آن را نگه می‌دارد و فقط وقتی
     * عوض شد سراغ /configs (که سنگین است) می‌رود.
     */
    public function __invoke(Request $request)
    {
        // اپ این را مرتب می‌پرسد، پس سهمیه‌ی نرخِ جدا و گشاده‌تری از /configs دارد
        [, $device] = $this->guard->verify($request, '/api/v1/quota', 'quota', perMin: 20, perDay: 3000);

        if ($device === null || ! SubscriptionService::enabled()) {
            return $this->json(['enabled' => false]);
        }

        try {
            $user = $this->subscriptions->user($device);
        } catch (\Throwable $e) {
            // پنل قطع است: اپ باید بداند سهمیه «نامعلوم» است، نه اینکه تمام شده
            Log::warning('panel.quota_failed', [
                'device' => substr((string) $device->id, 0, 8),
                'error'  => $e::class,
            ]);

            return $this->json([
                'enabled'     => true,
                'available'   => false,
                'sub_version' => (int) $device->fresh()->panel_sub_version,
            ]);
        }

        $s = AppSetting::current();

        return $this->json([
            'enabled'     => true,
            'available'   => true,
            'sub_version' => (int) $device->fresh()->panel_sub_version,
            'quota'       => $user->toClientArray(),
            'ads'         => [
                'reward_bytes' => (int) $s->ad_reward_bytes,
                // null یعنی بی‌سقف
                'left_today'   => $this->subscriptions->adsLeftToday($device),
            ],
        ]);
    }

    private function json(array $data)
    {
        return response()->json($data)->header('Cache-Control', 'no-store');
    }
}
