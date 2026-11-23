<?php

namespace Tests\Feature;

use App\Models\Device;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * رگرسیونِ «ثبت‌نامِ دوباره = سهمیه‌ی کاملِ تازه»: هر enroll یک Device و در نتیجه
 * یک کاربرِ پنلِ تازه می‌ساخت، پس گیتِ «حجمت تمام شد، تبلیغ ببین» با انقضای ۳۰ روزه
 * یا پاک کردن داده‌ی اپ دور زده می‌شد.
 */
class EnrollIdentityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('vpn:keygen')->assertSuccessful();
    }

    private function enroll(string $signPub, ?string $installId = null)
    {
        $challenge = $this->getJson('/api/v1/enroll/challenge')->json('challenge');

        return $this->postJson('/api/v1/enroll', array_filter([
            'integrity_token' => 'dev',
            'challenge'       => $challenge,
            'sign_pub'        => $signPub,
            'install_id'      => $installId,
        ]));
    }

    public function test_same_key_re_enrolls_into_the_same_device_and_panel_user(): void
    {
        $id = $this->enroll('KEY-A')->assertOk()->json('device_id');
        Device::find($id)->forceFill([
            'panel_user_id' => 101, 'panel_username' => 'fv_a',
            'verified_until' => now()->subDay(),   // TTL تمام شد
        ])->save();

        $again = $this->enroll('KEY-A')->assertOk()->json('device_id');

        $this->assertSame($id, $again, 'همان ردیف، نه ردیف (و کاربرِ پنلِ) تازه');
        $this->assertSame(1, Device::count());
        $this->assertTrue(Device::find($id)->isUsable(), 'اعتبار تمدید شد');
        $this->assertSame('fv_a', Device::find($id)->panel_username);
    }

    public function test_reinstall_on_the_same_phone_carries_the_panel_user_over(): void
    {
        $old = $this->enroll('KEY-OLD', 'android-id-1')->json('device_id');
        Device::find($old)->forceFill([
            'panel_user_id' => 101, 'panel_username' => 'fv_old', 'panel_sub_version' => 3,
            'ads_watched_today' => 2, 'ads_day' => now()->toDateString(),
        ])->save();

        // داده‌ی اپ پاک شد: کلیدِ تازه، ولی همان ANDROID_ID
        $new = $this->enroll('KEY-NEW', 'android-id-1')->assertOk()->json('device_id');

        $this->assertNotSame($old, $new);
        $n = Device::find($new);
        $this->assertSame('fv_old', $n->panel_username, 'همان کاربرِ پنل، نه سهمیه‌ی کاملِ تازه');
        $this->assertSame(101, $n->panel_user_id);
        $this->assertSame(3, $n->panel_sub_version);
        $this->assertSame(2, $n->ads_watched_today, 'سقفِ تبلیغِ امروز هم با نصبِ دوباره صفر نمی‌شود');
        $this->assertSame('superseded', Device::find($old)->status);
        $this->assertNull(Device::find($old)->panel_username);
    }

    public function test_a_different_phone_gets_its_own_device(): void
    {
        $a = $this->enroll('KEY-1', 'android-id-1')->json('device_id');
        $b = $this->enroll('KEY-2', 'android-id-2')->json('device_id');

        $this->assertNotSame($a, $b);
        $this->assertSame('active', Device::find($a)->status);
    }

    public function test_revoked_device_cannot_escape_by_re_enrolling(): void
    {
        $id = $this->enroll('KEY-A', 'android-id-1')->json('device_id');
        Device::find($id)->forceFill(['status' => 'revoked'])->save();

        $this->enroll('KEY-A')->assertStatus(403)->assertJson(['error' => 'device_disabled']);
        $this->enroll('KEY-B', 'android-id-1')->assertStatus(403)->assertJson(['error' => 'device_disabled']);
        $this->assertSame(1, Device::count());
    }
}
