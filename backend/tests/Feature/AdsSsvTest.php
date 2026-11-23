<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\Device;
use App\Services\Ads\AdMobSsvVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * کال‌بک‌های AdMob SSV با یک جفت‌کلید P-256 محلی امضا می‌شوند — دقیقاً مثل گوگل —
 * و تأییدکننده همان کلید عمومی را به‌جای gstatic می‌گیرد. پس خودِ تأیید امضا
 * سنجیده می‌شود، نه یک mock که همیشه true برمی‌گرداند.
 */
class AdsSsvTest extends TestCase
{
    use RefreshDatabase;

    private const REWARD = 500 * 1024 * 1024;
    private const KEY_ID = '3335741209';

    /**
     * کلیدِ صرفاً آزمایشی (بی‌ارزش) برای امضای کال‌بک‌های ساختگی. عمداً ثابت است
     * نه openssl_pkey_new: روی PHP ویندوز بدون openssl.cnf آن تابع false برمی‌گرداند.
     */
    private const TEST_PRIVATE_KEY = <<<'PEM'
-----BEGIN PRIVATE KEY-----
MIGHAgEAMBMGByqGSM49AgEGCCqGSM49AwEHBG0wawIBAQQg+Vmnv+zrdapMcdHd
QB+5ZVAF3GKjfzfar2lobSLf9EmhRANCAASpNfn1lkQUAGohK0SGubJoY8TrDPwg
mneoZxZN/Zm9AhXRHcLKTh/GTb1E6RAFMCy/NFZX0B0FwSdSSugzllxl
-----END PRIVATE KEY-----
PEM;

    private \OpenSSLAsymmetricKey $priv;

    /** @var array<int,array> حالتِ پنلِ ساختگی: id => user */
    private array $users = [];

    private bool $panelDown = false;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        $this->priv = openssl_pkey_get_private(self::TEST_PRIVATE_KEY);
        $pub = openssl_pkey_get_details($this->priv)['key'];
        $this->app->instance(AdMobSsvVerifier::class, new AdMobSsvVerifier(fn () => [self::KEY_ID => $pub]));

        AppSetting::current()->update([
            'panel_enabled'             => true,
            'panel_base_url'            => 'https://panel.test',
            'panel_api_key'             => 'pg_key_test',
            'panel_group_ids'           => [1],
            'panel_default_quota_bytes' => 1024 * 1024 * 1024,
            'panel_default_period_days' => 30,
            'panel_start_on_first_use'  => false,
            'ad_reward_bytes'           => self::REWARD,
            'ad_daily_cap'              => 2,
            'admob_rewarded_id'         => 'ca-app-pub-3940256099942544/5224354917',
        ]);

