<?php

namespace App\Console\Commands;

use App\Models\ServerKey;
use App\Services\Security\ConfigEnvelope;
use Illuminate\Console\Command;
use Throwable;

class VpnSelfTest extends Command
{
    protected $signature = 'vpn:selftest';

    protected $description = 'اثبات end-to-end درست‌کارکردن پاکت double-DH (تست‌های مثبت و منفی)';

    private int $pass = 0;
    private int $fail = 0;

    public function handle(): int
    {
        $key = ServerKey::active();
        if (! $key) {
            $this->error('کلید فعال وجود ندارد. ابتدا اجرا کن: php artisan vpn:keygen');
            return self::FAILURE;
        }

        $sSecret = base64_decode($key->x25519_secret, true);
        $sPublic = base64_decode($key->x25519_public, true);
        $env = new ConfigEnvelope();

        // --- سناریوی صحیح (کلاینت واقعی) ---
        $ecSecret = random_bytes(32);
        $ecPublic = sodium_crypto_scalarmult_base($ecSecret);
        $payload = json_encode(['rotation_id' => 1, 'configs' => ['vless://demo@1.2.3.4:443', 'vmess://demo']]);

        $envelope = $env->seal($payload, $ecPublic, $key->key_id, $sSecret, $sPublic);
        $opened = $env->open($envelope, $ecSecret, $sPublic);

        $this->check('کلاینت واقعی پیلود را درست رمزگشایی می‌کند', $opened['plaintext'] === $payload);
        $this->check('key_id داخل envelope درست است', $opened['key_id'] === $key->key_id);
        $this->check('طول هدر envelope برابر 61 بایت است', ConfigEnvelope::HEADER_LEN === 61
            && strlen($envelope) === 61 + strlen($payload) + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES);

        // --- حمله ۱: مهاجم شبکه پیلود را می‌بیند اما S_priv ندارد ---
        [, $attackerPub] = ConfigEnvelope::generateStaticKeypair();
        $this->check('مهاجم بدون S_priv نمی‌تواند رمزگشایی کند', $this->throws(
            fn () => $env->open($envelope, $ecSecret, $attackerPub)
        ));

        // --- حمله ۲: دستکاری ciphertext (بایت آخر) ---
        $tamperCt = $envelope;
        $tamperCt[strlen($tamperCt) - 1] = $tamperCt[strlen($tamperCt) - 1] === "\x00" ? "\x01" : "\x00";
        $this->check('دستکاری ciphertext رد می‌شود (Poly1305 tag)', $this->throws(
            fn () => $env->open($tamperCt, $ecSecret, $sPublic)
        ));

        // --- حمله ۳: دستکاری es_pub داخل envelope (بایت ۵) ---
        $tamperEs = $envelope;
        $tamperEs[5] = $tamperEs[5] === "\x00" ? "\x01" : "\x00";
        $this->check('دستکاری es_pub رد می‌شود (AAD/کلید)', $this->throws(
            fn () => $env->open($tamperEs, $ecSecret, $sPublic)
        ));

        // --- حمله ۴: کلید موقت اشتباهِ کلاینت ---
        $this->check('client ephemeral اشتباه رد می‌شود', $this->throws(
            fn () => $env->open($envelope, random_bytes(32), $sPublic)
        ));

        // --- حمله ۵: کلید موقت نامعتبر (نقطه‌ی مرتبه‌کوچک) ---
        $this->check('کلید موقت نامعتبر (all-zero) رد می‌شود', $this->throws(
            fn () => $env->seal('x', str_repeat("\x00", 32), $key->key_id, $sSecret, $sPublic)
        ));

        // --- تعیّن‌گرایی: دو seal متوالی نباید یکسان باشند (nonce/ephemeral تازه) ---
        $env2 = $env->seal($payload, $ecPublic, $key->key_id, $sSecret, $sPublic);
        $this->check('هر پاسخ منحصربه‌فرد است (forward secrecy)', $env2 !== $envelope);

        $this->newLine();
        $this->line("نتیجه: <fg=green>{$this->pass} PASS</> / <fg=red>{$this->fail} FAIL</>");

        return $this->fail === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function check(string $name, bool $ok): void
    {
        if ($ok) {
            $this->line("  <fg=green>PASS</> {$name}");
            $this->pass++;
        } else {
            $this->line("  <fg=red>FAIL</> {$name}");
            $this->fail++;
        }
    }

    private function throws(callable $fn): bool
    {
        try {
            $fn();
            return false;
        } catch (Throwable) {
            return true;
        }
    }
}
