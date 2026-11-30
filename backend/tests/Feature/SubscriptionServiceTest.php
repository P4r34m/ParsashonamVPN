<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\Device;
use App\Models\Server;
use App\Services\Panel\SubscriptionService;
use App\Services\Security\ConfigCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * سرویس اشتراک در برابر یک پنلِ پاسارگاردِ ساختگی ولی «باحالت»: کاربر نگه می‌دارد،
 * با revoke_sub شناسه‌ی UUID را عوض می‌کند و دلتای bulk را فقط روی کاربرانِ فیلد
 * «users» اعمال می‌کند. پس تست‌ها رفتار را می‌سنجند، نه فقط اینکه درخواستی رفت.
 */
class SubscriptionServiceTest extends TestCase
{
    use RefreshDatabase;

    private const GB = 1024 * 1024 * 1024;

    /** @var array<string,array> حالتِ پنل ساختگی: username => user */
    private array $users = [];

    /** @var list<string> ترتیبِ تماس‌ها، مثل «PUT /api/user/fv_x» */
    private array $calls = [];

    private int $nextId = 100;

    /**
     * قطعیِ پنل. نمی‌شود دوباره Http::fake صدا زد: در لاراول فیک‌ها روی هم
     * «اضافه» می‌شوند و پنلِ باحالتِ setUp همچنان جواب می‌داد — تستِ fallback
     * به‌خاطر همین به دلیلِ اشتباه پاس می‌شد.
     */
    private bool $panelDown = false;

    /**
     * خرابیِ تزریقی به ازای «METHOD مسیر»، به ترتیب مصرف می‌شود:
     *  ok             عادی
     *  fail_500       اعمال نمی‌شود، ۵۰۰
     *  commit_502     اعمال می‌شود، بعد ۵۰۲ (پروکسی) — «شاید اعمال شده»
     *  commit_timeout اعمال می‌شود، بعد تایم‌اوت (cURL 28)
     *  refused        اصلاً نمی‌رسد (cURL 7)
     *
     * @var array<string, list<string>>
     */
    private array $faults = [];

    /** UUID کاربری که بعداً ساخته می‌شود (برای تستِ «ادمین کاربر را پاک کرد»). */
    private string $nextUuid = 'uuid-a';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        AppSetting::current()->update([
            'panel_enabled'              => true,
            'panel_base_url'             => 'https://panel.test',
            'panel_api_key'              => 'pg_key_test',
            'panel_group_ids'            => [3, 7],
            'panel_default_quota_bytes'  => 5 * self::GB,
            'panel_default_period_days'  => 30,
            'panel_start_on_first_use'   => true,
            'panel_renew_on_open'        => true,
            'panel_rotate_on_renew'      => true,
            'panel_reset_usage_on_renew' => true,
            'ad_reward_bytes'            => 500 * 1024 * 1024,
            'ad_daily_cap'               => 2,
        ]);

