<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiException;
use App\Exceptions\ApiSecurityException;
use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\ServerKey;
use App\Services\AppUsage;
use App\Services\Panel\SubscriptionService;
use App\Services\Security\Attestation\PlayIntegrityVerifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class EnrollController extends Controller
{
    public function __construct(private PlayIntegrityVerifier $integrity)
    {
    }

    /** GET /api/v1/enroll/challenge — چالش یک‌بارمصرف صادر می‌کند. */
    public function challenge(): JsonResponse
    {
        $challenge = Str::random(43); // ~32B با انتروپی کافی
        Cache::put("vpn:challenge:{$challenge}", 1, now()->addMinutes(5));

        return response()->json(['challenge' => $challenge]);
    }

    /** POST /api/v1/enroll — دستگاه را پس از تأیید صحت ثبت می‌کند. */
    public function enroll(Request $request): JsonResponse
    {
        $data = $request->validate([
            'integrity_token' => ['required', 'string'],
            'challenge'       => ['required', 'string'],
            'sign_pub'        => ['required', 'string'],   // base64 SPKI/DER کلید P-256
            'platform'        => ['nullable', 'string', 'max:16'],
            'app_version'     => ['nullable', 'string', 'max:32'],
            // هشِ ANDROID_ID سمت اپ؛ خامش هرگز به سرور نمی‌آید
            'install_id'      => ['nullable', 'string', 'max:128'],
        ]);

        // چالش باید توسط ما صادر شده و یک‌بارمصرف باشد.
        if (! Cache::pull("vpn:challenge:{$data['challenge']}")) {
            throw new ApiSecurityException('bad_challenge', 'unknown or expired challenge', 403);
        }

        $result = $this->integrity->verify($data['integrity_token'], $data['challenge']);
        if (! $result->passed) {
            // دلیلِ خامِ verdict فقط در لاگ؛ کاربر متنِ کاتالوگ را می‌بیند
            throw new ApiSecurityException('attestation_failed', $result->reason ?? 'device attestation failed', 403);
        }

        // اگر سرور کلید فعال ندارد، همین‌جا شفاف شکست بده (نه اینکه بعداً /configs با 503 بترکد).
        if (! ServerKey::active()) {
            throw new ApiSecurityException('no_key', 'server not provisioned (run vpn:keygen)', 503);
        }

        $signHash = hash('sha256', trim($data['sign_pub']));
        $installHash = filled($data['install_id'] ?? null) ? hash('sha256', 'install:' . $data['install_id']) : null;
        $fresh = [
            'platform'           => $data['platform'] ?? 'android',
            'app_version'        => $data['app_version'] ?? null,
            'integrity_level'    => $result->level,
            'attest_fingerprint' => $result->fingerprint,
            'verified_until'     => now()->addDays((int) config('vpn.attestation.device_ttl_days', 30)),
        ];

        $device = DB::transaction(function () use ($data, $signHash, $installHash, $fresh) {
            // ۱) همان کلید = همان نصب (مثلاً بعد از انقضای ۳۰ روزه): همان ردیف تمدید
            //    می‌شود و همان کاربرِ پنل می‌ماند. تمدیدِ دوره فقط کارِ renew() است.
            $same = Device::query()->where('sign_pub_hash', $signHash)->orderByDesc('created_at')->orderByDesc('id')->lockForUpdate()->first();
            // ردیفِ «superseded» زنده نمی‌شود (کلیدِ قدیمی از بکاپ برگشته)؛ مسیرِ ۲ جایش را می‌گیرد
            if ($same !== null && $same->status !== 'superseded') {
                $this->refuseIfRevoked($same);
                $same->forceFill($fresh + [
                    'install_hash' => $installHash ?? $same->install_hash,
                    'analytics_key' => $same->analytics_key ?? $same->install_hash ?? $installHash ?? $signHash,
                ])->save();
                AppUsage::register($same);

                return $same;
            }

            // ۲) کلیدِ تازه ولی همان گوشی (پاک کردن داده / نصبِ دوباره): کاربرِ پنل و
            //    شمارِ تبلیغِ امروز به ردیفِ تازه منتقل می‌شود، نه اینکه سهمیه‌ی کامل بگیرد.
            $carry = [];
            if ($installHash !== null) {
                // id (UUIDv7) زمان‌مرتب است؛ created_at ثانیه‌ای است و دو ثبت‌نامِ یک ثانیه را جابه‌جا می‌کرد
                $prev = Device::query()->where('install_hash', $installHash)->orderByDesc('created_at')->orderByDesc('id')->lockForUpdate()->first();
                if ($prev !== null) {
                    $this->refuseIfRevoked($prev);
                    $carry = array_filter([
                        'panel_user_id'     => $prev->panel_user_id,
                        'panel_username'    => $prev->panel_username,
                        'panel_sub_version' => $prev->panel_sub_version,
                        'ads_watched_today' => $prev->ads_watched_today,
                        'ads_day'           => $prev->ads_day,
                        // وگرنه کاربرِ بی‌حجم با ثبت‌نامِ دوباره هنگامِ قطعیِ پنل سرورِ دستی می‌گرفت
                        'panel_status'      => $prev->panel_status,
                    ], fn ($v) => $v !== null);
                    // panel_username یکتاست؛ اول از ردیفِ قدیم برداشته شود
                    $prev->forceFill(['status' => 'superseded', 'panel_user_id' => null, 'panel_username' => null])->save();
                    Log::info('device.superseded', ['old' => substr((string) $prev->id, 0, 8)]);
                }
            }

            $created = Device::create($fresh + $carry + [
                'sign_public'   => $data['sign_pub'],
                'sign_pub_hash' => $signHash,
                'install_hash'  => $installHash,
                'analytics_key' => $prev->analytics_key ?? $installHash ?? $signHash,
                'watermark'     => (string) Str::uuid(),
                'status'        => 'active',
            ]);
            AppUsage::register($created);
            if (isset($prev) && $prev !== null) {
                SubscriptionService::carryLastGood($prev, $created);
            }

            return $created;
            // MySQL: FOR UPDATE روی hashِ ناموجود gap-lock می‌گیرد و دو ثبت‌نامِ هم‌زمان
            // در INSERT بن‌بست (1213) می‌شوند؛ لاراول با تلاشِ دوباره آن را حل می‌کند.
        }, 3);

        $key = ServerKey::active();

        return response()->json([
            'device_id'      => $device->id,
            'verified_until' => $device->verified_until->timestamp,
            'key_id'         => $key?->key_id,
        ]);
    }

    /** دستگاهی که ادمین مسدود کرده، با ثبت‌نامِ دوباره آزاد نمی‌شود. */
    private function refuseIfRevoked(Device $device): void
    {
        if ($device->status === 'revoked') {
            throw new ApiException('device_disabled', 'revoked device tried to re-enroll');
        }
    }
}
