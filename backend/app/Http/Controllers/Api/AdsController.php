<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\AppSetting;
use App\Models\Device;
use App\Services\Ads\AdMobSsvVerifier;
use App\Services\Panel\AdCreditUncertain;
use App\Services\Panel\SubscriptionService;
use App\Services\Security\DeviceRequestGuard;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class AdsController extends Controller
{
    /** بلیت برای یک نشستِ تماشای تبلیغ کافی است، نه بیشتر. */
    private const TICKET_TTL = 7200;

    /** کال‌بک‌های گوگل ظرف چند ثانیه می‌رسند؛ این پنجره فقط دفاعِ لایه‌ی دوم است. */
    private const MAX_CALLBACK_AGE_MS = 3600 * 1000;

    public function __construct(
        private DeviceRequestGuard $guard,
        private SubscriptionService $subscriptions,
        private AdMobSsvVerifier $verifier,
    ) {
    }

    /**
     * POST /api/v1/ads/ticket — بلیتی که اپ به‌عنوان user_id به AdMob می‌دهد.
     *
     * چرا خودِ device_id نه: اپ این مقدار را آزادانه تعیین می‌کند، پس یک APK
     * پچ‌شده می‌توانست حجم را به حسابِ هر دستگاهِ دیگری واریز کند؛ و شناسه‌ی
     * دستگاه هم به گوگل لو می‌رفت. بلیت فقط از مسیرِ امضاشده‌ی خودِ دستگاه صادر
     * می‌شود و بیرون از سرورِ ما معنایی ندارد.
     */
    public function ticket(Request $request)
    {
        [, $device] = $this->guard->verify($request, '/api/v1/ads/ticket', 'ads', perMin: 10, perDay: 200);

        if ($device === null) {
            throw new ApiException('unknown_device', 'ad ticket for unenrolled device');
        }

        $ticket = Str::random(32);
        Cache::put("ad_ticket:{$ticket}", (string) $device->id, self::TICKET_TTL);

        return response()->json([
            'ticket'     => $ticket,
            'expires_in' => self::TICKET_TTL,
            'left_today' => $this->subscriptions->adsLeftToday($device),
        ])->header('Cache-Control', 'no-store');
    }

    /**
     * GET /api/v1/ads/ssv — کال‌بکِ امضاشده‌ی گوگل پس از تماشای کاملِ تبلیغ.
     *
     * قرارداد با گوگل: اگر ۲۰۰ نگیرد تا ۵ بار دوباره می‌فرستد. پس:
     *  - برای خطای «ماندگار» (امضای جعلی، دستگاه ناشناس، سقف پر) ۲۰۰ یا ۴۰۳ برمی‌گردد
     *    تا گوگل بی‌جهت تکرار نکند؛
     *  - فقط برای خطای «گذرا» (پنل قطع) ۵۰۳ برمی‌گردد تا تلاشِ بعدی پاداش را برساند.
     */
    public function ssv(Request $request)
    {
        // رشته‌ی خام، نه getQueryString(): آن یکی پارامترها را مرتب و re-encode می‌کند
        $raw = (string) $request->server('QUERY_STRING', '');
        $params = $this->verifier->verify($raw);

        if ($params === null) {
            Log::warning('admob.ssv_bad_signature');

            return response('invalid signature', 403);
        }

        $txn = $params['transaction_id'] ?? '';
        if ($txn === '') {
            return response('missing transaction_id', 400);
        }

        $ts = AdMobSsvVerifier::timestampMillis($params['timestamp'] ?? '');
        if ($ts === null || abs((int) round(microtime(true) * 1000) - $ts) > self::MAX_CALLBACK_AGE_MS) {
            return response('stale', 403);
        }

        if (! $this->adUnitMatches($params['ad_unit'] ?? '')) {
            Log::warning('admob.ssv_wrong_unit', ['ad_unit' => $params['ad_unit'] ?? null]);

            return response('ok', 200); // امضا معتبر است؛ فقط برای این اپ نیست
        }

        // ادعای اتمیکِ تراکنش. تکراری = قبلاً رسیدگی شده؛ ۲۰۰ تا گوگل رها کند.
        try {
            $rowId = DB::table('ad_rewards')->insertGetId([
                'transaction_id' => $txn,
                'ad_unit'        => $params['ad_unit'] ?? null,
                'outcome'        => 'pending',
                'created_at'     => now(),
                'updated_at'     => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            return response('ok', 200);
        }

        $deviceId = Cache::get('ad_ticket:' . ($params['user_id'] ?? ''));
        $device = $deviceId ? Device::find($deviceId) : null;

        // بلیت پیش از ثبت‌نامِ دوباره صادر شده: کاربرِ پنل و شمارِ تبلیغ به ردیفِ تازه‌ی
        // همین گوشی منتقل شده‌اند، پس پاداشِ تأییدشده‌ی گوگل هم باید همان‌جا برود
        if ($device !== null && $device->status === 'superseded' && $device->install_hash !== null) {
            $device = Device::query()->where('install_hash', $device->install_hash)->where('status', 'active')
                ->orderByDesc('created_at')->orderByDesc('id')->first();
        }
        if ($device !== null && $device->status !== 'active') {
            $device = null;
        }

        if ($device === null) {
            $this->settle($rowId, 'unknown_device', 0, null);

            return response('ok', 200); // تکرار کمکی نمی‌کند؛ بلیت منقضی یا جعلی است
        }

        try {
            $bytes = $this->subscriptions->creditAd($device);
        } catch (AdCreditUncertain $e) {
            // شاید حجم نشسته باشد و تأیید نشد: تکرارِ گوگل ممکن بود دو برابر بدهد، پس
            // ادعا می‌ماند و ۲۰۰ می‌دهیم؛ ادمین (تلگرام) خبردار می‌شود تا دستی بررسی کند.
            $this->settle($rowId, 'uncertain', 0, (string) $device->id);
            Log::error('admob.ssv_credit_uncertain', [
                'device' => substr((string) $device->id, 0, 8),
                'error'  => $e->getMessage(),
            ]);

            return response('ok', 200);
        } catch (\Throwable $e) {
            // پنل قطع است: ادعا را پس بگیر تا تلاشِ بعدیِ گوگل دوباره امتحان کند،
            // وگرنه تراکنش «رسیدگی‌شده» می‌ماند و پاداشِ کاربر برای همیشه گم می‌شد.
            DB::table('ad_rewards')->where('id', $rowId)->delete();
            Log::error('admob.ssv_credit_failed', [
                'device' => substr((string) $device->id, 0, 8),
                'error'  => $e::class . ': ' . $e->getMessage(),
            ]);

            return response('retry later', 503);
        }

        $this->settle($rowId, $bytes > 0 ? 'granted' : 'capped', $bytes, (string) $device->id);

        return response('ok', 200);
    }

    /**
     * ad_unit در کال‌بک فقط پسوند عددی است (مثلاً 5224354917)، نه شناسه‌ی کاملِ
     * ca-app-pub-…/5224354917 که در تنظیمات ذخیره شده؛ مقایسه‌ی مستقیم همیشه رد می‌شد.
     * اگر شناسه‌ای تنظیم نشده، بررسی نمی‌کنیم (محیط توسعه).
     */
    private function adUnitMatches(string $callbackUnit): bool
    {
        $configured = (string) AppSetting::current()->admob_rewarded_id;
        if ($configured === '') {
            return true;
        }
        $suffix = str_contains($configured, '/') ? substr($configured, strrpos($configured, '/') + 1) : $configured;

        return $callbackUnit === $suffix || $callbackUnit === $configured;
    }

    private function settle(int $rowId, string $outcome, int $bytes, ?string $deviceId): void
    {
        DB::table('ad_rewards')->where('id', $rowId)->update([
            'outcome'    => $outcome,
            'bytes'      => $bytes,
            'device_id'  => $deviceId,
            'updated_at' => now(),
        ]);
    }
}
