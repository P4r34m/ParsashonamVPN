<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class UpdatePublicationTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://localhost/api/admin/v1/free-app/updates';

    public function test_only_admin_can_queue_and_only_verified_bytes_are_announced(): void
    {
        config(['app.url' => 'https://release.example']);
        $settings = AppSetting::current();
        $settings->update(['min_version' => '1.0.2', 'latest_version' => '1.0.5', 'force_update' => true]);
        $this->artisan('vpn:publish-update --claim')->assertExitCode(3);
        $this->postJson(self::BASE.'/publish')->assertUnauthorized();
        User::factory()->create(['email' => 'admin@example.com', 'password' => 'test-password']);
        $this->withBasicAuth('admin@example.com', 'test-password');
        $this->postJson(self::BASE.'/publish')->assertOk()->assertJsonPath('status', 'queued');
        $this->artisan('vpn:publish-update --claim')->assertSuccessful();
        $this->postJson(self::BASE.'/publish')->assertOk()->assertJsonPath('status', 'running');
        $bytes = 'file-content';
        Http::fakeSequence()->push('incorrect')->push($bytes)->push($bytes);
        $args = ['version' => '1.0.6', 'sha256' => hash('sha256', $bytes)];
        $this->artisan('vpn:publish-update', $args)->assertFailed();
        $this->getJson(self::BASE.'/status')->assertJsonPath('status', 'failed');
        $this->assertSame('1.0.5', $settings->refresh()->latest_version);
        $this->postJson(self::BASE.'/publish')->assertOk();
        $this->artisan('vpn:publish-update --claim')->assertSuccessful();
        $this->artisan('vpn:publish-update', $args)->assertSuccessful();
        $this->getJson(self::BASE.'/status')->assertJsonPath('status', 'published')->assertJsonPath('version', '1.0.6');
        $this->getJson('/api/v1/settings')->assertJsonPath('latest_version', '1.0.6')
            ->assertJsonPath('min_version', '1.0.2')->assertJsonPath('force_update', true)
            ->assertJsonPath('update_url', 'https://release.example/downloads/ParsashonamVPN-1.0.6.apk');
        $this->artisan('vpn:publish-update', ['version' => '1.0.4', 'sha256' => $args['sha256']])->assertFailed();
        $this->assertSame('1.0.6', $settings->refresh()->latest_version);
    }
}
