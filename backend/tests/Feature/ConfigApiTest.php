<?php

namespace Tests\Feature;

use App\Models\Server;
use App\Models\ServerKey;
use App\Services\Security\ConfigEnvelope;
use App\Services\Security\RequestSecurity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * تست فیچرِ end-to-end مسیر کانفیگ (NOX-DEFENSE).
 *
 * این تست دقیقاً نقش کلاینت (اپ موبایل) را بازی می‌کند:
 *   1) GET  /api/v1/enroll/challenge   → گرفتن چالش یک‌بارمصرف
 *   2) POST /api/v1/enroll             → ثبت دستگاه با کلید امضای ECDSA P-256
 *   3) POST /api/v1/configs            → پاکت double-DH را می‌گیرد و مستقلاً رمزگشایی می‌کند
 *
 * درایور attestation در محیط تست 'null' است (NullPlayIntegrityVerifier) پس هر
 * integrity_token پذیرفته می‌شود. require_signature پیش‌فرض false است، اما چون
 * دستگاهِ ثبت‌شده sign_public دارد، کنترلر امضای هر درخواست را بررسی می‌کند —
 * بنابراین امضاها باید واقعاً معتبر باشند.
 */
class ConfigApiTest extends TestCase
{
    use RefreshDatabase;

    /** مسیر openssl.cnf برای این ماشین (لازم برای تولید کلید EC روی ویندوز/Laragon). */
    private const OPENSSL_CNF = 'C:/laragon/bin/php/php-8.3.23-Win32-vs16-x64/extras/ssl/openssl.cnf';

    private const KEY_ID = 1;

    /** کلید عمومی استاتیک X25519 سرور (خام، ۳۲ بایت) — کلاینت با آن envelope را باز می‌کند. */
    private string $serverStaticPublic;

    protected function setUp(): void
    {
        parent::setUp();

        if (! extension_loaded('sodium') || ! extension_loaded('openssl')) {
            $this->markTestSkipped('sodium/openssl extensions are required');
        }

        // --- کلید استاتیک فعالِ سرور (شبیه‌سازی vpn:keygen) ---
        [$secret, $public] = ConfigEnvelope::generateStaticKeypair();
        $this->serverStaticPublic = $public;

        ServerKey::create([
            'key_id'        => self::KEY_ID,
            'x25519_public' => base64_encode($public),
            'x25519_secret' => base64_encode($secret), // کست encrypted روی مدل at-rest رمزش می‌کند
            'status'        => 'active',
        ]);

        // --- دو سرورِ فعال ---
        Server::create([
            'name'         => 'Germany #1',
            'country_code' => 'DE',
            'country_name' => 'Germany',
            'protocol'     => 'vless',
            'config'       => 'vless://11111111-1111-1111-1111-111111111111@de1.example:443?security=tls#Germany-1',
            'is_active'    => true,
            'sort_order'   => 1,
        ]);

        Server::create([
            'name'         => 'Netherlands #1',
            'country_code' => 'NL',
            'country_name' => 'Netherlands',
            'protocol'     => 'vless',
            'config'       => 'vless://22222222-2222-2222-2222-222222222222@nl1.example:443?security=tls#Netherlands-1',
            'is_active'    => true,
            'sort_order'   => 2,
        ]);
    }

    /** پاسخِ موفق: پاکت باینری برمی‌گردد و پس از رمزگشایی، کانفیگ‌ها داخل آن هستند. */
    public function test_configs_endpoint_returns_decryptable_envelope_with_configs(): void
    {
        [$deviceId, $signKey] = $this->enrollDevice();

        $clientEphSecret = random_bytes(SODIUM_CRYPTO_SCALARMULT_SCALARBYTES);
        [$raw, $xSig] = $this->buildSignedRequest(
            $deviceId,
            $signKey,
            $clientEphSecret,
            $this->nowMs(),
            $this->freshNonce(),
        );

        $response = $this->postConfigs($raw, $xSig);
        $response->assertStatus(200);
        $response->assertHeader('Content-Type', 'application/octet-stream');

        // رمزگشایی مستقل با کلید موقتِ کلاینت و کلید عمومی استاتیک سرور.
        $envelope = new ConfigEnvelope();
        $opened = $envelope->open($response->getContent(), $clientEphSecret, $this->serverStaticPublic);

        $payload = json_decode($opened['plaintext'], true);

        $this->assertIsArray($payload);
        $this->assertArrayHasKey('configs', $payload);
        $this->assertIsArray($payload['configs']);
        $this->assertCount(2, $payload['configs']);

        $names = array_column($payload['configs'], 'name');
        $this->assertContains('Germany #1', $names);
        $this->assertContains('Netherlands #1', $names);

        // پیلود رمزگشایی‌شده باید URI کاملِ کانفیگِ رمزنگاری‌شده‌ی at-rest را برگرداند.
        $configs = array_column($payload['configs'], 'config', 'name');
        $this->assertStringContainsString('vless://', $configs['Germany #1']);
    }

    /** ارسال دوباره‌ی همان nonce (replay) باید 409 بدهد. */
    public function test_replaying_same_nonce_returns_409(): void
    {
        [$deviceId, $signKey] = $this->enrollDevice();

        $clientEphSecret = random_bytes(SODIUM_CRYPTO_SCALARMULT_SCALARBYTES);
        [$raw, $xSig] = $this->buildSignedRequest(
            $deviceId,
            $signKey,
            $clientEphSecret,
            $this->nowMs(),
            $this->freshNonce(),
        );

        // بار اول موفق است و nonce را مصرف می‌کند.
        $this->postConfigs($raw, $xSig)->assertStatus(200);

        // بارِ دومِ دقیقاً همان درخواست (همان nonce) → replay → 409.
        $replay = $this->postConfigs($raw, $xSig);
        $replay->assertStatus(409);
        $replay->assertJson(['error' => 'replay']);
    }

