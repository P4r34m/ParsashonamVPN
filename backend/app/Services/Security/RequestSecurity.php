<?php

namespace App\Services\Security;

use App\Exceptions\ApiSecurityException;
use Illuminate\Support\Facades\Cache;

/**
 * لایه‌ی L4: تازگی زمان، ضدِ replay (nonce یک‌بارمصرف)، و بررسی امضای ECDSA درخواست.
 */
class RequestSecurity
{
    /** رشته‌ی متعارف برای امضا/تأیید. باید دقیقاً با سمت کلاینت یکی باشد. */
    public static function stringToSign(string $method, string $path, int $ts, string $nonce, string $rawBody): string
    {
        return implode("\n", [
            strtoupper($method),
            $path,
            (string) $ts,
            $nonce,
            hash('sha256', $rawBody), // hex
        ]);
    }

    /** اختلاف ساعت کلاینت با سرور نباید از حد مجاز بیشتر باشد. ts بر حسب میلی‌ثانیه. */
    public function assertFreshTimestamp(int $tsMillis): void
    {
        $skew = (int) config('vpn.request.timestamp_skew', 60);
        $nowMs = (int) round(microtime(true) * 1000);

        if (abs($nowMs - $tsMillis) > $skew * 1000) {
            throw new ApiSecurityException('stale_timestamp', 'timestamp outside allowed window', 401);
        }
    }

    /** nonce فقط یک‌بار مجاز است؛ بار دوم = replay. از Cache atomic استفاده می‌کند. */
    public function assertNotReplayed(string $deviceId, string $nonce): void
    {
        $ttl = (int) config('vpn.request.nonce_ttl', 120);
        $key = "vpn:nonce:{$deviceId}:{$nonce}";

        // Cache::add اتمیک است: اگر کلید موجود باشد false برمی‌گرداند.
        if (! Cache::add($key, 1, $ttl)) {
            throw new ApiSecurityException('replay', 'nonce already used', 409);
        }
    }

    /**
     * تأیید امضای ECDSA-P256-SHA256 (DER) با کلید عمومی دستگاه (base64 از DER/SPKI).
     */
    public function verifySignature(string $stringToSign, string $signatureRaw, string $devicePublicKeyB64): void
    {
        $der = base64_decode($devicePublicKeyB64, true);
        if ($der === false) {
            throw new ApiSecurityException('bad_device_key', 'device public key not decodable', 403);
        }

        $pem = "-----BEGIN PUBLIC KEY-----\n"
            . chunk_split(base64_encode($der), 64, "\n")
            . "-----END PUBLIC KEY-----\n";

        $pub = openssl_pkey_get_public($pem);
        if ($pub === false) {
            throw new ApiSecurityException('bad_device_key', 'device public key invalid', 403);
        }

        $ok = openssl_verify($stringToSign, $signatureRaw, $pub, OPENSSL_ALGO_SHA256);

        if ($ok !== 1) {
            throw new ApiSecurityException('bad_signature', 'request signature invalid', 403);
        }
    }
}
