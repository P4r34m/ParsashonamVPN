<?php

namespace Tests\Feature;

use App\Filament\Pages\SupportInbox;
use App\Models\Device;
use App\Models\SupportConversation;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class SupportDiagnosticsInboxTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create());
    }

    private function conversation(): SupportConversation
    {
        $chat = SupportConversation::forDevice(Device::create());
        $chat->addMessage('user', ['client_id' => (string) Str::uuid(), 'text' => 'اتصال برقرار نشد.']);

        return $chat;
    }

    public function test_admin_selects_levels_and_user_report_or_refusal_appears_in_same_chat(): void
    {
        $chat = $this->conversation();
        $other = $this->conversation();
        $ui = Livewire::test(SupportInbox::class)->call('openConversation', $chat->id);
        $key = $ui->get('diagnosticKey');
        $ui->set('diagnosticLevels', [])->call('requestDiagnostics', $chat->id, $key)->assertHasErrors('diagnosticLevels');
        $ui->set('diagnosticLevels', ['invalid'])->call('requestDiagnostics', $chat->id, $key)->assertHasErrors('diagnosticLevels.0');
        $ui->set('diagnosticLevels', ['error', 'info'])->call('requestDiagnostics', $chat->id, $key)
            ->assertHasNoErrors()->assertSee('در انتظار پاسخ کاربر');
        $ui->call('requestDiagnostics', $chat->id, $key);
        $this->assertCount(2, $chat->history([])['messages']);
        $request = collect($chat->history([])['messages'])->last();
        $this->assertEqualsCanonicalizing(['error', 'info'], $request['levels']);
        $log = "Parsashonam VPN 1.0.17\n".now('UTC')->format('Y-m-d H:i:s').' UTC+00:00  [ERROR] tunnel-service CORE_START_FAILED';
        $chat->respondToDiagnostics(['request_id' => $request['request_id'], 'approved' => true, 'report' => $log]);
        $ui->call('$refresh')->assertSee('مشاهدهٔ گزارش لاگ اتصال')->assertSee('کاربر ارسال لاگ را تأیید کرد.')
            ->assertSee('tunnel-service CORE_START_FAILED');

        $staleKey = $ui->get('diagnosticKey');
        $ui->call('openConversation', $other->id)->assertDontSee('CORE_START_FAILED')
            ->call('requestDiagnostics', $chat->id, $staleKey);
        $this->assertCount(1, $other->history([])['messages']);
        $this->assertCount(3, $chat->history([])['messages']);
        $ui->set('diagnosticLevels', ['warning'])->call('requestDiagnostics', $other->id, $ui->get('diagnosticKey'));
        $request = collect($other->history([])['messages'])->last();
        $other->respondToDiagnostics(['request_id' => $request['request_id'], 'approved' => false]);
        $ui->call('$refresh')->assertSee('کاربر درخواست ارسال لاگ اتصال را رد کرد.')
            ->assertDontSee('مشاهدهٔ گزارش لاگ اتصال');
    }
}
