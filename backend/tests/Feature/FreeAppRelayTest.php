<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\User;
use App\Services\Telegram\FreeAppRelay;
use App\Services\Telegram\TelegramMessage;
use App\Services\Telegram\TelegramNotifier;
use App\Services\Telegram\TelegramSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FreeAppRelayTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://localhost/api/admin/v1/free-app/notifications';

    private const DEST = ['chat_id' => '-100123', 'thread_id' => 17];

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        TelegramSettings::flush();
        Http::fake();
    }

    private function admin(): void
    {
        User::factory()->create(['email' => 'bot@example.org', 'password' => 'test-password']);
        $this->withBasicAuth('bot@example.org', 'test-password');
    }

    public function test_only_authenticated_admin_can_register_valid_group_and_ack(): void
    {
        $this->postJson(self::URL.'/poll', self::DEST)->assertUnauthorized();
        $this->postJson(self::URL.'/ack', ['ids' => [1]])->assertUnauthorized();
        $this->admin();
        $this->postJson(self::URL.'/poll', ['chat_id' => '123', 'thread_id' => 1])->assertUnprocessable();
        $this->postJson(self::URL.'/poll', ['chat_id' => '-123', 'thread_id' => 0])->assertUnprocessable();
        $this->postJson(self::URL.'/ack', ['ids' => [0]])->assertUnprocessable();
        $this->assertNull(FreeAppRelay::destination());
    }

    public function test_durable_retries_actual_alerts_redacted_change_group_and_ack(): void
    {
        $this->admin();
        $record = AppSetting::current();
        $record->update(['panel_api_key' => 'secret-panel-key', 'telegram_enabled' => false]);
        $this->postJson(self::URL.'/poll', self::DEST)->assertOk()->assertJsonPath('data', []);
        $this->assertTrue($record->refresh()->telegram_enabled);

        $notifier = app(TelegramNotifier::class);
        $notifier->notify(new TelegramMessage('ignore.filtered', 'warning'));
        $notifier->notify(new TelegramMessage('api.error', 'error', reason: 'secret-panel-key'));
        $notifier->notify(new TelegramMessage('api.error', 'error', reason: 'secret-panel-key'));
        $batch = $this->postJson(self::URL.'/poll', self::DEST)->assertOk()->assertJsonCount(1, 'data')->json('data');
        $this->assertStringContainsString('api.error', $batch[0]['html']);
        $this->assertStringNotContainsString('secret-panel-key', $batch[0]['html']);
        $this->assertNull($record->refresh()->telegram_last_ok_at);

        $this->postJson(self::URL.'/poll', ['chat_id' => '-200', 'thread_id' => 23])
            ->assertOk()->assertJsonPath('data', $batch);
        $this->assertSame('-200', FreeAppRelay::destination()->chat_id);
        $this->postJson(self::URL.'/ack', ['ids' => [$batch[0]['id']]])->assertOk();
        $this->postJson(self::URL.'/ack', ['ids' => [$batch[0]['id']]])->assertOk();
        $this->assertNotNull($record->refresh()->telegram_last_ok_at);
        $this->postJson(self::URL.'/poll', self::DEST)->assertOk()->assertJsonCount(0, 'data');
        Http::assertNothingSent();
    }

    public function test_managed_toggle_and_legacy_credentials_do_not_poll_or_send_direct(): void
    {
        $record = AppSetting::current();
        $record->update([
            'telegram_bot_token' => '123456:abcdefghijklmnopqrstuv',
            'telegram_admin_ids' => '123456', 'telegram_chat_id' => '-100456',
        ]);
        FreeAppRelay::poll('-100123', 1);
        $record->refresh()->update(['telegram_enabled' => false]);
        FreeAppRelay::poll('-100123', 2);
        $this->assertFalse($record->fresh()->telegram_enabled);
        $this->artisan('telegram:poll --once')->assertSuccessful();
        app(TelegramNotifier::class)->notify(new TelegramMessage('off.critical', 'critical'));
        $this->assertDatabaseCount('free_app_notifications', 0);
        $this->artisan('telegram:test')->assertSuccessful();
        $this->assertDatabaseCount('free_app_notifications', 1);
        Http::assertNothingSent();
    }

    public function test_full_queue_retains_newest_alerts_and_returns_oldest_retained_batch_first(): void
    {
        FreeAppRelay::poll('-100123', 1);
        $records = array_fill(0, FreeAppRelay::CAPACITY, ['html' => 'old', 'created_at' => now()]);
        foreach (array_chunk($records, 100) as $chunk) {
            DB::table('free_app_notifications')->insert($chunk);
        }
        $discard = DB::table('free_app_notifications')->min('id');
        FreeAppRelay::enqueue('new');
        $this->assertDatabaseCount('free_app_notifications', FreeAppRelay::CAPACITY);
        $this->assertDatabaseMissing('free_app_notifications', ['id' => $discard]);
        $batch = FreeAppRelay::poll('-100123', 1);
        $this->assertCount(FreeAppRelay::BATCH, $batch);
        $this->assertEquals($discard + 1, $batch[0]->id);
        $this->assertDatabaseHas('free_app_notifications', ['html' => 'new']);
    }
}
