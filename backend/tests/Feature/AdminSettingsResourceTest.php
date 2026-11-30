<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Services\Admin\SettingsResource;
use App\Services\Telegram\TelegramSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AdminSettingsResourceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        TelegramSettings::flush();
    }

    public function test_partial_edits_keep_secrets_and_convert_form_units(): void
    {
        $record = AppSetting::current();
        $record->update([
            'telegram_bot_token' => '123456:abcdefghijklmnopqrstuv',
            'panel_api_key' => 'secret-panel-key',
            'panel_enabled' => true,
            'panel_group_ids' => [7],
        ]);
        $input = [
            'telegram_admin_ids' => '۱۱۱، ۲۲۲',
            'panel_default_quota_bytes' => 1.5,
            'ad_reward_bytes' => 2.5,
            'telegram_bot_token' => null,
        ];
        $record->update(SettingsResource::attributes(Request::create('/', 'PATCH', $input), false, $record));

        $record->refresh();
        $this->assertSame(1610612736, $record->panel_default_quota_bytes);
        $this->assertSame(2621440, $record->ad_reward_bytes);
        $this->assertSame('111, 222', $record->telegram_admin_ids);
        $this->assertSame('123456:abcdefghijklmnopqrstuv', $record->telegram_bot_token);

        $view = SettingsResource::values($record);
        $this->assertEquals(1.5, $view['panel_default_quota_bytes']);
        $this->assertArrayNotHasKey('telegram_bot_token', $view);
        $this->assertArrayNotHasKey('panel_api_key', $view);
        $this->assertStringNotContainsString('secret-panel-key', json_encode($view));
    }

    public function test_enabled_panel_requires_groups_in_merged_record(): void
    {
        $record = AppSetting::current();
        $record->update(['panel_enabled' => true, 'panel_group_ids' => [2]]);

        $this->expectException(ValidationException::class);
        SettingsResource::attributes(Request::create('/', 'PATCH', ['panel_group_ids' => []]), false, $record);
    }

    public function test_operational_columns_cannot_be_written(): void
    {
        $this->expectException(ValidationException::class);
        SettingsResource::attributes(Request::create('/', 'PATCH', ['telegram_update_offset' => 7]), false);
    }

    public function test_panel_groups_and_test_connection_use_the_selected_record(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://panel.test/api/groups' => Http::response([['id' => 3, 'name' => 'Test group']])]);
        $record = AppSetting::create(['panel_base_url' => 'https://panel.test', 'panel_api_key' => 'pg_key_test']);
        $resource = new SettingsResource;
        $this->assertSame([3 => 'Test group'], $resource->groups($record)->getData(true)['data']);
        $this->assertSame(200, $resource->testPanel($record)->status());
    }
}
