<?php

namespace App\Services\Security;

use App\Exceptions\ApiSecurityException;
use App\Models\AppSetting;
use App\Models\Device;
use App\Models\ServerKey;

/** پیلود کانفیگ را می‌سازد و آن را در پاکت double-DH برای دستگاه رمز می‌کند. */
class ConfigResponder
{
    public function __construct(private ConfigEnvelope $envelope, private ConfigCatalog $catalog)
    {
    }

    /**
     * @param  string $clientEphPub  کلید عمومی موقت کلاینت (32B خام)
     * @return string  بایت‌های envelope آماده‌ی ارسال
     */
    public function build(?Device $device, string $clientEphPub, bool $fresh = false): string
    {
        $key = ServerKey::active();
        if (! $key) {
            throw new ApiSecurityException('no_key', 'server has no active key (run vpn:keygen)', 503);
        }

        $settings = AppSetting::current();
        $rotationId = (int) $settings->config_rotation_id;

        $resolved = $this->catalog->resolve($device, $rotationId, $fresh);

        $payload = [
            'rotation_id' => $rotationId,
            // نسخه‌ای که فهرست واقعاً زیرش ساخته شده، نه خواندنِ دوباره پس از ساخت
            'sub_version' => $resolved['sub_version'],
            // panel | last_good | manual | public — اپ «manual» را موقتی می‌داند
            'source'      => $resolved['source'],
            // فقط وقتی کانفیگِ شخصی بسته است و عمومی‌ها به‌جایش آمده‌اند
            'personal'    => $resolved['personal'] ?? null,
            'issued_at'   => now()->timestamp,
            'ttl'         => (int) config('vpn.configs.ttl', 600),
            'wm'          => $device?->watermark,
            'configs'     => $resolved['configs'],
        ];

        $plaintext = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $secret = base64_decode($key->x25519_secret, true);
        $public = base64_decode($key->x25519_public, true);

        $envelope = $this->envelope->seal($plaintext, $clientEphPub, $key->key_id, $secret, $public);

        sodium_memzero($secret);

        return $envelope;
    }
}
