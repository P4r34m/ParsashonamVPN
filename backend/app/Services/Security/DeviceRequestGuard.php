<?php

namespace App\Services\Security;

use App\Exceptions\ApiSecurityException;
use App\Models\Device;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * احراز هویتِ مشترکِ درخواست‌های دستگاه (کانفیگ، سهمیه، …).
 *
 * از ConfigController بیرون کشیده شد تا هر endpointِ تازه دقیقاً همان
 * تضمین‌ها را داشته باشد و کپیِ ناقصی از منطق امنیتی جایی جا نماند.
 * مسیر در رشته‌ی امضا هست، پس امضای یک endpoint روی دیگری قابل replay نیست.
 */
class DeviceRequestGuard
{
    public function __construct(private readonly RequestSecurity $security)
    {
    }

    /**
     * @param  string  $bucket  پیشوند محدودیت نرخ؛ خالی = همان کلیدهای قدیمیِ /configs
     * @return array{0: array<string,mixed>, 1: ?Device}  [بدنه‌ی JSON، دستگاه]
     */
    public function verify(
        Request $request,
        string $path,
        string $bucket = '',
        ?int $perMin = null,
        ?int $perDay = null,
        bool $requireSignature = false,
    ): array {
        $raw = $request->getContent();
        $body = json_decode($raw, true);

        if (! is_array($body)) {
            throw new ApiSecurityException('bad_request', 'body must be JSON', 400);
        }

        foreach (['device_id', 'ts', 'nonce'] as $f) {
            if (! isset($body[$f]) || $body[$f] === '') {
                throw new ApiSecurityException('bad_request', "missing field: {$f}", 400);
            }
        }

        // نوع پیش از cast: آرایه در (string) خطای «Array to string conversion» می‌داد →
        // ۵۰۰ و هشدارِ دروغینِ «باگ سرور» برای یک درخواستِ بی‌اعتبارِ ناشناس
        if (! is_string($body['device_id']) || ! is_string($body['nonce']) || ! is_numeric($body['ts'])) {
            throw new ApiSecurityException('bad_request', 'bad field types', 400);
        }

        $deviceId = (string) $body['device_id'];
        $nonce    = (string) $body['nonce'];
        $ts       = (int) $body['ts'];

        // ۱) تازگی زمان
        $this->security->assertFreshTimestamp($ts);

        // ۲) دستگاه و امضا
        $device = Device::find($deviceId);

        if ($requireSignature || (bool) config('vpn.request.require_signature', false)) {
            if (! $device || ! $device->isUsable() || ! $device->sign_public) {
                throw new ApiSecurityException('needs_reattest', 'device not enrolled or expired', 401);
            }
        }

        if ($device && $device->sign_public) {
            // هر دستگاهِ ثبت‌شده باید معتبر باشد (TTL/ابطال) حتی وقتی require_signature خاموش است.
            if (! $device->isUsable()) {
                throw new ApiSecurityException('needs_reattest', 'device expired or revoked', 401);
            }
            $stringToSign = RequestSecurity::stringToSign('POST', $path, $ts, $nonce, $raw);
            $sig = base64_decode((string) $request->header('X-Sig'), true);
            if ($sig === false || $sig === '') {
                throw new ApiSecurityException('bad_signature', 'missing X-Sig header', 403);
            }
            $this->security->verifySignature($stringToSign, $sig, $device->sign_public);
        }

        // ۳) ضد replay
        $this->security->assertNotReplayed($deviceId, $nonce);

        // ۴) محدودیت نرخ per-device
        $this->enforceRateLimit(
            $deviceId,
            $bucket,
            $perMin ?? (int) config('vpn.request.rate_per_minute', 6),
            $perDay ?? (int) config('vpn.request.rate_per_day', 200),
        );

        return [$body, $device];
    }

    private function enforceRateLimit(string $deviceId, string $bucket, int $perMin, int $perDay): void
    {
        $prefix = $bucket === '' ? 'vpn:rl:' : "vpn:rl:{$bucket}:";

        foreach ([["min:{$deviceId}", $perMin, 60], ["day:{$deviceId}", $perDay, 86400]] as [$k, $max, $decay]) {
            $key = $prefix . $k;
            if (RateLimiter::tooManyAttempts($key, $max)) {
                throw new ApiSecurityException('rate_limited', "per-device limit ({$k})", 429, RateLimiter::availableIn($key));
            }
            RateLimiter::hit($key, $decay);
        }
    }
}
