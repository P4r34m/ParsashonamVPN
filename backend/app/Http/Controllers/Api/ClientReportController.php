<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\ClientReport;
use App\Services\Security\DeviceRequestGuard;
use App\Services\Telegram\TelegramFormatter;
use App\Services\Telegram\TelegramMessage;
use App\Services\Telegram\TelegramNotifier;
use App\Services\Telegram\TelegramSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * POST /api/v1/client-report — خطای سمت اپ (کرش، اتصالی که گیر کرد، …).
 *
 * دقیقاً مثل /configs احراز می‌شود (امضا + nonce + تازگی زمان): یک اندپوینت باز
 * که مستقیم به چت ادمین وصل است، بلندگوی رایگانِ هر کسی است که آدرس سرور را
 * دارد. سهمیه‌اش هم سخت‌تر از همه است.
 */
class ClientReportController extends Controller
{
    public function __construct(
        private DeviceRequestGuard $guard,
        private TelegramNotifier $telegram,
    ) {
    }

    public function __invoke(Request $request): JsonResponse
    {
        [$body, $device] = $this->guard->verify($request, '/api/v1/client-report', 'report', perMin: 3, perDay: 20);

        if ($device === null) {
            throw new ApiException('unknown_device', 'report from unenrolled device');
        }

        $data = Validator::make($body, [
            'code'        => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_.\-]+$/'],
            'message'     => ['required', 'string', 'max:500'],
            'stack'       => ['nullable', 'string', 'max:4000'],
            'app_version' => ['nullable', 'string', 'max:32'],
            'fatal'       => ['nullable', 'boolean'],
        ])->validate();

        // متن کلاینت ممکن است لینک کانفیگ یا توکن داشته باشد → قبل از ذخیره پاک شود
        $message = TelegramFormatter::redact($data['message']);
        $stack = isset($data['stack']) ? TelegramFormatter::redact($data['stack']) : null;

        // یک باگ = یک ردیف؛ تکرارها فقط hits را بالا می‌برند
        $fingerprint = sha1(implode('|', [
            $data['code'],
            preg_replace('/\d+/', 'N', $message),
            $data['app_version'] ?? '',
        ]));

        $report = ClientReport::query()->firstOrCreate(['fingerprint' => $fingerprint], [
            'device_id'   => $device->id,
            'code'        => $data['code'],
            'app_version' => $data['app_version'] ?? $device->app_version,
            'message'     => mb_substr($message, 0, 500),
            'stack'       => $stack,
            'hits'        => 0,
        ]);
        $report->increment('hits');

        // منطق ضد سیل فقط یک جا است: خود Notifier با dedupe تصمیم می‌گیرد
        if (TelegramSettings::load()->reportClients) {
            $this->telegram->notify(new TelegramMessage(
                event: 'خطای سمت اپ',
                level: ($data['fatal'] ?? false) ? 'critical' : 'error',
                reason: $message,
                code: $data['code'],
                endpoint: 'app',
                deviceId: (string) $device->id,
                extra: ['نسخه' => $data['app_version'] ?? '—', 'تعداد کل' => (string) $report->hits],
                details: $stack,
                category: 'app',
            ));
        }

        return response()->json(['ok' => true])->header('Cache-Control', 'no-store');
    }
}
