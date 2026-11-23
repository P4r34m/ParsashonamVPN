<?php

namespace Tests\Unit;

use App\Support\VpnUriParser;
use PHPUnit\Framework\TestCase;

/**
 * پارسر باید از روی خودِ لینک کانفیگ، پروتکل/هاست/پورت را دربیاورد تا ادمین
 * در پنل فقط همان یک فیلد را پر کند.
 */
class VpnUriParserTest extends TestCase
{
    public function test_parses_vless_uri(): void
    {
        $parsed = VpnUriParser::parse(
            'vless://56ef4bcb-fa50-4bcf-aaaa-bbbbbbbbbbbb@de.example.net:8443?security=tls&type=ws#Germany%20%231'
        );

        $this->assertSame('vless', $parsed['protocol']);
        $this->assertSame('de.example.net', $parsed['host']);
        $this->assertSame(8443, $parsed['port']);
        $this->assertSame('Germany #1', $parsed['remark']); // %20 و %23 دیکد می‌شوند
    }

    public function test_parses_trojan_uri(): void
    {
        $parsed = VpnUriParser::parse('trojan://secret@tj.example.org:443#TJ');

        $this->assertSame('trojan', $parsed['protocol']);
        $this->assertSame('tj.example.org', $parsed['host']);
        $this->assertSame(443, $parsed['port']);
    }

    public function test_parses_vmess_base64_json(): void
    {
        $json = json_encode([
            'v' => '2', 'ps' => 'NL-1', 'add' => 'nl.example.com', 'port' => '2053', 'id' => 'x',
        ]);
        $parsed = VpnUriParser::parse('vmess://' . base64_encode($json));

        $this->assertSame('vmess', $parsed['protocol']);
        $this->assertSame('nl.example.com', $parsed['host']);
        $this->assertSame(2053, $parsed['port']);
        $this->assertSame('NL-1', $parsed['remark']);
    }

    public function test_parses_vmess_without_base64_padding(): void
    {
        $json = json_encode(['add' => 'pad.example.com', 'port' => 443]);
        $unpadded = rtrim(base64_encode($json), '=');

        $parsed = VpnUriParser::parse('vmess://' . $unpadded);

        $this->assertSame('pad.example.com', $parsed['host']);
    }

    public function test_parses_shadowsocks_with_encoded_credentials(): void
    {
        $creds = base64_encode('aes-256-gcm:pass');
        $parsed = VpnUriParser::parse("ss://{$creds}@ss.example.io:8388#SS");

        $this->assertSame('shadowsocks', $parsed['protocol']);
        $this->assertSame('ss.example.io', $parsed['host']);
        $this->assertSame(8388, $parsed['port']);
    }

    public function test_parses_fully_encoded_legacy_shadowsocks(): void
    {
        $all = base64_encode('aes-256-gcm:pass@old.example.io:9999');
        $parsed = VpnUriParser::parse("ss://{$all}#Legacy");

        $this->assertSame('old.example.io', $parsed['host']);
        $this->assertSame(9999, $parsed['port']);
        $this->assertSame('Legacy', $parsed['remark']);
    }

    /**
     * ورودی نامعتبر نباید استثنا بدهد — فراخواننده در این حالت مقادیر قبلی را نگه می‌دارد.
     */
    public function test_returns_null_for_unusable_input(): void
    {
        $this->assertNull(VpnUriParser::parse(null));
        $this->assertNull(VpnUriParser::parse(''));
        $this->assertNull(VpnUriParser::parse('   '));
        $this->assertNull(VpnUriParser::parse('just some text'));
        $this->assertNull(VpnUriParser::parse('https://example.com:443')); // پروتکل پشتیبانی‌نشده
        $this->assertNull(VpnUriParser::parse('vmess://%%%not-base64%%%'));
        $this->assertNull(VpnUriParser::parse('vmess://' . base64_encode('{"no":"add"}')));
    }

    public function test_remark_is_null_when_absent(): void
    {
        $parsed = VpnUriParser::parse('vless://id@h.example.com:443');

        $this->assertNull($parsed['remark']);
        $this->assertSame('h.example.com', $parsed['host']);
    }
}
