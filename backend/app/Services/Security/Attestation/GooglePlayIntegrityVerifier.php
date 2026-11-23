<?php

namespace App\Services\Security\Attestation;

use App\Exceptions\ApiException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * تأییدکننده‌ی production برای Google Play Integrity.
 *
 * توکن را با REST API گوگل decode می‌کند (decodeIntegrityToken) و سپس محتوای آن را
 * با evaluatePayload() بررسی می‌کند. فقط به ext-openssl + کلاینت Http لاراول نیاز دارد
 * (احراز OAuth سرویس‌اکانت با امضای JWT انجام می‌شود؛ بدون بسته‌ی سنگین).
 *
 * راه‌اندازی:
 *   - در Play Console → Integrity API فعال، و سرویس‌اکانت با دسترسی بسازید.
 *   - VPN_GOOGLE_CREDENTIALS = مسیر json سرویس‌اکانت
 *   - VPN_APK_CERT_SHA256 = دایجست(های) گواهی امضای APK (base64url، با کاما)
 */
class GooglePlayIntegrityVerifier implements PlayIntegrityVerifier
{
    public function __construct(
        private string $packageName,
        private ?string $credentialsPath,
        private array $expectedCertSha256,
        private int $maxAgeSeconds = 300,
    ) {
    }

    public function verify(string $token, string $challenge): IntegrityResult
    {
        $payload = $this->decodeToken($token);
        if ($payload === null) {
            // گوگل گفت این توکن قابل‌decode نیست: توکنِ جعلی/خراب = تقصیرِ کلاینت
            return IntegrityResult::fail('token not decodable');
        }

        return $this->evaluatePayload($payload, $challenge);
    }

    /**
     * هسته‌ی امنیتی و تست‌پذیر: بررسی محتوای decode‌شده‌ی توکن.
     * هیچ I/O ندارد تا با payloadهای ساختگی unit-test شود.
     *
     * @param array<string,mixed> $payload خروجی tokenPayloadExternal
     */
    public function evaluatePayload(array $payload, string $challenge, ?int $nowMs = null): IntegrityResult
    {
        $req = $payload['requestDetails'] ?? [];
        $appI = $payload['appIntegrity'] ?? [];
        $devI = $payload['deviceIntegrity'] ?? [];

        // 1) challenge: در Standard به‌صورت requestHash، در Classic به‌صورت nonce می‌آید.
        $bound = (string) ($req['requestHash'] ?? $req['nonce'] ?? '');
        if (! hash_equals($challenge, $bound)) {
            return IntegrityResult::fail('challenge mismatch');
        }

        // 2) نام بسته
        if (($req['requestPackageName'] ?? null) !== $this->packageName) {
            return IntegrityResult::fail('package name mismatch');
        }

        // 3) تازگی زمان
        $ts = (int) ($req['timestampMillis'] ?? 0);
        $now = $nowMs ?? (int) round(microtime(true) * 1000);
        if ($ts <= 0 || abs($now - $ts) > $this->maxAgeSeconds * 1000) {
            return IntegrityResult::fail('token timestamp stale');
        }

        // 4) اپ توسط Play شناخته شده باشد
        if (($appI['appRecognitionVerdict'] ?? null) !== 'PLAY_RECOGNIZED') {
            return IntegrityResult::fail('app not PLAY_RECOGNIZED');
        }

        // 5) دایجست گواهی امضا (در صورت پیکربندی)
        if (! empty($this->expectedCertSha256)) {
            $digests = (array) ($appI['certificateSha256Digest'] ?? []);
            if (empty(array_intersect($this->expectedCertSha256, $digests))) {
                return IntegrityResult::fail('APK signing certificate mismatch');
            }
        }

        // 6) صحت دستگاه: باید STRONG را داشته باشد
        $verdicts = (array) ($devI['deviceRecognitionVerdict'] ?? []);
        if (! in_array('MEETS_STRONG_INTEGRITY', $verdicts, true)) {
            return IntegrityResult::fail('device does not meet STRONG integrity');
        }

        // اثرانگشت برای خوشه‌بندی keybox/فارم (بدون افشای PII)
        $fingerprint = substr(hash('sha256', implode(',', $verdicts).'|'.implode(',', (array) ($appI['certificateSha256Digest'] ?? []))), 0, 32);

        return IntegrityResult::pass('MEETS_STRONG_INTEGRITY', $fingerprint);
    }

