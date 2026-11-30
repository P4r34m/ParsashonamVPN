<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\Server;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ManagementApiTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://localhost/api/admin/v1';

    private function admin(): void
    {
        User::factory()->create(['email' => 'admin@example.com', 'password' => 'test-password']);
        $this->withBasicAuth('admin@example.com', 'test-password');
    }

    public function test_every_endpoint_authenticates_and_plain_http_is_rejected(): void
    {
        $this->getJson(self::BASE.'/schema')->assertUnauthorized();
        $this->postJson(self::BASE.'/servers/rotate')->assertUnauthorized();
        $this->getJson(self::BASE.'/settings/999/groups')->assertUnauthorized();
        $this->admin();
        $this->getJson('http://localhost/api/admin/v1/schema')->assertForbidden();
        $this->getJson(self::BASE.'/schema')->assertOk()->assertJsonStructure([
            'resources' => ['servers' => ['fields', 'actions'], 'settings' => ['fields', 'actions']],
        ]);
        $this->withBasicAuth('admin@example.com', 'wrong-password');
        $this->getJson(self::BASE.'/servers')->assertUnauthorized();
    }

    public function test_server_crud_search_bulk_delete_order_and_write_only_config(): void
    {
        $this->admin();
        $root = self::BASE.'/servers';
        $uri = 'vless://user@vpn.example.com:443#Server1';
        $create = $this->postJson($root, ['config' => $uri])->assertCreated()
            ->assertJsonPath('data.name', 'Server1')->assertJsonPath('data.host', 'vpn.example.com')
            ->assertJsonMissingPath('data.config');
        $id = $create->json('data.id');
        $other = $this->postJson($root, ['config' => 'vless://user@vpn.example.com:443#Second'])
            ->assertCreated()->json('data.id');
        $this->patchJson("$root/$id", ['country_code' => 'DE', 'is_premium' => true])->assertOk();
        $this->getJson("$root?q=DE&is_premium=1")->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $id);
        $this->getJson("$root/$id")->assertOk()->assertJsonMissingPath('data.config');
        $this->assertSame($uri, Server::findOrFail($id)->config);
        $this->patchJson("$root/$id", ['host' => 'bad'])->assertUnprocessable();
        $this->postJson("$root/reorder", ['ids' => [$id]])->assertUnprocessable();
        $this->postJson("$root/reorder", ['ids' => [$other, $id]])->assertOk();
        $this->getJson($root)->assertJsonPath('data.0.id', $other);
        $rotation = AppSetting::current()->refresh()->config_rotation_id;
        $this->postJson("$root/rotate")->assertOk();
        $this->assertSame($rotation + 1, AppSetting::current()->config_rotation_id);
        $this->postJson("$root/bulk-delete", ['ids' => [$other, 99999]])->assertUnprocessable();
        $this->assertSame(2, Server::count());
        $this->deleteJson("$root/$id")->assertNoContent();
        $this->postJson("$root/bulk-delete", ['ids' => [$other]])->assertOk();
        $this->assertSame(0, Server::count());
    }

    public function test_banner_media_and_independent_entry_popup(): void
    {
        Storage::fake('local');
        config(['app.url' => 'https://localhost']);
        $settings = AppSetting::current();
        $upload = self::BASE.'/announcement/image';
        $this->postJson($upload)->assertUnauthorized();
        $this->admin();
        $id = $settings->getKey();
        $this->patchJson(self::BASE."/settings/$id", [
            'announcement_enabled' => true, 'announcement' => 'Top bar',
            'entry_banner_enabled' => true, 'entry_banner_text' => 'Welcome',
            'announcement_image_url' => 'https://example.com/header.png',
        ])->assertOk();
        $this->patchJson(self::BASE."/settings/$id", ['entry_banner_image_url' => 'http://invalid.test'])->assertUnprocessable();
        $params = ['settings_id' => $id, 'target' => 'entry_banner'];
        $this->postJson($upload, $params + ['image' => UploadedFile::fake()->create('bad.txt', 1, 'text/plain')])->assertUnprocessable();
        $photo = UploadedFile::fake()->image('photo.jpg', 32, 20);
        $this->postJson($upload, ['settings_id' => $id + 1, 'image' => $photo])->assertConflict();
        $url = $this->postJson($upload, $params + ['image' => $photo])->assertOk()->json('image_url');
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->getJson('/api/v1/settings')->assertOk()
            ->assertJsonPath('announcement.image_url', 'https://example.com/header.png')
            ->assertJsonPath('entry_banner.image_url', $url)->assertJsonPath('entry_banner.text', 'Welcome');
        $this->patchJson(self::BASE."/settings/$id", ['entry_banner_enabled' => false])->assertOk();
        $this->getJson('/api/v1/settings')->assertJsonPath('entry_banner.enabled', false)
            ->assertJsonMissingPath('entry_banner.image_url')->assertJsonPath('announcement.text', 'Top bar');
    }

    public function test_settings_crud_preserves_secrets_and_edits_display_units(): void
    {
        $this->admin();
        $url = self::BASE.'/settings';
        $model = $this->postJson($url, ['panel_api_key' => 'secret123', 'panel_default_quota_bytes' => 2.5])
            ->assertCreated()->assertJsonMissingPath('data.panel_api_key')->json('data.id');
        $this->assertSame(2684354560, AppSetting::findOrFail($model)->panel_default_quota_bytes);
        $this->patchJson("$url/$model", ['announcement' => 'A'])->assertOk();
        $this->getJson("$url/$model")->assertJsonPath('data.panel_default_quota_bytes', 2.5);
        $this->patchJson("$url/$model", ['config_rotation_id' => 999])->assertUnprocessable();
        $this->assertSame('secret123', AppSetting::findOrFail($model)->panel_api_key);
        $this->getJson("$url/$model/groups")->assertUnprocessable();
        $this->postJson("$url/$model/test-panel")->assertUnprocessable();
        $this->postJson("$url/$model/test-telegram")->assertUnprocessable();
        $this->deleteJson("$url/$model")->assertNoContent();
    }
}
