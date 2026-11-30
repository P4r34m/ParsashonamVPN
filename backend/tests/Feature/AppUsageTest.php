<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Services\Security\RequestSecurity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use OpenSSLAsymmetricKey;
use Tests\TestCase;

class AppUsageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('vpn:keygen')->assertSuccessful();
    }

    public function test_retries_and_key_rotation_do_not_duplicate_installation_or_usage(): void
    {
        [$id, $key] = $this->enroll('1.0.0');
        $start = intdiv(time(), 1800) * 1800;
        $bucket = ['start' => $start, 'opens' => 3, 'foreground_seconds' => 90];
        $this->usage($id, $key, '1.0.0', [$bucket])->assertOk();
        $this->usage($id, $key, '1.0.0', [$bucket])->assertOk();

        [$newId, $newKey] = $this->enroll('1.1.0');
        $this->assertNotSame($id, $newId);
        $this->usage($id, $key, '1.0.0', [$bucket])->assertUnauthorized();
        $bucket['opens'] = 1;
        $bucket['foreground_seconds'] = 110;
        $this->usage($newId, $newKey, '1.1.0', [$bucket])->assertOk()->assertExactJson(['ok' => true]);
        $this->assertDatabaseCount('app_analytics_installs', 1);
        $this->assertDatabaseHas('app_analytics_installs', ['version' => '1.1.0', 'version_source' => 'usage', 'has_reported' => true]);
        $this->assertDatabaseCount('app_usage_buckets', 1);
        $this->assertDatabaseHas('app_usage_buckets', ['start' => $start, 'opens' => 3, 'foreground_seconds' => 110]);
    }

    public function test_usage_always_requires_an_enrolled_device_and_valid_signature(): void
    {
        config(['vpn.request.require_signature' => false]);
        [$id, $key] = $this->enroll();
        $this->usage((string) \Illuminate\Support\Str::uuid(), $key, '1.0.0', [])->assertUnauthorized();
        $differentKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $this->usage($id, $differentKey, '1.0.0', [])->assertForbidden();
        $this->assertDatabaseHas('app_analytics_installs', ['has_reported' => false]);
    }

    public function test_old_and_empty_reports_cannot_overwrite_latest_version_or_invent_activity(): void
    {
        [$id, $key] = $this->enroll();
        $now = (int) round(microtime(true) * 1000);
        $start = intdiv(time(), 1800) * 1800;
        $this->usage($id, $key, '2.0.0-beta+9', [], $now)->assertOk();
        $this->usage($id, $key, '1.0.0', [
            ['start' => $start - 8 * 86400, 'opens' => 1, 'foreground_seconds' => 10],
            ['start' => $start, 'opens' => 0, 'foreground_seconds' => 0],
        ], $now - 2000)->assertOk();
        $this->assertDatabaseCount('app_usage_buckets', 0);
        $this->assertDatabaseHas('app_analytics_installs', ['version' => '2.0.0-beta+9', 'has_reported' => true]);
    }

    public function test_validates_bounds_alignment_shape_and_version(): void
    {
        [$id, $key] = $this->enroll();
        $start = intdiv(time(), 1800) * 1800;
        $bucket = ['start' => $start, 'opens' => 1, 'foreground_seconds' => 45];
        foreach ([
            ['start' => $start + 1800], ['start' => $start - 1], ['opens' => -1],
            ['foreground_seconds' => 1801], ['app_name' => 'other-app'],
        ] as $invalid) {
            $this->usage($id, $key, '1.0.0', [$invalid + $bucket])->assertUnprocessable();
        }
        $this->usage($id, $key, '1.0.0', [$bucket, $bucket])->assertUnprocessable();
        $this->usage($id, $key, '1.0.0', array_fill(0, 49, $bucket))->assertUnprocessable();
        $this->usage($id, $key, '<anything>', [])->assertUnprocessable();
        $this->assertDatabaseCount('app_usage_buckets', 0);
    }

    public function test_existing_devices_backfill_once_with_latest_known_enrollment_version(): void
    {
        $legacy = ['install_hash' => str_repeat('b', 64)];
        Device::create($legacy + ['app_version' => '1.0', 'created_at' => now()->subDays(3)]);
        Device::create($legacy + ['app_version' => '1.9', 'created_at' => now()->subDays(2)]);
        Device::create($legacy + ['app_version' => null, 'created_at' => now()->subDay()]);
        $unknown = Device::create(['app_version' => null]);
        $migration = require database_path('migrations/2026_11_30_172000_create_app_usage_tables.php');
        $migration->down();
        $migration->up();

        $this->assertDatabaseCount('app_analytics_installs', 2);
        $this->assertDatabaseHas('app_analytics_installs', ['version' => '1.9', 'version_source' => 'enrollment', 'has_reported' => false]);
        $this->assertDatabaseHas('app_analytics_installs', ['install_key' => $unknown->id, 'version' => null, 'version_source' => 'unknown']);
        $this->assertSame(3, DB::table('devices')->where('analytics_key', $legacy['install_hash'])->count());
        $this->assertDatabaseCount('app_usage_buckets', 0);
    }

    private function enroll(?string $version = null): array
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $pem = openssl_pkey_get_details($key)['key'];
        $challenge = $this->getJson('/api/v1/enroll/challenge')->assertOk()->json('challenge');
        $id = $this->postJson('/api/v1/enroll', [
            'sign_pub' => preg_replace('/-----[^-]+-----|\s+/', '', $pem),
            'challenge' => $challenge, 'integrity_token' => 'dev',
            'install_id' => 'test-installation', 'app_version' => $version,
        ])->assertOk()->json('device_id');

        return [$id, $key];
    }

    private function usage(string $id, OpenSSLAsymmetricKey $key, string $version, array $buckets, ?int $ts = null): TestResponse
    {
        $ts ??= (int) round(microtime(true) * 1000);
        $nonce = bin2hex(random_bytes(16));
        $path = '/api/v1/usage';
        $raw = json_encode(['device_id' => $id, 'ts' => $ts, 'nonce' => $nonce,
            'app_version' => $version, 'buckets' => $buckets], JSON_THROW_ON_ERROR);
        openssl_sign(RequestSecurity::stringToSign('POST', $path, $ts, $nonce, $raw), $sig, $key, OPENSSL_ALGO_SHA256);

        return $this->call('POST', $path, [], [], [], [
            'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'HTTP_X_SIG' => base64_encode($sig),
        ], $raw);
    }
}