    /** امضای نامعتبر (X-Sig غلط) باید 403 بدهد. */
    public function test_garbage_signature_returns_403(): void
    {
        [$deviceId, $signKey] = $this->enrollDevice();

        $clientEphSecret = random_bytes(SODIUM_CRYPTO_SCALARMULT_SCALARBYTES);
        // بدنه معتبر است، اما امضا روی رشته‌ای بی‌ربط ساخته شده → DER معتبرِ ولی نامنطبق.
        [$raw] = $this->buildSignedRequest(
            $deviceId,
            $signKey,
            $clientEphSecret,
            $this->nowMs(),
            $this->freshNonce(),
        );

        openssl_sign('this-is-not-the-canonical-string', $wrongSig, $signKey, OPENSSL_ALGO_SHA256);

        $response = $this->postConfigs($raw, base64_encode($wrongSig));
        $response->assertStatus(403);
        $response->assertJson(['error' => 'bad_signature']);
    }

    /** timestamp کهنه (اکنون منهای ۵ دقیقه) باید 401 بدهد. */
    public function test_stale_timestamp_returns_401(): void
    {
        [$deviceId, $signKey] = $this->enrollDevice();

        $clientEphSecret = random_bytes(SODIUM_CRYPTO_SCALARMULT_SCALARBYTES);
        $staleTs = $this->nowMs() - (5 * 60 * 1000);

        // امضا معتبر ساخته می‌شود؛ اما بررسیِ تازگیِ زمان قبل از امضا اجرا می‌شود.
        [$raw, $xSig] = $this->buildSignedRequest(
            $deviceId,
            $signKey,
            $clientEphSecret,
            $staleTs,
            $this->freshNonce(),
        );

        $response = $this->postConfigs($raw, $xSig);
        $response->assertStatus(401);
        $response->assertJson(['error' => 'stale_timestamp']);
    }

    // ---------------------------------------------------------------------
    // کمک‌کننده‌ها
    // ---------------------------------------------------------------------

    /**
     * ثبت یک دستگاهِ تازه؛ کلید امضای ECDSA P-256 تولید می‌کند.
     *
     * @return array{0:string,1:\OpenSSLAsymmetricKey}  [device_id, private-sign-key]
     */
    private function enrollDevice(): array
    {
        $challenge = $this->getJson('/api/v1/enroll/challenge')->json('challenge');
        $this->assertNotEmpty($challenge, 'challenge should be issued');

        $opts = [
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name'       => 'prime256v1',
        ];
        if (is_file(self::OPENSSL_CNF)) {
            $opts['config'] = self::OPENSSL_CNF;
        }

        $signKey = openssl_pkey_new($opts);
        $this->assertNotFalse($signKey, 'EC P-256 keygen failed (check openssl.cnf path)');

        $details = openssl_pkey_get_details($signKey);
        // SPKI/DER کلید عمومی → base64 (همان قالبی که کنترلر انتظار دارد).
        $spkiDer = base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', $details['key']), true);
        $signPub = base64_encode($spkiDer);

        $resp = $this->postJson('/api/v1/enroll', [
            'integrity_token' => 'dev',
            'challenge'       => $challenge,
            'sign_pub'        => $signPub,
            'platform'        => 'android',
            'app_version'     => '1.0.0',
        ]);

        $resp->assertStatus(200);
        $resp->assertJsonStructure(['device_id', 'verified_until', 'key_id']);
        $resp->assertJson(['key_id' => self::KEY_ID]);

        return [(string) $resp->json('device_id'), $signKey];
    }

    /**
     * بدنه‌ی JSON خام و هدر X-Sig معتبر را برای /configs می‌سازد.
     *
     * نکته‌ی حیاتی: دقیقاً همان $raw که هش و امضا می‌شود باید ارسال شود، چون
     * رشته‌ی متعارف شامل sha256(rawBody) است.
     *
     * @return array{0:string,1:string}  [rawJsonBody, base64Signature]
     */
    private function buildSignedRequest(
        string $deviceId,
        \OpenSSLAsymmetricKey $signKey,
        string $clientEphSecret,
        int $ts,
        string $nonce,
    ): array {
        $clientEphPub = sodium_crypto_scalarmult_base($clientEphSecret);

        $body = [
            'device_id' => $deviceId,
            'ec'        => base64_encode($clientEphPub),
            'ts'        => $ts,
            'nonce'     => $nonce,
        ];
        $raw = json_encode($body, JSON_UNESCAPED_SLASHES);

        $stringToSign = RequestSecurity::stringToSign('POST', '/api/v1/configs', $ts, $nonce, $raw);
        openssl_sign($stringToSign, $sig, $signKey, OPENSSL_ALGO_SHA256);

        return [$raw, base64_encode($sig)];
    }

    /** POST خام به /configs با هدر X-Sig. */
    private function postConfigs(string $raw, string $xSig): \Illuminate\Testing\TestResponse
    {
        $server = [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_SIG'  => $xSig,
            'CONTENT_TYPE' => 'application/json',
        ];

        return $this->call('POST', '/api/v1/configs', [], [], [], $server, $raw);
    }

    private function nowMs(): int
    {
        return (int) round(microtime(true) * 1000);
    }

    private function freshNonce(): string
    {
        return base64_encode(random_bytes(16));
    }
}
