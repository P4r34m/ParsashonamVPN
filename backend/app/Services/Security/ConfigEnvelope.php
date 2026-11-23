<?php

namespace App\Services\Security;

use RuntimeException;
use SodiumException;

/**
 * پاکت رمزنگاری double-DH (لایه L2 در NOX-DEFENSE).
 *
 * محرمانگی و اصالتِ پیلود کانفیگ را مستقل از TLS تضمین می‌کند:
 *   dh_ee = X25519(server_ephemeral, client_ephemeral)  → forward secrecy
 *   dh_es = X25519(server_static,    client_ephemeral)  → احراز هویت سرور
 *   k     = BLAKE2b-256(context ‖ dh_ee ‖ dh_es ‖ ec ‖ es_pub ‖ S_pub ‖ key_id)
 *   ct    = XChaCha20-Poly1305-IETF(plaintext, aad, nonce, k)
 *
 * داخل APK فقط کلید عمومی استاتیک سرور (S_pub) قرار می‌گیرد — هیچ راز
 * قابل‌رمزگشایی در باینری نیست. یک مهاجم بدون S_priv نمی‌تواند k را بسازد.
 *
 * قالب envelope (بایتی):
 *   [0]      version = 0x01
 *   [1..4]   key_id (BE 4B)
 *   [5..36]  es_pub (32B)
 *   [37..60] nonce  (24B, XChaCha20-Poly1305-IETF)
 *   [61..]   ciphertext ‖ tag(16B)
 */
class ConfigEnvelope
{
    public const HEADER_LEN = 61; // 1 + 4 + 32 + 24

    private string $kdfContext;
    private int $version;

    public function __construct(?string $kdfContext = null, ?int $version = null)
    {
        $this->kdfContext = $kdfContext ?? (string) config('vpn.kdf_context', 'noxvpn/v1/kdf');
        $this->version = $version ?? (int) config('vpn.envelope_version', 0x01);
    }

    /**
     * سمت سرور: رمزگذاری پیلود برای کلاینتی که کلید عمومی موقتش را فرستاده.
     *
     * @param  string $plaintext          پیلود JSON کانفیگ‌ها
     * @param  string $clientEphPub        کلید عمومی موقت کلاینت (32B خام)
     * @param  int    $keyId               شناسه کلید استاتیک سرور
     * @param  string $serverStaticSecret  کلید خصوصی استاتیک سرور (32B خام)
     * @param  string $serverStaticPublic  کلید عمومی استاتیک سرور (32B خام)
     */
    public function seal(
        string $plaintext,
        string $clientEphPub,
        int $keyId,
        string $serverStaticSecret,
        string $serverStaticPublic,
    ): string {
        if (strlen($clientEphPub) !== SODIUM_CRYPTO_SCALARMULT_BYTES) {
            throw new RuntimeException('client ephemeral key must be 32 bytes');
        }

        // جفت‌کلید موقت سرور (per-request)
        $esSecret = random_bytes(SODIUM_CRYPTO_SCALARMULT_SCALARBYTES);
        $esPub = sodium_crypto_scalarmult_base($esSecret);

        try {
            // scalarmult روی نقطه‌ی مرتبه‌کوچک (خروجی صفر) استثنا می‌اندازد → درخواست رد می‌شود.
            $dhEe = sodium_crypto_scalarmult($esSecret, $clientEphPub);
            $dhEs = sodium_crypto_scalarmult($serverStaticSecret, $clientEphPub);
        } catch (SodiumException $e) {
            // ورودیِ خرابِ کلاینت است، نه خرابیِ ما: ۴۰۰ و یک خط لاگ، نه ۵۰۰ و هشدار
            throw new \App\Exceptions\ApiException('bad_ephemeral_key', 'small-order point', previous: $e);
        }

        $key = $this->deriveKey($dhEe, $dhEs, $clientEphPub, $esPub, $serverStaticPublic, $keyId);
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $aad = $this->aad($keyId, $clientEphPub, $esPub);

        $ct = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plaintext, $aad, $nonce, $key);

        $envelope = chr($this->version) . pack('N', $keyId) . $esPub . $nonce . $ct;

        sodium_memzero($esSecret);
        sodium_memzero($dhEe);
        sodium_memzero($dhEs);
        sodium_memzero($key);

        return $envelope;
    }

    /**
     * شبیه‌سازی سمت کلاینت (برای تست و مرجع پیاده‌سازی Dart).
     *
     * @return array{version:int,key_id:int,plaintext:string}
     */
    public function open(
        string $envelope,
        string $clientEphSecret,
        string $serverStaticPublic,
    ): array {
        if (strlen($envelope) < self::HEADER_LEN + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES) {
            throw new RuntimeException('envelope too short');
        }

        $version = ord($envelope[0]);
        if ($version !== $this->version) {
            throw new RuntimeException('unsupported envelope version');
        }
        $keyId = unpack('N', substr($envelope, 1, 4))[1];
        $esPub = substr($envelope, 5, 32);
        $nonce = substr($envelope, 37, 24);
        $ct = substr($envelope, self::HEADER_LEN);

        $ecPub = sodium_crypto_scalarmult_base($clientEphSecret);
        $dhEe = sodium_crypto_scalarmult($clientEphSecret, $esPub);
        $dhEs = sodium_crypto_scalarmult($clientEphSecret, $serverStaticPublic);

        $key = $this->deriveKey($dhEe, $dhEs, $ecPub, $esPub, $serverStaticPublic, $keyId);
        $aad = $this->aad($keyId, $ecPub, $esPub);

        $pt = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($ct, $aad, $nonce, $key);

        sodium_memzero($dhEe);
        sodium_memzero($dhEs);
        sodium_memzero($key);

        if ($pt === false) {
            throw new RuntimeException('AEAD authentication failed');
        }

        return ['version' => $version, 'key_id' => $keyId, 'plaintext' => $pt];
    }

    private function deriveKey(
        string $dhEe,
        string $dhEs,
        string $ec,
        string $esPub,
        string $sPub,
        int $keyId,
    ): string {
        $input = $this->kdfContext . $dhEe . $dhEs . $ec . $esPub . $sPub . pack('N', $keyId);

        return sodium_crypto_generichash($input, '', 32);
    }

    private function aad(int $keyId, string $ec, string $esPub): string
    {
        return chr($this->version) . pack('N', $keyId) . $ec . $esPub;
    }

    /** تولید جفت‌کلید استاتیک X25519 سرور. خروجی: [secret(32B), public(32B)]. */
    public static function generateStaticKeypair(): array
    {
        $secret = random_bytes(SODIUM_CRYPTO_SCALARMULT_SCALARBYTES);
        $public = sodium_crypto_scalarmult_base($secret);

        return [$secret, $public];
    }
}