    /**
     * فراخوانی Google Play Integrity REST برای decode توکن.
     *
     * خرابی‌ها تفکیک می‌شوند، چون معنایشان فرق دارد:
     *  - ۴۰۰ (INVALID_ARGUMENT): توکن جعلی/خراب → null → attestation_failed (۴۰۳، تقصیرِ کلاینت)
     *  - قطعی/۴۲۹/۵xx گوگل → attestation_unavailable (۵۰۳، خرابیِ گذرای ما)
     *  - ۴۰۱/۴۰۳/۴۰۴، اعتبارنامه‌ی ناقص → misconfigured (۵۰۳، بحرانی: هیچ‌کس ثبت‌نام نمی‌شود)
     * قبلاً همه RuntimeException خام بودند → ۵۰۰ و هشدارِ «باگ» با هر توکنِ جعلیِ ناشناس.
     *
     * @return array<string,mixed>|null tokenPayloadExternal؛ null = توکن قابل‌decode نیست
     */
    protected function decodeToken(string $token): ?array
    {
        if (! $this->credentialsPath || ! is_file($this->credentialsPath)) {
            throw new ApiException('misconfigured', 'VPN_GOOGLE_CREDENTIALS not set or file missing');
        }

        $accessToken = $this->accessToken();

        $url = "https://playintegrity.googleapis.com/v1/{$this->packageName}:decodeIntegrityToken";
        $res = $this->call(fn () => Http::withToken($accessToken)->timeout(10)->connectTimeout(5)
            ->asJson()->post($url, ['integrity_token' => $token]), 'decodeIntegrityToken');

        if ($res->status() === 400) {
            return null;
        }
        $this->assertOk($res, 'decodeIntegrityToken');

        return (array) $res->json('tokenPayloadExternal', []);
    }

    private function call(\Closure $send, string $what): Response
    {
        try {
            return $send();
        } catch (ConnectionException $e) {
            throw new ApiException('attestation_unavailable', "{$what}: google unreachable", previous: $e);
        }
    }

    private function assertOk(Response $res, string $what): void
    {
        if ($res->successful()) {
            return;
        }
        $status = $res->status();
        throw new ApiException(
            $status === 429 || $status >= 500 ? 'attestation_unavailable' : 'misconfigured',
            "{$what} http {$status}",
            ['google_status' => $status],
        );
    }

    /** توکن دسترسی OAuth از سرویس‌اکانت (JWT bearer grant، امضا با ext-openssl). */
    protected function accessToken(): string
    {
        $raw = @file_get_contents($this->credentialsPath);
        $creds = is_string($raw) ? json_decode($raw, true) : null;
        if (! is_array($creds) || ! isset($creds['client_email'], $creds['private_key'])) {
            throw new ApiException('misconfigured', 'google service-account json malformed');
        }
        $now = time();

        $claim = [
            'iss'   => $creds['client_email'],
            'scope' => 'https://www.googleapis.com/auth/playintegrity',
            'aud'   => 'https://oauth2.googleapis.com/token',
            'iat'   => $now,
            'exp'   => $now + 3600,
        ];

        $segments = [
            $this->b64url(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])),
            $this->b64url(json_encode($claim)),
        ];
        $signingInput = implode('.', $segments);
        // کلیدِ خراب (مثلاً «\n» لفظی به‌جای خط‌جدید) هشدار می‌دهد و لاراول آن را به
        // ErrorException (۵۰۰) تبدیل می‌کرد پیش از اینکه false برگردد؛ پس با @ و از قبل
        $pk = is_string($creds['private_key']) ? @openssl_pkey_get_private($creds['private_key']) : false;
        if ($pk === false || ! @openssl_sign($signingInput, $sig, $pk, OPENSSL_ALGO_SHA256)) {
            throw new ApiException('misconfigured', 'google service-account key not usable');
        }
        $jwt = $signingInput.'.'.$this->b64url($sig);

        $res = $this->call(fn () => Http::asForm()->timeout(10)->connectTimeout(5)->post('https://oauth2.googleapis.com/token', [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion'  => $jwt,
        ]), 'oauth');
        $this->assertOk($res, 'oauth');

        return (string) $res->json('access_token');
    }

    private function b64url(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
