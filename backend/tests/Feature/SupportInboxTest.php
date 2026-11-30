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

class SupportInboxTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    private function report(string $text): SupportConversation
    {
        $chat = SupportConversation::forDevice(Device::create());
        $chat->addMessage('user', ['client_id' => (string) Str::uuid(), 'text' => $text]);

        return $chat;
    }

    public function test_inbox_requires_panel_login(): void
    {
        $this->get('/admin/support-inbox')->assertRedirect(route('filament.admin.auth.login'));
        $this->actingAs(User::factory()->create());
        $this->get('/admin/support-inbox')->assertOk()->assertSee('گفت‌وگوهای اخیر');
    }

    public function test_admin_replies_to_selected_thread_through_shared_history(): void
    {
        $this->actingAs(User::factory()->create());
        $first = $this->report('First issue');
        $second = $this->report('<script>other issue</script>');
        $ui = Livewire::test(SupportInbox::class)
            ->assertSeeInOrder([$second->alias(), $first->alias()])
            ->assertDontSee('<script>other issue</script>', false)
            ->call('openConversation', $first->id);
        $oldKey = $ui->get('replyKey');
        $ui->set('reply', '   ')->call('sendReply', $first->id, $oldKey)->assertHasErrors(['reply']);
        $ui->set('reply', 'Panel answer')->call('sendReply', $first->id, $oldKey)
            ->assertHasNoErrors()->assertSee('Panel answer')->assertSet('reply', '');
        $ui->call('sendReply', $first->id, $oldKey);
        $this->assertSame(['First issue', 'Panel answer'], collect($first->history([])['messages'])->pluck('text')->all());
        $ui->call('openConversation', $second->id)->set('reply', 'New draft')
            ->call('sendReply', $first->id, $oldKey)->assertSet('reply', 'New draft');
        $this->assertCount(1, $second->history([])['messages']);
        $second->addMessage('support', ['client_id' => (string) Str::uuid(), 'text' => 'From Telegram']);
        $ui->call('$refresh')->assertSee('From Telegram')->assertSet('reply', 'New draft');
    }

    public function test_history_and_recent_list_are_pageable(): void
    {
        $this->actingAs(User::factory()->create());
        $chat = $this->report('Oldest question');
        for ($i = 1; $i <= 51; $i++) {
            $chat->addMessage('user', ['client_id' => (string) Str::uuid(), 'text' => "Question number {$i}."]);
        }
        for ($i = 1; $i <= 12; $i++) {
            $this->report("Other installation {$i}.");
        }
        $oldestVisible = collect($chat->history([])['messages'])->first()['id'];
        Livewire::test(SupportInbox::class)
            ->assertDontSee($chat->alias().'</strong>', false)
            ->call('nextPage', 'threads')->assertSee($chat->alias())
            ->call('openConversation', $chat->id)->assertSee('Question number 51.')->assertDontSee('Oldest question')
            ->call('older', $oldestVisible)->assertSee('Oldest question')
            ->call('latest')->assertSee('Question number 51.')->assertDontSee('Oldest question');
    }
}
