<?php

namespace App\Services\Ads;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * تأییدِ امضای کال‌بک‌های AdMob SSV (پاداش تبلیغ جایزه‌دار).
 *
 * گوگل پارامترها را به URL ما می‌چسباند و دو پارامتر آخر همیشه signature و key_id
 * هستند. محتوای امضاشده دقیقاً رشته‌ی خامِ query *پیش از* «&signature=» است؛ امضا
 * ECDSA روی P-256 با SHA-256، به‌صورت DER و base64url.
 *
 * منبعِ کلیدها قابل تزریق است تا تست بدون شبکه با یک جفت‌کلیدِ محلی امضا کند.
 */
class AdMobSsvVerifier
{
    public const KEYS_URL = 'https://www.gstatic.com/admob/reward/verifier-keys.json';

    /** @param  (Closure(): array<string,string>)|null  $keyProvider  keyId => PEM */
    public function __construct(private readonly ?Closure $keyProvider = null)
    {
    }

    /**
     * @param  string  $rawQuery  $_SERVER['QUERY_STRING'] دست‌نخورده.
     *                            هرگز Request::getQueryString(): Symfony پارامترها را
     *                            مرتب و دوباره encode می‌کند و امضا همیشه رد می‌شود.
     * @return array<string,string>|null  پارامترهای تأییدشده، یا null اگر نامعتبر
     */
    public function verify(string $rawQuery): ?array
    {
        $pos = strpos($rawQuery, '&signature=');
        if ($pos === false) {
            return null;
        }

        $message = substr($rawQuery, 0, $pos);
        parse_str(substr($rawQuery, $pos + 1), $tail);
        $signature = isset($tail['signature']) ? self::b64url((string) $tail['signature']) : null;
        $keyId = isset($tail['key_id']) ? (string) $tail['key_id'] : '';

        if ($signature === null || $keyId === '') {
            return null;
        }

        $pem = $this->keys()[$keyId] ?? null;
        if ($pem === null) {
            // کلید تازه‌ای که هنوز در کش نیست: یک بار به‌روزرسانی اجباری
            $pem = $this->keys(refresh: true)[$keyId] ?? null;
        }
        if ($pem === null) {
            Log::warning('admob.ssv_unknown_key', ['key_id' => $keyId]);

            return null;
        }

        if (openssl_verify($message, $signature, $pem, OPENSSL_ALGO_SHA256) !== 1) {
            return null;
        }

        parse_str($message, $params);

        return array_map('strval', $params);
    }

    /**
     * مُهر زمانِ کال‌بک به میلی‌ثانیه. مستندات می‌گوید میلی‌ثانیه ولی مقادیر واقعی
     * ۱۶ رقمی‌اند (میکروثانیه)؛ پس از روی تعداد رقم تشخیص می‌دهیم نه با فرض.
     */
    public static function timestampMillis(string $ts): ?int
    {
        if (! ctype_digit($ts)) {
            return null;
        }
        $n = (int) $ts;

        return match (true) {
            strlen($ts) >= 16 => intdiv($n, 1000),   // میکروثانیه
            strlen($ts) >= 13 => $n,                 // میلی‌ثانیه
            default           => $n * 1000,          // ثانیه
        };
    }

    /**
     * کلیدها ۲۴ ساعت کش می‌شوند (توصیه‌ی گوگل). نسخه‌ی «آخرین سالم» ۳۰ روز می‌ماند،
     * چون اگر سرور موقتاً به gstatic نرسد، رد کردنِ همه‌ی پاداش‌ها بدترین نتیجه است.
     *
     * @return array<string,string> keyId => PEM
     */
    private function keys(bool $refresh = false): array
    {
        if ($this->keyProvider !== null) {
            return ($this->keyProvider)();
        }

        if (! $refresh && ($cached = Cache::get('admob:ssv_keys'))) {
            return $cached;
        }

        try {
            $res = Http::timeout(8)->acceptJson()->get(self::KEYS_URL);
            $keys = [];
            foreach ((array) ($res->json('keys') ?? []) as $k) {
                if (isset($k['keyId'], $k['pem'])) {
                    $keys[(string) $k['keyId']] = (string) $k['pem'];
                }
            }
            if ($keys !== []) {
                Cache::put('admob:ssv_keys', $keys, now()->addDay());
                Cache::put('admob:ssv_keys_last_good', $keys, now()->addDays(30));

                return $keys;
            }
        } catch (\Throwable $e) {
            Log::error('admob.ssv_keys_fetch_failed', ['error' => $e->getMessage()]);
        }

        return (array) Cache::get('admob:ssv_keys_last_good', []);
    }

    private static function b64url(string $v): ?string
    {
        $v = strtr($v, '-_', '+/');
        $pad = strlen($v) % 4;
        if ($pad > 0) {
            $v .= str_repeat('=', 4 - $pad);
        }
        $out = base64_decode($v, true);

        return $out === false || $out === '' ? null : $out;
    }
}
