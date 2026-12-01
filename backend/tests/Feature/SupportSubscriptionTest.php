<?php

namespace Tests\Feature;

use App\Filament\Pages\SupportInbox;
use App\Models\AppSetting;
use App\Models\Device;
use App\Models\SupportConversation;
use App\Models\User;
use App\Services\Panel\PanelDriver;
use App\Services\Panel\PanelException;
use App\Services\Panel\PanelUser;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class SupportSubscriptionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        AppSetting::current()->update([
            'panel_enabled' => true, 'panel_base_url' => 'https://panel.example:8443',
            'panel_api_key' => 'pg_key_placeholder',
        ]);
    }

    private function conversation(?string $name = 'linked', ?int $id = 12): SupportConversation
    {
        $chat = SupportConversation::forDevice(Device::create(['panel_user_id' => $id, 'panel_username' => $name]));
        $chat->addMessage('user', ['client_id' => (string) Str::uuid(), 'text' => 'Report']);
        return $chat;
    }

    private function account(string $link, int $id = 12): PanelUser
    {
        return new PanelUser($id, 'linked', 'limited', 1024, 2048, now()->addDays(2), $link);
    }

    public function test_private_deep_link_requires_login_and_reflects_rotation_on_every_visit(): void
    {
        $chat = $this->conversation();
        $url = '/admin/support-subscription/'.$chat->public_id;
        $panel = $this->mock(PanelDriver::class);
        $panel->shouldReceive('getUser')->twice()->with('linked')->andReturn(
            $this->account('/sub/one'), $this->account('https://subs.example/sub/two'),
        );
        $this->get($url)->assertRedirect(route('filament.admin.auth.login'));
        $this->actingAs(User::factory()->create());
        $resp = $this->get($url)->assertOk()->assertSee($chat->alias())->assertSee('https://panel.example:8443/sub/one')
            ->assertSee('حجم تمام شده')->assertSee('2.00 KB')->assertSee('1.00 KB')->assertSee('زمان باقی‌مانده');
        $this->assertStringContainsString('no-store', $resp->headers->get('Cache-Control'));
        $this->get($url)->assertOk()->assertSee('https://subs.example/sub/two')->assertDontSee('sub/one');
        $this->get('/admin/support-subscription/'.Str::uuid())->assertNotFound();
    }

    public function test_inbox_refetches_on_selection_and_same_chat_reopen_but_not_polling(): void
    {
        $first = $this->conversation();
        $second = $this->conversation('other', 13);
        $this->actingAs(User::factory()->create());
        $panel = $this->mock(PanelDriver::class);
        $panel->shouldReceive('getUser')->with('linked')->twice()->andReturn($this->account('/sub/initial'), $this->account('/sub/current'));
        $panel->shouldReceive('getUser')->with('other')->once()->andThrow(new PanelException('private panel details'));
        $ui = Livewire::test(SupportInbox::class)->call('openConversation', $first->id)->assertSee('sub/initial')
            ->call('$refresh')->assertSee('sub/initial')->call('openConversation', $first->id)
            ->assertSee('sub/current')->assertDontSee('sub/initial')->assertSee('اشتراک این کاربر');
        $ui->call('openConversation', $second->id)->assertDontSee('sub/current')
            ->assertDontSee('private panel details')->assertSee('دریافت اطلاعات فعلی اشتراک از پنل ممکن نشد.')
            ->call('closeConversation')->assertSet('subscription', []);
    }

    public function test_unlinked_removed_and_reassigned_accounts_never_provision_or_expose_other_links(): void
    {
        $this->actingAs(User::factory()->create());
        $unlinked = $this->conversation(null, null);
        $linked = $this->conversation();
        $panel = $this->mock(PanelDriver::class);
        $panel->shouldReceive('getUser')->with('linked')->twice()->andReturn(null, $this->account('https://third.example/secret', 99));
        $this->get('/admin/support-subscription/'.$unlinked->public_id)->assertOk()->assertSee('برای این نصب اشتراکی ثبت نشده است.');
        $this->get('/admin/support-subscription/'.$linked->public_id)->assertOk()->assertSee('در پنل پیدا نشد.');
        $this->get('/admin/support-subscription/'.$linked->public_id)->assertOk()->assertSee('در پنل پیدا نشد.')->assertDontSee('third.example');
    }
}