        Http::fake(fn (Request $r) => $this->panel($r));
    }

    private function panel(Request $r)
    {
        if ($this->panelDown) {
            return Http::response('down', 503);
        }
        $path = parse_url($r->url(), PHP_URL_PATH);
        $body = $r->data();

        if ($r->method() === 'POST' && $path === '/api/user') {
            $id = 100 + count($this->users);
            $this->users[$id] = ['id' => $id, 'username' => $body['username'], 'status' => 'active',
                'used_traffic' => 0, 'data_limit' => $body['data_limit'], 'expire' => $body['expire'] ?? null];

            return Http::response($this->users[$id], 201);
        }
        if (preg_match('#^/api/user/(\w+)$#', $path, $m)) {
            $u = collect($this->users)->firstWhere('username', $m[1]);

            return $u ? Http::response($u, 200) : Http::response(['detail' => 'not found'], 404);
        }
        if ($path === '/api/users/bulk/data_limit') {
            foreach ($body['users'] ?? [] as $id) {
                $this->users[$id]['data_limit'] += $body['amount'];
            }

            return Http::response(['detail' => 'ok'], 200);
        }

        return Http::response(['detail' => 'unexpected'], 500);
    }

    // ------------------------------------------------------------ کمکی

    private function enrolled(): Device
    {
        return Device::create(['verified_until' => now()->addDays(30)]);
    }

    /** کاربرِ پنل را صریحاً می‌سازد؛ بلیت عمداً این کار را نمی‌کند (ساختن تنبل است). */
    private function withPanelUser(Device $device): Device
    {
        app(\App\Services\Panel\SubscriptionService::class)->user($device);

        return $device;
    }

    private function ticketFor(Device $device): string
    {
        return $this->postJson('/api/v1/ads/ticket', [
            'device_id' => $device->id,
            'ts'        => (int) round(microtime(true) * 1000),
            'nonce'     => bin2hex(random_bytes(8)),
        ])->assertOk()->json('ticket');
    }

    /** رشته‌ی query دقیقاً به شکلی که گوگل می‌فرستد، با امضای ECDSA در انتها. */
    private function signedQuery(array $overrides = []): string
    {
        $p = array_merge([
            'ad_network'     => '5450213213286189855',
            'ad_unit'        => '5224354917',
            'reward_amount'  => '1',
            'reward_item'    => 'Reward',
            // ۱۶ رقمی (میکروثانیه) — همان‌طور که گوگل واقعاً می‌فرستد
            'timestamp'      => (string) (int) (microtime(true) * 1_000_000),
            'transaction_id' => 'txn' . bin2hex(random_bytes(6)),
            'user_id'        => 'none',
        ], $overrides);

        $message = http_build_query($p, '', '&', PHP_QUERY_RFC3986);
        openssl_sign($message, $der, $this->priv, OPENSSL_ALGO_SHA256);
        $sig = rtrim(strtr(base64_encode($der), '+/', '-_'), '=');

        return $message . '&signature=' . $sig . '&key_id=' . self::KEY_ID;
    }

    private function ssvCallback(string $query)
    {
        return $this->get('/api/v1/ads/ssv?' . $query);
    }

    private function panelLimit(Device $device): int
    {
        return (int) collect($this->users)->firstWhere('username', $device->fresh()->panel_username)['data_limit'];
    }

    // ------------------------------------------------------------ تست‌ها

    public function test_valid_callback_credits_quota_exactly_once(): void
    {
        $device = $this->enrolled();
        $q = $this->signedQuery(['user_id' => $this->ticketFor($device)]);

        $this->ssvCallback($q)->assertOk();
        $this->assertSame(1024 * 1024 * 1024 + self::REWARD, $this->panelLimit($device));

        // گوگل تا ۵ بار همان کال‌بک را تکرار می‌کند؛ نباید دوباره حجم بدهد
        $this->ssvCallback($q)->assertOk();
        $this->ssvCallback($q)->assertOk();
        $this->assertSame(1024 * 1024 * 1024 + self::REWARD, $this->panelLimit($device));
        $this->assertSame(1, DB::table('ad_rewards')->count());
    }

    public function test_tampered_callback_is_rejected_and_credits_nothing(): void
    {
        $device = $this->enrolled();
        $q = $this->signedQuery(['user_id' => $this->ticketFor($device), 'reward_amount' => '1']);
        // مهاجم reward_amount را بعد از امضا بالا می‌برد
        $tampered = str_replace('reward_amount=1', 'reward_amount=999', $q);

        $this->ssvCallback($tampered)->assertForbidden();
        $this->assertSame(0, DB::table('ad_rewards')->count());
    }

    public function test_unsigned_callback_is_rejected(): void
    {
        $this->get('/api/v1/ads/ssv?transaction_id=x&user_id=y')->assertForbidden();
    }

    /**
     * قفلِ پیش‌پاافتاده‌ترین اشتباهِ SSV: هر چیزی که query را مرتب یا دوباره
     * encode کند (مثل Request::getQueryString) امضا را می‌شکند.
     */
    public function test_reordered_parameters_fail_verification(): void
    {
        $q = $this->signedQuery();
        [$message, $tail] = explode('&signature=', $q, 2);
        parse_str($message, $params);
        // krsort نه ksort: پارامترهای گوگل خودشان الفبایی‌اند، پس ksort چیزی را
        // عوض نمی‌کرد و «مرتب‌شده» همان اصلی می‌ماند (تست بی‌معنا پاس می‌شد).
        krsort($params);
        $reordered = http_build_query($params, '', '&', PHP_QUERY_RFC3986) . '&signature=' . $tail;

        $verifier = $this->app->make(AdMobSsvVerifier::class);
        $this->assertNotSame($q, $reordered, 'ترتیب باید واقعاً عوض شده باشد');
        $this->assertNotNull($verifier->verify($q), 'اصلی معتبر است');
        $this->assertNull($verifier->verify($reordered), 'مرتب‌شده باید رد شود');
    }

    public function test_unknown_ticket_is_acknowledged_but_credits_nothing(): void
    {
        $device = $this->withPanelUser($this->enrolled());

        $this->ssvCallback($this->signedQuery(['user_id' => 'forged-or-expired']))->assertOk();

        $this->assertSame(1024 * 1024 * 1024, $this->panelLimit($device));
        $this->assertSame('unknown_device', DB::table('ad_rewards')->value('outcome'));
    }

    public function test_daily_cap_applies_to_verified_callbacks(): void
    {
        $device = $this->enrolled();
        $t = $this->ticketFor($device);

        foreach (range(1, 3) as $_) {
            $this->ssvCallback($this->signedQuery(['user_id' => $t]))->assertOk();
        }

        $this->assertSame(1024 * 1024 * 1024 + 2 * self::REWARD, $this->panelLimit($device), 'سقف ۲');
        $this->assertSame(['granted', 'granted', 'capped'],
            DB::table('ad_rewards')->orderBy('id')->pluck('outcome')->all());
    }

    /**
     * اگر پنل قطع باشد باید ۵۰۳ بدهیم و ادعای تراکنش را پس بگیریم، تا تلاشِ بعدیِ
     * گوگل پاداش را برساند؛ وگرنه تراکنش «رسیدگی‌شده» می‌ماند و پاداش گم می‌شد.
     */
    public function test_panel_outage_releases_the_claim_so_googles_retry_succeeds(): void
    {
        $device = $this->enrolled();
        $q = $this->signedQuery(['user_id' => $this->ticketFor($device)]);

        $this->panelDown = true;
        Cache::forget("panel:user:{$device->id}");
        $this->ssvCallback($q)->assertStatus(503);
        $this->assertSame(0, DB::table('ad_rewards')->count(), 'ادعا پس گرفته شد');

        $this->panelDown = false;
        $this->ssvCallback($q)->assertOk();
        $this->assertSame(1024 * 1024 * 1024 + self::REWARD, $this->panelLimit($device));
    }

    public function test_callback_for_another_apps_ad_unit_is_ignored(): void
    {
        $device = $this->withPanelUser($this->enrolled());
        $this->ssvCallback($this->signedQuery([
            'user_id' => $this->ticketFor($device),
            'ad_unit' => '9999999999',
        ]))->assertOk();

        $this->assertSame(1024 * 1024 * 1024, $this->panelLimit($device));
    }

    public function test_stale_callback_is_rejected(): void
    {
        $device = $this->enrolled();
        $old = (string) (int) ((microtime(true) - 7200) * 1_000_000);   // دو ساعت پیش

        $this->ssvCallback($this->signedQuery(['user_id' => $this->ticketFor($device), 'timestamp' => $old]))
            ->assertForbidden();
    }

    public function test_timestamp_units_are_detected_by_digit_count(): void
    {
        $this->assertSame(1507770365237, AdMobSsvVerifier::timestampMillis('1507770365237823')); // میکرو
        $this->assertSame(1507770365237, AdMobSsvVerifier::timestampMillis('1507770365237'));    // میلی
        $this->assertSame(1507770365000, AdMobSsvVerifier::timestampMillis('1507770365'));       // ثانیه
        $this->assertNull(AdMobSsvVerifier::timestampMillis('abc'));
    }
}
