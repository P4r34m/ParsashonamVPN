<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiSecurityException;
use App\Http\Controllers\Controller;
use App\Services\Security\ConfigResponder;
use App\Services\Security\DeviceRequestGuard;
use Illuminate\Http\Request;

class ConfigController extends Controller
{
    public function __construct(
        private DeviceRequestGuard $guard,
        private ConfigResponder $responder,
    ) {
    }

    /** POST /api/v1/configs — پاسخ رمزنگاری‌شده‌ی double-DH را برمی‌گرداند. */
    public function __invoke(Request $request)
    {
        // تازگی زمان، امضا، ضد replay و محدودیت نرخ — همه در نگهبان مشترک
        [$body, $device] = $this->guard->verify($request, '/api/v1/configs');

        // کلید موقت کلاینت (مخصوص همین endpoint)
        if (! isset($body['ec']) || ! is_string($body['ec']) || $body['ec'] === '') {
            throw new ApiSecurityException('bad_request', 'missing field: ec', 400);
        }
        $ec = base64_decode((string) $body['ec'], true);
        if ($ec === false || strlen($ec) !== 32) {
            throw new ApiSecurityException('bad_request', 'ec must be base64 of 32 bytes', 400);
        }

        $envelope = $this->responder->build($device, $ec, ($body['refresh'] ?? false) === true);

        if ($device) {
            // پاکت ساخته شده؛ خطای نوشتن آمار نباید ۲۰۰ را به ۵۰۰ تبدیل کند. عمداً
            // report نمی‌شود: گزارشِ عادی آن را «خرابیِ دیتابیس، بحرانی، ۵۰۳» می‌خواند و
            // هشدارِ مسدودکننده پیش از پاسخِ موفق می‌فرستاد.
            rescue(fn () => $device->forceFill([
                'request_count' => $device->request_count + 1,
                'last_seen_at'  => now(),
            ])->saveQuietly(), function (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('device.stats_write_failed', ['error' => $e::class]);
            }, false);
        }

        return response($envelope, 200)
            ->header('Content-Type', 'application/octet-stream')
            ->header('Cache-Control', 'no-store');
    }
}
