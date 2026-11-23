<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * قرارداد خطای API را قفل می‌کند: هر خطا {error, message, message_fa, ref} دارد و
 * هیچ پاسخی استک/مسیر فایل/SQL ندارد — حتی با APP_DEBUG روشن. بدون این، اولین
 * refactor دوباره جزئیات داخلی را به گوشی کاربر می‌فرستد.
 */
class ErrorContractTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_error_uses_the_same_envelope_with_a_ref(): void
    {
        config(['app.debug' => true]); // بدترین حالت

        $res = $this->postJson('/api/v1/configs', ['device_id' => 'x']);

        $res->assertStatus(400)
            ->assertJsonStructure(['error', 'message', 'message_fa', 'ref'])
            ->assertJson(['error' => 'bad_request']);
        $this->assertSame($res->json('ref'), $res->headers->get('X-Request-Id'));
    }

    public function test_unknown_route_returns_a_machine_code(): void
    {
        $this->getJson('/api/v1/nope')->assertStatus(404)->assertJson(['error' => 'not_found']);
    }

    public function test_route_throttle_uses_the_envelope_and_retry_after(): void
    {
        // ترافیکِ عادیِ همان IP نباید سقفِ ثبت‌نام را بخورد (قبلاً یک شمارنده‌ی مشترک بود)
        foreach (range(1, 40) as $_) {
            $this->getJson('/api/v1/settings')->assertOk();
        }
        // و هر درخواستِ ثبت‌نام فقط یک بار شمرده شود (قبلاً دو بار → عملاً نصف)
        foreach (range(1, 30) as $i) {
            $this->getJson('/api/v1/enroll/challenge')->assertOk();
        }

        $res = $this->getJson('/api/v1/enroll/challenge')->assertStatus(429)->assertJson(['error' => 'rate_limited']);
        $this->assertNotNull($res->headers->get('Retry-After'));
    }

    public function test_no_deliverable_configs_is_loud_not_an_empty_list(): void
    {
        $this->artisan('vpn:keygen')->assertSuccessful();

        // نه پنل، نه سرور دستی: ۵۰۳ تا اپ لیست کش‌شده‌اش را نگه دارد (نه ۲۰۰ خالی که پاکش کند)
        $this->postJson('/api/v1/configs', [
            'device_id' => (string) Str::uuid(),
            'ec'        => base64_encode(random_bytes(32)),
            'ts'        => (int) round(microtime(true) * 1000),
            'nonce'     => bin2hex(random_bytes(8)),
        ])->assertStatus(503)->assertJson(['error' => 'no_servers']);
    }

    public function test_response_never_leaks_internals(): void
    {
        config(['app.debug' => true]);

        foreach ([
            $this->postJson('/api/v1/configs', ['device_id' => 'x']),
            $this->call('POST', '/api/v1/configs', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], 'not json'),
            $this->getJson('/api/v1/nope'),
        ] as $res) {
            $body = $res->getContent();
            foreach (['trace', '#0 ', 'vendor', 'Users', 'SQLSTATE', '.php', 'nonce', 'missing field'] as $needle) {
                $this->assertStringNotContainsString($needle, $body, "نشت داخلی: {$needle}");
            }
        }
    }
}
