<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\Device;
use App\Models\Server;
use App\Services\Security\Attestation\GooglePlayIntegrityVerifier;
use App\Services\Security\Attestation\PlayIntegrityVerifier;
use App\Services\Security\ConfigCatalog;
use App\Services\Telegram\TelegramMessage;
use App\Services\Telegram\TelegramNotifier;
use App\Services\Telegram\TelegramSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\ErrorHandler\Error\FatalError;
use Tests\TestCase;

/**
 * رگرسیونِ یافته‌های تأییدشده‌ی بازبینیِ دوم (خطاها، تلگرام، اشتراک، ثبت‌نام).
 * هر تست نامِ رفتاری را دارد که قبلاً خراب بود.
 */
class ReviewFixesTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = '123456789:AAEEtesttesttesttesttesttesttest';

    /** @var list<array{0:string,1:string}> [level, message] */
    private array $logs = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        TelegramSettings::flush();
        Event::listen(MessageLogged::class, fn (MessageLogged $e) => $this->logs[] = [$e->level, $e->message]);
    }

    protected function tearDown(): void
    {
        TelegramSettings::flush();
        parent::tearDown();
    }

    private function signedBody(array $overrides = []): array
    {
        return $overrides + [
            'device_id' => (string) Str::uuid(),
            'ts'        => (int) round(microtime(true) * 1000),
            'nonce'     => bin2hex(random_bytes(8)),
        ];
    }

    private function telegramOn(string $minLevel = 'error'): void
    {
        AppSetting::current()->update([
            'telegram_enabled'   => true,
            'telegram_bot_token' => self::TOKEN,
            'telegram_chat_id'   => '-1001234567890',
            'telegram_min_level' => $minLevel,
        ]);
        TelegramSettings::flush();
    }

    // -------------------------------------------------------- خطاها

    public function test_wrong_field_types_are_a_client_error_not_a_server_bug(): void
    {
        foreach (['/api/v1/configs', '/api/v1/quota', '/api/v1/ads/ticket'] as $path) {
            $this->postJson($path, $this->signedBody(['device_id' => ['x']]))
                ->assertStatus(400)->assertJson(['error' => 'bad_request']);
            $this->postJson($path, $this->signedBody(['nonce' => ['a' => 'b']]))
                ->assertStatus(400)->assertJson(['error' => 'bad_request']);
        }
        $this->postJson('/api/v1/configs', $this->signedBody(['ec' => ['x']]))->assertStatus(400);

        $this->assertNotContains('error', array_column($this->logs, 0), 'هیچ لاگِ ERROR/استکی نباید بسازد');
    }

    public function test_small_order_ephemeral_key_is_a_client_error(): void
    {
        $this->artisan('vpn:keygen')->assertSuccessful();
        Server::create(['name' => 'M', 'protocol' => 'vless', 'config' => 'vless://m@m.example.net:443#M', 'is_active' => true]);

        $this->postJson('/api/v1/configs', $this->signedBody(['ec' => base64_encode(str_repeat("\0", 32))]))
            ->assertStatus(400)->assertJson(['error' => 'bad_ephemeral_key']);
    }

    public function test_server_faults_are_logged_at_their_catalog_level_so_critical_only_still_alerts(): void
    {
        $this->artisan('vpn:keygen')->assertSuccessful();
        $this->telegramOn('critical');
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);

        $this->postJson('/api/v1/configs', $this->signedBody(['ec' => base64_encode(random_bytes(32))]))
            ->assertStatus(503)->assertJson(['error' => 'no_servers']);

        $this->assertContains(['critical', 'api.no_servers'], $this->logs);
        Http::assertSent(fn (Request $r) => str_contains((string) $r['text'], 'هیچ کانفیگی برای تحویل نیست'));
    }

    public function test_fatal_errors_are_reported_as_critical_so_they_are_sent_inline(): void
    {
        report(new FatalError('Allowed memory size of 134217728 bytes exhausted', 0, ['file' => 'x.php', 'line' => 1]));

        $this->assertSame('critical', collect($this->logs)->firstWhere(1, 'Allowed memory size of 134217728 bytes exhausted')[0] ?? null);
    }

    // ------------------------------------------------ Play Integrity

    private function googleVerifier(): void
    {
        $creds = tempnam(sys_get_temp_dir(), 'gsa');
        file_put_contents($creds, '{}');
        $this->app->bind(PlayIntegrityVerifier::class, fn () => new class('com.parsashonam.vpn', $creds, []) extends GooglePlayIntegrityVerifier {
            protected function accessToken(): string
            {
                return 'token';
            }
        });
    }

    private function enrollWith(string $token)
    {
        $challenge = $this->getJson('/api/v1/enroll/challenge')->json('challenge');

        return $this->postJson('/api/v1/enroll', ['integrity_token' => $token, 'challenge' => $challenge, 'sign_pub' => 'K']);
    }

    public function test_undecodable_integrity_token_is_attestation_failed_not_500(): void
    {
        $this->artisan('vpn:keygen')->assertSuccessful();
        $this->googleVerifier();
        Http::fake(['playintegrity.googleapis.com/*' => Http::response(['error' => ['status' => 'INVALID_ARGUMENT']], 400)]);

        $this->enrollWith('garbage')->assertStatus(403)->assertJson(['error' => 'attestation_failed']);
    }

    public function test_google_outage_is_attestation_unavailable(): void
    {
        $this->googleVerifier();
        Http::fake(['playintegrity.googleapis.com/*' => Http::response('down', 503)]);

        $this->enrollWith('t')->assertStatus(503)->assertJson(['error' => 'attestation_unavailable']);
    }

    public function test_missing_google_credentials_is_misconfigured(): void
    {
        $this->app->bind(PlayIntegrityVerifier::class, fn () => new GooglePlayIntegrityVerifier('com.parsashonam.vpn', null, []));

        $this->enrollWith('t')->assertStatus(503)->assertJson(['error' => 'misconfigured']);
    }

    // ------------------------------------------------------- تلگرام

    public function test_one_panel_outage_is_one_alert_not_one_per_device(): void
    {
        $url = fn (string $u) => "PanelException: پنل در دسترس نیست: cURL error 28: Operation timed out for https://pg.example.com/api/user/{$u}";
        $a = new TelegramMessage(event: 'x', reason: $url('fv_6d8b76bbf604fd34fb62'));
        $b = new TelegramMessage(event: 'x', reason: $url('fv_1a2b3c4d5e6f7a8b9c0d'));

        $this->assertSame($a->fingerprint(), $b->fingerprint());
    }

    public function test_uncertain_ad_credits_alert_per_device(): void
    {
        $a = new TelegramMessage(event: 'x', reason: 'r', deviceId: 'aaaaaaa1', perDevice: true);
        $b = new TelegramMessage(event: 'x', reason: 'r', deviceId: 'bbbbbbb2', perDevice: true);

        $this->assertNotSame($a->fingerprint(), $b->fingerprint());
    }

    public function test_network_failure_to_telegram_shows_in_panel_status(): void
    {
        $this->telegramOn();
        Http::fake(fn () => throw new ConnectionException('cURL error 28 for https://api.telegram.org/bot' . self::TOKEN . '/sendMessage'));

        app(TelegramNotifier::class)->notify(new TelegramMessage(event: 't', level: 'critical', reason: 'r'));

        $err = (string) AppSetting::current()->fresh()->telegram_last_error;
        $this->assertStringContainsString('ارتباط با تلگرام برقرار نشد', $err);
        $this->assertStringNotContainsString('AAEEtest', $err);
    }

    public function test_testing_unsaved_values_does_not_overwrite_the_saved_status(): void
    {
        $this->telegramOn();
        AppSetting::current()->update(['telegram_last_error' => 'تلگرام رد کرد: Unauthorized']);
        Http::fake(['*' => Http::response(['ok' => true])]);

        app(TelegramNotifier::class)->sendTest('999999999:BBBBnewtokennewtokennewtokennew', '-100555555', null, null);

        $this->assertSame('تلگرام رد کرد: Unauthorized', AppSetting::current()->fresh()->telegram_last_error);
    }

    // ---------------------------------------------- اشتراک و ثبت‌نام

    private function panelOn(): void
    {
        AppSetting::current()->update([
            'panel_enabled' => true, 'panel_base_url' => 'https://panel.test', 'panel_api_key' => 'pg_key_t',
            'panel_group_ids' => [1], 'panel_default_quota_bytes' => 1024, 'panel_default_period_days' => 30,
            'panel_start_on_first_use' => false, 'panel_renew_on_open' => true, 'panel_rotate_on_renew' => true,
            'panel_reset_usage_on_renew' => true,
        ]);
    }

    public function test_failed_renewal_does_not_bump_sub_version_or_leak_manual_servers(): void
    {
        $this->panelOn();
        Server::create(['name' => 'Manual', 'protocol' => 'vless', 'config' => 'vless://manual@m.example.net:443#M', 'is_active' => true]);
        $device = Device::create(['verified_until' => now()->addDays(30), 'panel_username' => 'fv_x', 'panel_user_id' => 7]);
        $user = ['id' => 7, 'username' => 'fv_x', 'status' => 'limited', 'used_traffic' => 1024, 'data_limit' => 1024,
            'expire' => now()->subDay()->timestamp];
        Http::fake(function (Request $r) use ($user) {
            if ($r->method() === 'PUT') {
                return Http::response(['detail' => 'boom'], 422);   // تمدید همیشه در قدمِ آخر می‌شکند
            }

            return Http::response($user, 200);
        });

        foreach (range(1, 3) as $_) {
            Cache::forget("panel:user:{$device->id}");
            try {
                $served = app(ConfigCatalog::class)->forDevice($device->fresh(), 1);
                $this->assertStringNotContainsString('manual@', json_encode($served), 'کاربرِ بی‌حجم نباید سرورِ دستی بگیرد');
            } catch (\App\Exceptions\ApiException) {
            }
        }

        $this->assertSame(0, (int) $device->fresh()->panel_sub_version, 'تا تمدید موفق نشده نسخه بالا نرود');
    }

    public function test_outage_for_a_user_last_seen_limited_never_serves_manual_servers(): void
    {
        $this->panelOn();
        Server::create(['name' => 'Manual', 'protocol' => 'vless', 'config' => 'vless://manual@m.example.net:443#M', 'is_active' => true]);
        $device = Device::create(['verified_until' => now()->addDays(30), 'panel_status' => 'limited']);
        Http::fake(['*' => Http::response('down', 503)]);

        try {
            app(ConfigCatalog::class)->forDevice($device, 1);
            $this->fail('باید رد شود');
        } catch (\App\Exceptions\ApiException $e) {
            $this->assertSame('quota_exhausted', $e->errorCode);
        }
    }

    public function test_payload_is_stamped_with_the_version_and_source_it_was_built_from(): void
    {
        Server::create(['name' => 'Manual', 'protocol' => 'vless', 'config' => 'vless://manual@m.example.net:443#M', 'is_active' => true]);
        $device = Device::create(['verified_until' => now()->addDays(30), 'panel_sub_version' => 4]);

        $r = app(ConfigCatalog::class)->resolve($device, 1);

        $this->assertSame('manual', $r['source']);
        $this->assertSame(4, $r['sub_version']);
    }

    public function test_superseded_or_revoked_device_never_gets_a_panel_user(): void
    {
        $this->panelOn();
        $device = Device::create(['verified_until' => now()->addDays(30), 'status' => 'superseded']);
        Http::fake();

        try {
            app(\App\Services\Panel\SubscriptionService::class)->ensure($device);
            $this->fail('باید رد شود');
        } catch (\App\Exceptions\ApiException $e) {
            $this->assertSame('device_disabled', $e->errorCode);
        }
        Http::assertNothingSent();
    }

    public function test_bad_manual_rows_do_not_eat_a_devices_subset(): void
    {
        config(['vpn.configs.subset_size' => 1]);
        $bad = Server::create(['name' => 'Bad', 'protocol' => 'vless', 'config' => 'vless://b@b.example.net:443#B', 'is_active' => true]);
        \Illuminate\Support\Facades\DB::table('servers')->where('id', $bad->id)->update(['config' => 'not-encrypted']);
        Server::create(['name' => 'Good', 'protocol' => 'vless', 'config' => 'vless://g@g.example.net:443#G', 'is_active' => true]);

        foreach (range(1, 8) as $_) {
            $c = app(ConfigCatalog::class)->forDevice(Device::create(['verified_until' => now()->addDays(30)]), 1);
            $this->assertSame('Good', $c[0]['name'], 'هیچ دستگاهی نباید به‌خاطر ردیفِ خراب «بی‌سرور» شود');
        }
    }

    // ---------------------------------------------------- بازبینیِ سوم

    public function test_a_swallowed_stats_write_failure_is_not_a_critical_outage_alert(): void
    {
        $this->artisan('vpn:keygen')->assertSuccessful();
        Server::create(['name' => 'M', 'protocol' => 'vless', 'config' => 'vless://m@m.example.net:443#M', 'is_active' => true]);
        $device = Device::create(['verified_until' => now()->addDays(30)]);
        // نوشتنِ آمار واقعاً شکست بخورد (saveQuietly رویدادِ مدل را صدا نمی‌زند)
        \Illuminate\Support\Facades\Schema::dropColumns('devices', ['last_seen_at']);

        $this->postJson('/api/v1/configs', $this->signedBody([
            'device_id' => $device->id, 'ec' => base64_encode(random_bytes(32)),
        ]))->assertOk();

        $this->assertNotContains('critical', array_column($this->logs, 0));
        $this->assertContains(['warning', 'device.stats_write_failed'], $this->logs);
    }

    public function test_malformed_google_private_key_is_misconfigured_not_500(): void
    {
        $creds = tempnam(sys_get_temp_dir(), 'gsa');
        file_put_contents($creds, json_encode(['client_email' => 'x@y.iam.gserviceaccount.com', 'private_key' => '-----BEGIN PRIVATE KEY-----\\nbroken']));
        $this->app->bind(PlayIntegrityVerifier::class, fn () => new GooglePlayIntegrityVerifier('com.parsashonam.vpn', $creds, []));

        $this->enrollWith('t')->assertStatus(503)->assertJson(['error' => 'misconfigured']);
    }

    public function test_re_enroll_carries_the_last_known_panel_status(): void
    {
        $this->artisan('vpn:keygen')->assertSuccessful();
        $challenge = fn () => $this->getJson('/api/v1/enroll/challenge')->json('challenge');
        $old = $this->postJson('/api/v1/enroll', ['integrity_token' => 'd', 'challenge' => $challenge(), 'sign_pub' => 'K1', 'install_id' => 'a1'])->json('device_id');
        Device::find($old)->forceFill(['panel_username' => 'fv_x', 'panel_user_id' => 5, 'panel_status' => 'limited'])->save();

        $new = $this->postJson('/api/v1/enroll', ['integrity_token' => 'd', 'challenge' => $challenge(), 'sign_pub' => 'K2', 'install_id' => 'a1'])->json('device_id');

        $this->assertSame('limited', Device::find($new)->panel_status);
    }
}
