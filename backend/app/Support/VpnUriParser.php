<?php

namespace App\Support;

/**
 * اطلاعات نمایشی را از روی خودِ URI کانفیگ استخراج می‌کند تا ادمین مجبور نباشد
 * host/port/protocol را دستی وارد کند؛ دقیقاً همان کاری که کلاینت‌هایی مثل
 * V2rayNG هنگام import کردن یک لینک انجام می‌دهند.
 *
 * هیچ‌وقت استثنا پرتاب نمی‌کند: ورودی نامعتبر یعنی null، و فراخواننده
 * مقادیر قبلی را دست‌نخورده نگه می‌دارد.
 */
class VpnUriParser
{
    /**
     * @return array{protocol:string, host:?string, port:?int, remark:?string}|null
     */
    public static function parse(?string $uri): ?array
    {
        $uri = trim((string) $uri);
        if ($uri === '') {
            return null;
        }

        $scheme = strtolower((string) strtok($uri, ':'));

        return match ($scheme) {
            'vmess' => self::parseVmess($uri),
            'vless', 'trojan' => self::parseStandard($uri, $scheme),
            'ss' => self::parseShadowsocks($uri),
            default => null,
        };
    }

    /** vless://uuid@host:port?params#remark  و  trojan://pass@host:port?params#remark */
    private static function parseStandard(string $uri, string $scheme): ?array
    {
        $parts = parse_url($uri);
        if ($parts === false || empty($parts['host'])) {
            return null;
        }

        return [
            'protocol' => $scheme,
            'host'     => $parts['host'],
            'port'     => isset($parts['port']) ? (int) $parts['port'] : null,
            'remark'   => self::decodeFragment($parts['fragment'] ?? null),
        ];
    }

    /** vmess://base64(json)  — کلیدهای مهم: add (هاست)، port، ps (نام) */
    private static function parseVmess(string $uri): ?array
    {
        $payload = substr($uri, strlen('vmess://'));
        $json = self::base64UrlDecode($payload);
        if ($json === null) {
            return null;
        }

        $data = json_decode($json, true);
        if (! is_array($data) || empty($data['add'])) {
            return null;
        }

        return [
            'protocol' => 'vmess',
            'host'     => (string) $data['add'],
            'port'     => isset($data['port']) ? (int) $data['port'] : null,
            'remark'   => isset($data['ps']) && $data['ps'] !== '' ? (string) $data['ps'] : null,
        ];
    }

    /**
     * ss://base64(method:pass)@host:port#remark  (شکل رایج)
     * ss://base64(method:pass@host:port)#remark  (شکل قدیمیِ کاملاً انکدشده)
     */
    private static function parseShadowsocks(string $uri): ?array
    {
        $remark = null;
        $body = substr($uri, strlen('ss://'));

        if (($hash = strpos($body, '#')) !== false) {
            $remark = self::decodeFragment(substr($body, $hash + 1));
            $body = substr($body, 0, $hash);
        }

        // شکل رایج: بخش اعتبارسنجی انکدشده است ولی host:port خام می‌ماند.
        if (($at = strrpos($body, '@')) !== false) {
            $hostPort = substr($body, $at + 1);
        } else {
            // شکل قدیمی: کل رشته base64 است.
            $decoded = self::base64UrlDecode($body);
            if ($decoded === null || ($at = strrpos($decoded, '@')) === false) {
                return null;
            }
            $hostPort = substr($decoded, $at + 1);
        }

        $hostPort = strtok($hostPort, '?/'); // حذف کوئری یا مسیر احتمالی
        if ($hostPort === false || ! str_contains($hostPort, ':')) {
            return null;
        }

        $port = (int) substr($hostPort, strrpos($hostPort, ':') + 1);
        $host = substr($hostPort, 0, strrpos($hostPort, ':'));

        if ($host === '' || $port <= 0) {
            return null;
        }

        return [
            'protocol' => 'shadowsocks',
            'host'     => $host,
            'port'     => $port,
            'remark'   => $remark,
        ];
    }

    private static function decodeFragment(?string $fragment): ?string
    {
        if ($fragment === null || $fragment === '') {
            return null;
        }
        $decoded = trim(rawurldecode($fragment));

        return $decoded === '' ? null : $decoded;
    }

    /** base64 استاندارد و base64url، با تحمل نبودِ padding. */
    private static function base64UrlDecode(string $value): ?string
    {
        $value = strtr(trim($value), '-_', '+/');
        $pad = strlen($value) % 4;
        if ($pad > 0) {
            $value .= str_repeat('=', 4 - $pad);
        }

        $decoded = base64_decode($value, true);

        return $decoded === false ? null : $decoded;
    }
}
