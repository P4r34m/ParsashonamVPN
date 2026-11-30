<?php

namespace Tests\Feature;

use App\Filament\Resources\AppSettings\Pages\EditAppSetting;
use App\Models\AppSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * فرم تنظیمات پنل ادمین واقعاً رندر شود — نه فقط از نظر سینتکس درست باشد.
 * هر کلاس یا متدِ اشتباهِ Filament در اسکیمای فرم اینجا به 500 تبدیل می‌شود.
 */
class PanelSettingsFormTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['email' => 'admin@test.local']);
    }

    public function test_settings_edit_page_renders_with_panel_section(): void
    {
        $setting = AppSetting::current();

        $res = $this->actingAs($this->admin())
            ->get("/admin/app-settings/{$setting->id}/edit");

        $res->assertOk();
        $res->assertSee('اتصال به پنل VPN (پاسارگارد)');
        $res->assertSee('کلید API');
        $res->assertSee('گروه‌های کاربر جدید');
        $res->assertSee('تست اتصال و خواندن گروه‌ها');
    }

    /**
     * وقتی آدرس و کلید پر است، گروه‌ها باید زنده از پنل خوانده و به‌صورت
     * چک‌باکس نشان داده شوند. پنل را با Http::fake شبیه‌سازی می‌کنیم.
     */
    public function test_groups_are_listed_live_from_the_panel(): void
    {
        Http::fake([
            'panel.test/api/groups*' => Http::response([
                'groups' => [
                    ['id' => 1, 'name' => 'Germany-Free'],
                    ['id' => 7, 'name' => 'Premium-Pool'],
                ],
            ]),
        ]);

        $setting = AppSetting::current();
        $setting->update([
            'panel_enabled'  => true,
            'panel_base_url' => 'https://panel.test',
            'panel_api_key'  => 'pg_key_test',
        ]);

        $res = $this->actingAs($this->admin())
            ->get("/admin/app-settings/{$setting->id}/edit");

        $res->assertOk();
        $res->assertSee('Germany-Free');
        $res->assertSee('Premium-Pool');

        // کلید باید با هدر درست فرستاده شده باشد، نه به‌صورت Bearer
        Http::assertSent(fn ($req) => $req->hasHeader('X-Api-Key', 'pg_key_test'));
    }

    public function test_replacing_a_removed_group_with_the_visible_group(): void
    {
        Http::fake(['panel.test/api/groups*' => Http::response([
            'groups' => [['id' => 17, 'name' => 'App']],
        ])]);
        $setting = AppSetting::current();
        $setting->update([
            'panel_enabled' => true,
            'panel_base_url' => 'https://panel.test',
            'panel_api_key' => 'pg_key_test',
            'panel_group_ids' => [3],
        ]);
        $this->actingAs($this->admin());
        $page = Livewire::test(EditAppSetting::class, ['record' => $setting->getRouteKey()]);
        $page->assertSee('App');
        // Livewire appends a checked ID to the pre-existing checkbox state.
        $page->set('data.panel_group_ids', [...$page->get('data.panel_group_ids'), '17'])
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame([17], $setting->fresh()->panel_group_ids);

        $page->set('data.panel_group_ids', ['999'])->call('save')->assertHasFormErrors();
        $this->assertSame([17], $setting->fresh()->panel_group_ids);
    }

    /** اگر پنل در دسترس نباشد، فرم نباید بترکد؛ فقط فهرست گروه‌ها خالی می‌ماند. */
    public function test_form_survives_an_unreachable_panel(): void
    {
        Http::fake(['*' => Http::response('down', 503)]);

        $setting = AppSetting::current();
        $setting->update([
            'panel_base_url' => 'https://panel.test',
            'panel_api_key'  => 'pg_key_test',
        ]);

        $this->actingAs($this->admin())
            ->get("/admin/app-settings/{$setting->id}/edit")
            ->assertOk();
    }

    /** کلید API در دیتابیس نباید به‌صورت متن خام ذخیره شود. */
    public function test_api_key_is_encrypted_at_rest(): void
    {
        $setting = AppSetting::current();
        $setting->update(['panel_api_key' => 'pg_key_secret_value']);

        $raw = \DB::table('app_settings')->where('id', $setting->id)->value('panel_api_key');

        $this->assertNotSame('pg_key_secret_value', $raw);
        $this->assertStringNotContainsString('pg_key_secret_value', (string) $raw);
        $this->assertSame('pg_key_secret_value', $setting->fresh()->panel_api_key);
    }
}