        Http::fake(fn (Request $r) => $this->panel($r));
    }

    // ----------------------------------------------------- پنلِ ساختگی

    private function panel(Request $r)
    {
        // فیک‌های لاراول روی هم «اضافه» می‌شوند؛ null یعنی «مالِ من نیست» تا فیکِ
        // اختصاصیِ یک تست (میزبان دیگر) واقعاً استفاده شود
        if (parse_url($r->url(), PHP_URL_HOST) !== 'panel.test') {
            return null;
        }
        $path = parse_url($r->url(), PHP_URL_PATH);
        $key = $r->method() . ' ' . $path;
        $this->calls[] = $key;
        if ($this->panelDown) {
            return Http::response('down', 503);
        }

        $fault = isset($this->faults[$key]) ? (array_shift($this->faults[$key]) ?? 'ok') : 'ok';
        if ($fault === 'fail_500') {
            return Http::response('boom', 500);
        }
        if ($fault === 'refused') {
            return (Http::failedConnection('cURL error 7: Failed to connect to panel.test port 443: Connection refused'))($r);
        }

        $response = $this->handle($r, $path);

        return match ($fault) {
            'commit_502'     => Http::response('bad gateway', 502),
            'commit_timeout' => (Http::failedConnection('cURL error 28: Operation timed out after 10001 milliseconds'))($r),
            default          => $response,
        };
    }

    private function handle(Request $r, string $path)
    {
        $body = $r->data();

        if ($r->method() === 'POST' && $path === '/api/user') {
            $u = [
                'id' => $this->nextId++, 'username' => $body['username'],
                'status' => $body['status'], 'used_traffic' => 0,
                'data_limit' => $body['data_limit'], 'expire' => $body['expire'] ?? null,
                'group_ids' => $body['group_ids'], 'uuid' => $this->nextUuid,
                'on_hold_expire_duration' => $body['on_hold_expire_duration'] ?? null,
            ];
            $this->users[$u['username']] = $u;

            return Http::response($u, 201);
        }

        if (preg_match('#^/api/user/(\d+)/subscription/links_base64$#', $path, $m)) {
            $u = collect($this->users)->firstWhere('id', (int) $m[1]);
            $links = "vless://{$u['uuid']}@de.example.net:443?security=reality#%F0%9F%87%A9%F0%9F%87%AA%20Germany\n"
                . "trojan://{$u['uuid']}@nl.example.net:443#Netherlands\n"
                . "vless://info@127.0.0.1:80#Usage\n"
                . "vless://info@0.0.0.0:80#Update\n"
                . "wireguard://ignored@wg.example.net:51820#WG";   // پروتکلی که اپ نمی‌شناسد

            return Http::response(base64_encode($links), 200);
        }

        if (preg_match('#^/api/user/([\w]+)/revoke_sub$#', $path, $m)) {
            $this->users[$m[1]]['uuid'] = 'uuid-rotated';

            return Http::response($this->users[$m[1]], 200);
        }

        if (preg_match('#^/api/user/([\w]+)/reset$#', $path, $m)) {
            $this->users[$m[1]]['used_traffic'] = 0;

            return Http::response($this->users[$m[1]], 200);
        }

        if (preg_match('#^/api/user/([\w]+)$#', $path, $m)) {
            $name = $m[1];
            if (! isset($this->users[$name])) {
                return Http::response(['detail' => 'User not found'], 404);
            }
            if ($r->method() === 'PUT') {
                foreach (['expire', 'data_limit', 'status', 'group_ids'] as $f) {
                    if (array_key_exists($f, $body)) {
                        $this->users[$name][$f] = $body[$f];
                    }
                }
            }

            return Http::response($this->users[$name], 200);
        }

        if ($path === '/api/users/bulk/data_limit') {
            // رفتارِ واقعیِ پنل: کلید اشتباه = فیلتر خالی = اعمال روی *همه*
            $targets = $body['users'] ?? array_column($this->users, 'id');
            foreach ($this->users as $k => $u) {
                if (in_array($u['id'], $targets, true)) {
                    $this->users[$k]['data_limit'] += $body['amount'];
                }
            }

            return Http::response(['detail' => 'ok'], 200);
        }

        return Http::response(['detail' => 'unexpected ' . $path], 500);
    }

    private function device(): Device
    {
        return Device::create(['verified_until' => now()->addDays(30)]);
    }

    private function catalog(): ConfigCatalog
    {
        return app(ConfigCatalog::class);
    }

    // ---------------------------------------------------------- تست‌ها

    public function test_first_request_creates_the_panel_user_with_admin_settings(): void
    {
        $device = $this->device();

        $configs = $this->catalog()->forDevice($device, 1);

        $username = SubscriptionService::usernameFor($device);
        $this->assertArrayHasKey($username, $this->users);
        $u = $this->users[$username];
        $this->assertSame([3, 7], $u['group_ids'], 'گروه‌های انتخاب‌شده در پنل ادمین');
        $this->assertSame(5 * self::GB, $u['data_limit']);
        // «شروع از اولین اتصال» → on_hold با مدت، بدون تاریخ انقضای ثابت
        $this->assertSame('on_hold', $u['status']);
        $this->assertSame(30 * 86400, $u['on_hold_expire_duration']);

        $device->refresh();
        $this->assertSame($u['id'], $device->panel_user_id);
        $this->assertSame($username, $device->panel_username);
        $this->assertCount(2, $configs, 'wireguard ناشناخته کنار گذاشته می‌شود');
    }

    public function test_configs_are_mapped_and_flag_moves_into_country(): void
    {
        $configs = $this->catalog()->forDevice($this->device(), 1);

        $de = $configs[0];
        $this->assertSame('DE', $de['country']);
        $this->assertSame('Germany', $de['name'], 'پرچم از نام حذف می‌شود تا دو بار دیده نشود');
        $this->assertSame('vless', $de['protocol']);
        $this->assertStringStartsWith('vless://uuid-a@', $de['config']);

        $this->assertNull($configs[1]['country']);
        $this->assertSame('trojan', $configs[1]['protocol']);
    }

    public function test_manual_refresh_reads_panel_and_syncs_groups_only_when_enabled(): void
    {
        $device = $this->device();
        $catalog = $this->catalog();
        $catalog->resolve($device, 1);
        $name = SubscriptionService::usernameFor($device);
        $original = $this->users[$name];
        $this->users[$name]['uuid'] = 'changed-upstream';
        AppSetting::current()->update(['panel_group_ids' => [36]]);
        $this->assertStringContainsString('uuid-a', $catalog->resolve($device, 1)['configs'][0]['config']);
        $this->assertStringContainsString('changed-upstream', $catalog->resolve($device, 1, true)['configs'][0]['config']);
        $this->assertSame([3, 7], $this->users[$name]['group_ids']);

        AppSetting::current()->update(['panel_sync_groups' => true]);
        $catalog->resolve($device, 1, true);
        $this->assertSame([36], $this->users[$name]['group_ids']);
        foreach (['used_traffic', 'expire', 'data_limit', 'status'] as $field) {
            $this->assertSame($original[$field], $this->users[$name][$field]);
        }
    }

    public function test_username_is_valid_for_pasarguard(): void
    {
        $name = SubscriptionService::usernameFor($this->device());
        $this->assertMatchesRegularExpression('/^\w{3,32}$/', $name);
    }

    /**
     * رگرسیونِ یک باگ واقعی: شناسه‌ها UUIDv7 (مرتب بر اساس زمان) هستند و نسخه‌ی
     * قبلی پیشوندشان را برمی‌داشت، پس دستگاه‌هایی که پشت‌سرهم ثبت‌نام می‌کردند یک
     * کاربرِ پنل مشترک می‌گرفتند.
     */
    public function test_devices_enrolled_in_the_same_millisecond_get_distinct_panel_users(): void
    {
        $names = [];
        for ($i = 0; $i < 200; $i++) {
            $names[] = SubscriptionService::usernameFor($this->device());
        }

        $this->assertCount(200, array_unique($names));
    }

    public function test_expired_user_is_rotated_before_renewal_and_app_is_told_to_refetch(): void
    {
        $device = $this->device();
        $this->catalog()->forDevice($device, 1);
        $name = SubscriptionService::usernameFor($device);

        // دوره تمام شده و کاربر ۴ گیگ مصرف کرده
        $this->users[$name]['status'] = 'expired';
        $this->users[$name]['used_traffic'] = 4 * self::GB;
        Cache::flush();
        $this->calls = [];

        $configs = $this->catalog()->forDevice($device->fresh(), 1);

        $revoke = array_search("POST /api/user/{$name}/revoke_sub", $this->calls, true);
        $update = array_search("PUT /api/user/{$name}", $this->calls, true);
        $this->assertNotFalse($revoke, 'لینک باید چرخانده شود');
        $this->assertNotFalse($update);
        $this->assertLessThan($update, $revoke, 'چرخش باید «پیش از» تمدید باشد');

        $u = $this->users[$name];
        $this->assertSame('active', $u['status']);
        $this->assertSame(0, $u['used_traffic'], 'مصرف در تمدید صفر می‌شود');
        $this->assertGreaterThan(now()->addDays(29)->timestamp, $u['expire'], 'از «اکنون» تمدید شود');

        $this->assertSame(1, $device->fresh()->panel_sub_version, 'اپ باید بفهمد کانفیگ‌ها عوض شد');
        $this->assertStringStartsWith('vless://uuid-rotated@', $configs[0]['config'],
            'کانفیگ تازه باید UUID جدید داشته باشد، نه مرده‌ی قبلی');
    }

    public function test_renewal_can_keep_usage_and_add_quota_on_top(): void
    {
        AppSetting::current()->update(['panel_reset_usage_on_renew' => false]);
        $device = $this->device();
        $this->catalog()->forDevice($device, 1);
        $name = SubscriptionService::usernameFor($device);

        $this->users[$name]['status'] = 'expired';
        $this->users[$name]['used_traffic'] = 4 * self::GB;
        Cache::flush();

        $this->catalog()->forDevice($device->fresh(), 1);

        $this->assertSame(4 * self::GB, $this->users[$name]['used_traffic']);
        $this->assertSame(10 * self::GB, $this->users[$name]['data_limit'], '۵ قبلی + ۵ دوره‌ی تازه');
    }

    public function test_panel_outage_serves_last_good_list_then_manual_servers(): void
    {
        $device = $this->device();
        $good = $this->catalog()->forDevice($device, 1);
        $this->assertCount(2, $good);

        // پنل می‌میرد؛ کشِ کوتاه‌مدت هم پاک می‌شود ولی «آخرین فهرست سالم» می‌ماند
        Cache::forget("panel:configs:{$device->id}:v0");
        Cache::forget("panel:user:{$device->id}");
        $this->panelDown = true;

        $this->assertSame($good, $this->catalog()->forDevice($device, 1), 'آخرین فهرست سالم');

        // دستگاهی که هیچ‌وقت فهرستی نگرفته → سرورهای دستی
        Server::create([
            'name' => 'Manual DE', 'country_code' => 'DE', 'protocol' => 'vless',
            'config' => 'vless://manual@m.example.net:443#Manual', 'is_active' => true,
        ]);
        $fresh = $this->catalog()->forDevice($this->device(), 1);
        $this->assertSame('Manual DE', $fresh[0]['name']);
    }

    public function test_manual_server_flag_moves_into_country_like_panel_configs(): void
    {
        AppSetting::current()->update(['panel_enabled' => false]);
        Server::create([
            'name' => "\u{1F1E9}\u{1F1EA} Germany VV", 'protocol' => 'vless',
            'config' => 'vless://m@m.example.net:443#DE', 'is_active' => true,
        ]);

        $c = $this->catalog()->forDevice($this->device(), 1)[0];

        $this->assertSame('Germany VV', $c['name'], 'پرچم دو بار دیده نشود');
        $this->assertSame('DE', $c['country']);
    }

    public function test_panel_disabled_uses_manual_servers_only(): void
    {
        AppSetting::current()->update(['panel_enabled' => false]);
        Server::create([
            'name' => 'Manual', 'protocol' => 'vless',
            'config' => 'vless://m@m.example.net:443#M', 'is_active' => true,
        ]);

        $configs = $this->catalog()->forDevice($this->device(), 1);

        $this->assertSame('Manual', $configs[0]['name']);
        $this->assertSame([], $this->calls, 'وقتی پنل خاموش است هیچ تماسی با آن نرود');
    }

    public function test_ad_credit_targets_only_this_user_and_respects_daily_cap(): void
    {
        $a = $this->device();
        $b = $this->device();
        $this->catalog()->forDevice($a, 1);
        $this->catalog()->forDevice($b, 1);
        $nameA = SubscriptionService::usernameFor($a);
        $nameB = SubscriptionService::usernameFor($b);

        $subs = app(SubscriptionService::class);
        $reward = 500 * 1024 * 1024;

        $this->assertSame($reward, $subs->creditAd($a->fresh()));
        $this->assertSame(5 * self::GB + $reward, $this->users[$nameA]['data_limit']);
        // حیاتی: کلیدِ «users» — اگر اشتباه می‌رفت، پنل به همه حجم می‌داد
        $this->assertSame(5 * self::GB, $this->users[$nameB]['data_limit'], 'دستگاه دیگر نباید حجم بگیرد');

        $this->assertSame($reward, $subs->creditAd($a->fresh()));
        $this->assertSame(0, $subs->creditAd($a->fresh()), 'سقف روزانه ۲');
        $this->assertSame(0, $subs->adsLeftToday($a->fresh()));
    }

    public function test_quota_endpoint_reports_usage_and_sub_version(): void
    {
        $device = $this->device();
        $this->catalog()->forDevice($device, 1);
        $this->users[SubscriptionService::usernameFor($device)]['used_traffic'] = 1 * self::GB;
        Cache::flush();

        $res = $this->postJson('/api/v1/quota', [
            'device_id' => $device->id,
            'ts'        => (int) round(microtime(true) * 1000),
            'nonce'     => bin2hex(random_bytes(8)),
        ]);

        $res->assertOk()
            ->assertJsonPath('enabled', true)
            ->assertJsonPath('available', true)
            ->assertJsonPath('sub_version', 0)
            ->assertJsonPath('quota.used_bytes', 1 * self::GB)
            ->assertJsonPath('quota.limit_bytes', 5 * self::GB)
            ->assertJsonPath('quota.usage_percent', 20)
            ->assertJsonPath('ads.left_today', 2);

        // هیچ کانفیگ یا لینک سابی نباید از این مسیر لو برود
        $this->assertStringNotContainsString('vless://', $res->getContent());
        $this->assertStringNotContainsString('subscription', $res->getContent());
    }

    public function test_quota_endpoint_says_unavailable_when_panel_is_down(): void
    {
        $device = $this->device();
        $this->panelDown = true;

        $this->postJson('/api/v1/quota', [
            'device_id' => $device->id,
            'ts'        => (int) round(microtime(true) * 1000),
            'nonce'     => bin2hex(random_bytes(8)),
        ])->assertOk()
            ->assertJsonPath('enabled', true)
            ->assertJsonPath('available', false);
    }

    // ------------------------------------------ رگرسیون‌های بازبینی

    private function subs(): SubscriptionService
    {
        return app(SubscriptionService::class);
    }

    /** دستگاهی با کاربرِ ساخته‌شده روی پنل؛ [device, username] */
    private function provisioned(): array
    {
        $device = $this->device();
        $this->catalog()->forDevice($device, 1);

        return [$device->fresh(), SubscriptionService::usernameFor($device)];
    }

    private function callCount(string $call): int
    {
        return count(array_filter($this->calls, fn ($c) => $c === $call));
    }

    public function test_ad_delta_is_never_resent_when_the_proxy_502s_after_commit(): void
    {
        [$device, $name] = $this->provisioned();
        $this->faults['POST /api/users/bulk/data_limit'] = ['commit_502'];
        $this->calls = [];

        $got = $this->subs()->creditAd($device);

        $this->assertSame(500 * 1024 * 1024, $got, 'خواندنِ دوباره نشان داد نشسته → موفق');
        $this->assertSame(1, $this->callCount('POST /api/users/bulk/data_limit'), 'POST هرگز تکرار نمی‌شود');
        $this->assertSame(5 * self::GB + 500 * 1024 * 1024, $this->users[$name]['data_limit'], 'یک بار، نه دو بار');
        $this->assertSame(1, (int) $device->fresh()->ads_watched_today);
    }

    public function test_ad_credit_that_did_not_land_releases_the_daily_slot(): void
    {
        [$device, $name] = $this->provisioned();
        $this->faults['POST /api/users/bulk/data_limit'] = ['fail_500'];

        try {
            $this->subs()->creditAd($device);
            $this->fail('باید PanelException بدهد تا گوگل دوباره بفرستد');
        } catch (\App\Services\Panel\PanelException) {
        }

        $this->assertSame(5 * self::GB, $this->users[$name]['data_limit']);
        $this->assertSame(0, (int) $device->fresh()->ads_watched_today, 'سهمیه‌ی روز پس داده شد');

        // تلاشِ بعدیِ گوگل
        $this->assertSame(500 * 1024 * 1024, $this->subs()->creditAd($device->fresh()));
        $this->assertSame(5 * self::GB + 500 * 1024 * 1024, $this->users[$name]['data_limit']);
    }

    public function test_refused_connection_releases_the_slot_without_reading_back(): void
    {
        [$device, $name] = $this->provisioned();
        $this->faults['POST /api/users/bulk/data_limit'] = ['refused'];

        try {
            $this->subs()->creditAd($device);
            $this->fail('باید PanelException بدهد');
        } catch (\App\Services\Panel\PanelException $e) {
            $this->assertFalse($e->maybeApplied, 'اتصال برقرار نشد = قطعاً اعمال نشده');
        }
        $this->assertSame(0, (int) $device->fresh()->ads_watched_today);
    }

    public function test_ad_credit_with_unknown_outcome_is_not_repeated(): void
    {
        [$device, $name] = $this->provisioned();
        // اعمال شد و جواب نیامد؛ خواندنِ دوباره هم شکست خورد
        $this->faults['POST /api/users/bulk/data_limit'] = ['commit_timeout'];
        $this->faults["GET /api/user/{$name}"] = ['ok', 'fail_500', 'fail_500'];

        try {
            $this->subs()->creditAd($device);
            $this->fail('باید AdCreditUncertain بدهد');
        } catch (\App\Services\Panel\AdCreditUncertain) {
        }

        $this->assertSame(1, (int) $device->fresh()->ads_watched_today, 'سهمیه مصرف‌شده می‌ماند');
        $this->assertSame(5 * self::GB + 500 * 1024 * 1024, $this->users[$name]['data_limit']);
    }

    public function test_ad_daily_cap_holds_even_with_a_stale_device_object(): void
    {
        [$device] = $this->provisioned();
        // دو کال‌بکِ هم‌زمان هر دو «قبل از» به‌روزرسانی، دستگاه را خوانده‌اند
        $stale = $device->fresh();
        $this->subs()->creditAd($device->fresh());
        $this->subs()->creditAd($stale);

        $this->assertSame(0, $this->subs()->creditAd($stale), 'سقف ۲ حتی با شیءِ کهنه');
        $this->assertSame(2, (int) $device->fresh()->ads_watched_today);
    }

    public function test_user_who_ran_out_of_data_is_renewed_when_the_period_ends(): void
    {
        [$device, $name] = $this->provisioned();
        // پاسارگارد limited را هرگز به expired نمی‌برد
        $this->users[$name]['status'] = 'limited';
        $this->users[$name]['used_traffic'] = 5 * self::GB;
        $this->users[$name]['expire'] = now()->subDay()->timestamp;
        Cache::flush();

        $this->catalog()->forDevice($device, 1);

        $this->assertSame('active', $this->users[$name]['status']);
        $this->assertSame(0, $this->users[$name]['used_traffic']);
        $this->assertSame(1, $device->fresh()->panel_sub_version);
    }

    public function test_failed_reset_leaves_the_user_expired_so_the_next_open_retries(): void
    {
        [$device, $name] = $this->provisioned();
        $this->users[$name]['status'] = 'expired';
        $this->users[$name]['used_traffic'] = 5 * self::GB;
        Cache::flush();
        $this->faults["POST /api/user/{$name}/reset"] = ['fail_500'];

        try {
            $this->catalog()->forDevice($device, 1);
        } catch (\App\Exceptions\ApiException) {
            // پنل وسط تمدید شکست؛ نه کانفیگِ پنل ماند نه سرور دستی
        }
        $this->assertSame('expired', $this->users[$name]['status'], 'PUT نرفت چون آخرین قدم است');

        Cache::flush();
        $this->catalog()->forDevice($device->fresh(), 1);

        $this->assertSame('active', $this->users[$name]['status']);
        $this->assertSame(0, $this->users[$name]['used_traffic']);
        $this->assertSame(5 * self::GB, $this->users[$name]['data_limit']);
    }

    public function test_keep_usage_renewal_adds_the_period_quota_exactly_once_even_after_a_failure(): void
    {
        AppSetting::current()->update(['panel_reset_usage_on_renew' => false]);
        [$device, $name] = $this->provisioned();
        $this->users[$name]['status'] = 'expired';
        Cache::flush();
        $this->faults["PUT /api/user/{$name}"] = ['fail_500'];

        try {
            $this->catalog()->forDevice($device, 1);
        } catch (\App\Exceptions\ApiException) {
        }
        Cache::flush();
        $this->catalog()->forDevice($device->fresh(), 1);

        $this->assertSame(10 * self::GB, $this->users[$name]['data_limit'], '۵ + ۵، نه ۵ + ۵ + ۵');
    }

    public function test_limited_user_never_falls_back_to_unmetered_manual_servers(): void
    {
        [$device, $name] = $this->provisioned();
        Server::create([
            'name' => 'Manual DE', 'protocol' => 'vless',
            'config' => 'vless://manual@m.example.net:443#Manual', 'is_active' => true,
        ]);
        $this->users[$name]['status'] = 'limited';
        Cache::flush();

        try {
            $this->catalog()->forDevice($device, 1);
            $this->fail('کاربرِ بی‌حجم نباید کانفیگ بگیرد');
        } catch (\App\Exceptions\ApiException $e) {
            $this->assertSame('quota_exhausted', $e->errorCode);
        }
    }

    public function test_recreated_panel_user_bumps_sub_version_and_drops_dead_configs(): void
    {
        [$device, $name] = $this->provisioned();
        unset($this->users[$name]);           // ادمین کاربر را از پنل پاک کرد
        $this->nextUuid = 'uuid-new';
        Cache::forget("panel:user:{$device->id}");

        $configs = $this->catalog()->forDevice($device, 1);

        $this->assertSame(1, $device->fresh()->panel_sub_version);
        $this->assertStringStartsWith('vless://uuid-new@', $configs[0]['config']);
    }

    public function test_last_good_list_from_before_a_rotation_is_never_served(): void
    {
        [$device, $name] = $this->provisioned();
        $this->users[$name]['status'] = 'expired';
        Cache::forget("panel:user:{$device->id}");
        Cache::forget("panel:configs:{$device->id}:v0");
        // تمدید (و چرخش) موفق، ولی گرفتنِ لینک‌ها شکست می‌خورد
        $id = $this->users[$name]['id'];
        $this->faults["GET /api/user/{$id}/subscription/links_base64"] = ['fail_500', 'fail_500'];
        Server::create([
            'name' => 'Manual', 'protocol' => 'vless',
            'config' => 'vless://manual@m.example.net:443#M', 'is_active' => true,
        ]);

        $configs = $this->catalog()->forDevice($device, 1);

        $this->assertSame(1, $device->fresh()->panel_sub_version);
        $this->assertStringNotContainsString('uuid-a', json_encode($configs), 'UUIDهای مرده زیر نسخه‌ی تازه نرود');
    }

    public function test_zero_period_revives_an_already_expired_user(): void
    {
        [$device, $name] = $this->provisioned();
        AppSetting::current()->update(['panel_default_period_days' => 0]);
        $this->users[$name]['status'] = 'expired';
        Cache::flush();

        $this->subs()->user($device);

        $this->assertSame('active', $this->users[$name]['status']);
        $this->assertSame(0, $this->users[$name]['expire'], 'صفر = بی‌انقضا');
        $this->calls = [];
        $this->subs()->user($device->fresh());
        $this->assertSame([], $this->calls, 'بعد از زنده شدن از کش می‌آید');
    }

    public function test_user_cache_hits_on_a_serializing_store(): void
    {
        Cache::setDefaultDriver('database');   // مثل production؛ serializable_classes=false
        [$device] = $this->provisioned();
        $this->calls = [];

        $this->subs()->user($device);
        $this->subs()->user($device);

        $this->assertSame([], $this->calls, 'کش باید hit شود، نه هر بار GET');
    }

    public function test_panel_without_groups_does_not_count_as_configured(): void
    {
        AppSetting::current()->update(['panel_group_ids' => []]);

        $this->assertFalse(SubscriptionService::enabled());
    }

    public function test_driver_rejects_html_and_a_wrong_base_path(): void
    {
        $driver = new \App\Services\Panel\PasarGuardDriver('https://html.test/dashboard', 'pg_key_x');
        Http::fake(['html.test/*' => Http::response('<html>dashboard</html>', 200)]);

        try {
            $driver->testConnection();
            $this->fail('صفحه‌ی HTML نباید «وصل شد» گزارش شود');
        } catch (\App\Services\Panel\PanelException $e) {
            $this->assertStringContainsString('dashboard', $e->getMessage(), 'به دلیلِ درست: آدرس غلط');
        }
    }

    // ------------------------------------ بازبینیِ سوم + کانفیگ‌های عمومی

    public function test_renewal_whose_put_lands_but_response_is_lost_still_bumps_sub_version(): void
    {
        [$device, $name] = $this->provisioned();
        $this->users[$name]['status'] = 'expired';
        Cache::forget("panel:user:{$device->id}");
        Cache::forget("panel:configs:{$device->id}:v0");
        // PUT روی پنل می‌نشیند ولی جوابش نمی‌رسد
        $this->faults["PUT /api/user/{$name}"] = ['commit_timeout'];

        try {
            $this->catalog()->forDevice($device, 1);
        } catch (\App\Exceptions\ApiException) {
        }
        $this->assertSame('active', $this->users[$name]['status'], 'تمدید روی پنل نشست');

        Cache::forget("panel:user:{$device->id}");
        $configs = $this->catalog()->forDevice($device->fresh(), 1);

        $this->assertSame(1, $device->fresh()->panel_sub_version, 'چرخش باید دقیقاً یک بار اعلام شود');
        $this->assertStringStartsWith('vless://uuid-rotated@', $configs[0]['config']);
    }

    private function publicServer(): void
    {
        Server::create([
            'name' => 'Public DE', 'protocol' => 'vless',
            'config' => 'vless://pub@p.example.net:443#Pub', 'is_active' => true,
        ]);
    }

    public function test_public_servers_are_merged_and_tagged_only_when_the_admin_enables_it(): void
    {
        $this->publicServer();
        [$device] = $this->provisioned();

        $off = $this->catalog()->forDevice($device, 1);
        $this->assertCount(2, $off, 'پیش‌فرض: فقط کانفیگ شخصی');
        $this->assertFalse($off[0]['public']);

        AppSetting::current()->update(['public_servers_with_panel' => true]);
        $on = $this->catalog()->forDevice($device, 1);

        $this->assertCount(3, $on);
        $this->assertSame([false, false, true], array_column($on, 'public'));
        $this->assertSame('Public DE', $on[2]['name']);
    }

    public function test_exhausted_user_gets_public_servers_only_when_both_toggles_are_on(): void
    {
        $this->publicServer();
        [$device, $name] = $this->provisioned();
        $this->users[$name]['status'] = 'limited';
        Cache::flush();

        AppSetting::current()->update(['public_servers_with_panel' => true, 'public_servers_when_exhausted' => false]);
        try {
            $this->catalog()->forDevice($device, 1);
            $this->fail('بدون کلیدِ دوم، کاربرِ بی‌حجم چیزی نمی‌گیرد');
        } catch (\App\Exceptions\ApiException $e) {
            $this->assertSame('quota_exhausted', $e->errorCode);
        }

        AppSetting::current()->update(['public_servers_when_exhausted' => true]);
        $r = $this->catalog()->resolve($device->fresh(), 1);

        $this->assertSame('public', $r['source']);
        $this->assertSame('quota_exhausted', $r['personal']);
        $this->assertSame(['Public DE'], array_column($r['configs'], 'name'), 'فقط عمومی، هرگز کانفیگ شخصیِ مرده');
        $this->assertTrue($r['configs'][0]['public']);
    }
}
