<?php

namespace Tests\Unit;

use App\Services\Security\ConfigEnvelope;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * تست واحدِ هسته‌ی رمزنگاری double-DH (ConfigEnvelope).
 *
 * کاملاً PHP خالص است: نه HTTP، نه DB، نه بوت‌استرپِ لاراول.
 * context و version صراحتاً به سازنده داده می‌شوند تا به config() وابسته نباشیم.
 */
class ConfigEnvelopeTest extends TestCase
{
    private const CONTEXT = 'noxvpn/v1/kdf';
    private const VERSION = 0x01;
    private const KEY_ID = 7;

    private ConfigEnvelope $env;

    /** کلید استاتیک سرور: [secret, public] */
    private string $sSecret;
    private string $sPublic;

    /** جفت‌کلید موقتِ کلاینت */
    private string $cSecret;
    private string $cPublic;

    protected function setUp(): void
    {
        parent::setUp();

        if (! extension_loaded('sodium')) {
            $this->markTestSkipped('libsodium extension not available');
        }

        $this->env = new ConfigEnvelope(self::CONTEXT, self::VERSION);

        [$this->sSecret, $this->sPublic] = ConfigEnvelope::generateStaticKeypair();

        // جفت‌کلید موقت کلاینت طبق دستور: random_bytes(32) + scalarmult_base
        $this->cSecret = random_bytes(32);
        $this->cPublic = sodium_crypto_scalarmult_base($this->cSecret);
    }

    private function sealSample(string $plaintext): string
    {
        return $this->env->seal(
            $plaintext,
            $this->cPublic,
            self::KEY_ID,
            $this->sSecret,
            $this->sPublic,
        );
    }

    /** (1) رفت‌وبرگشتِ seal→open دقیقاً همان plaintext را برمی‌گرداند. */
    public function test_seal_open_round_trip_returns_exact_plaintext(): void
    {
        $plaintext = '{"servers":["a","b"],"ttl":3600,"blob":"' . bin2hex(random_bytes(64)) . '"}';

        $envelope = $this->sealSample($plaintext);
        $result = $this->env->open($envelope, $this->cSecret, $this->sPublic);

        $this->assertSame($plaintext, $result['plaintext']);
        $this->assertSame(self::VERSION, $result['version']);
        $this->assertSame(self::KEY_ID, $result['key_id']);
    }

    /** (2) دستکاریِ آخرین بایتِ ciphertext باعث می‌شود open استثنا بیندازد. */
    public function test_tampering_last_ciphertext_byte_makes_open_throw(): void
    {
        $envelope = $this->sealSample('super-secret-config');

        $last = strlen($envelope) - 1;
        $envelope[$last] = chr(ord($envelope[$last]) ^ 0x01);

        $this->expectException(RuntimeException::class);
        $this->env->open($envelope, $this->cSecret, $this->sPublic);
    }

    /** (3) دستکاریِ ناحیه‌ی es_pub (بایت ۵) باعث می‌شود open استثنا بیندازد. */
    public function test_tampering_es_pub_region_makes_open_throw(): void
    {
        $envelope = $this->sealSample('super-secret-config');

        // بایت ۵ = اولین بایتِ es_pub (بازه‌ی [5..36]).
        $envelope[5] = chr(ord($envelope[5]) ^ 0x01);

        $this->expectException(RuntimeException::class);
        $this->env->open($envelope, $this->cSecret, $this->sPublic);
    }

    /** (4) باز کردن با کلید عمومیِ استاتیکِ اشتباهِ سرور استثنا می‌اندازد. */
    public function test_open_with_wrong_server_static_public_throws(): void
    {
        $envelope = $this->sealSample('super-secret-config');

        [, $wrongServerPublic] = ConfigEnvelope::generateStaticKeypair();

        $this->expectException(RuntimeException::class);
        $this->env->open($envelope, $this->cSecret, $wrongServerPublic);
    }

    /** (5) باز کردن با کلید خصوصیِ موقتِ متفاوتِ کلاینت استثنا می‌اندازد. */
    public function test_open_with_different_client_ephemeral_secret_throws(): void
    {
        $envelope = $this->sealSample('super-secret-config');

        $otherClientSecret = random_bytes(32);

        $this->expectException(RuntimeException::class);
        $this->env->open($envelope, $otherClientSecret, $this->sPublic);
    }

    /** (6) کلید عمومیِ موقتِ همه‌صفرِ کلاینت (نقطه‌ی مرتبه‌کوچک) باعث می‌شود seal استثنا بیندازد. */
    public function test_all_zero_client_ephemeral_public_makes_seal_throw(): void
    {
        $zeroPub = str_repeat("\0", 32);

        $this->expectException(RuntimeException::class);
        $this->env->seal(
            'super-secret-config',
            $zeroPub,
            self::KEY_ID,
            $this->sSecret,
            $this->sPublic,
        );
    }
}
