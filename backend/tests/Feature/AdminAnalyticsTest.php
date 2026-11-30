<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'https://localhost/api/admin/v1/analytics';
    private const ZONE = 'Asia/Tehran';

    private function admin(): void
    {
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        User::factory()->create(['email' => 'analytics@example.test', 'password' => 'analytics-test']);
        $this->withBasicAuth('analytics@example.test', 'analytics-test');
        $this->travelTo(CarbonImmutable::parse('2026-11-30 04:45:00', self::ZONE));
    }

    private function install(string $id, ?string $version, string $source, bool $reported): void
    {
        DB::table('app_analytics_installs')->insert([
            'install_key' => $id, 'version' => $version, 'version_source' => $source, 'has_reported' => $reported,
        ]);
    }

    private function bucket(string $id, string $local, int $opens, int $seconds): void
    {
        DB::table('app_usage_buckets')->insert([
            'install_key' => $id, 'start' => CarbonImmutable::parse($local, self::ZONE)->timestamp,
            'opens' => $opens, 'foreground_seconds' => $seconds,
        ]);
    }

    public function test_report_requires_admin_and_bounds_period_and_page(): void
    {
        $this->getJson(self::API.'/summary')->assertUnauthorized();
        $this->getJson(self::API.'/installations')->assertUnauthorized();
        $this->admin();
        $this->getJson(self::API.'/summary?days=0')->assertUnprocessable();
        $this->getJson(self::API.'/installations?days=31')->assertUnprocessable();
        $this->getJson(self::API.'/installations?page=0')->assertUnprocessable();
        $this->getJson(self::API.'/summary?days=30')->assertOk()->assertJsonCount(30, 'daily');
        $this->getJson(self::API.'/summary')->assertOk()->assertJsonPath('days', 7)
            ->assertJsonCount(7, 'daily')->assertJsonCount(24, 'hourly')->assertJsonPath('peak_hour', null);
    }

    public function test_summary_counts_unique_installations_and_local_hour_in_tehran(): void
    {
        $this->admin();
        $this->install('private-key-a', '1.2.0', 'usage', true);
        $this->install('private-key-b', null, 'unknown', false);
        $this->install('private-key-c', '1.1.0', 'usage', true);
        $this->install('private-key-d', '1.2.0', 'usage', true);

        $this->bucket('private-key-c', '2026-11-28 23:30', 3, 500); // Before Tehran midnight.
        $this->bucket('private-key-a', '2026-11-29 00:00', 1, 70);
        $this->bucket('private-key-a', '2026-11-29 00:30', 0, 5);
        $this->bucket('private-key-a', '2026-11-29 23:30', 1, 0);
        $this->bucket('private-key-a', '2026-11-30 00:00', 0, 10);
        $this->bucket('private-key-d', '2026-11-30 00:30', 1, 60);
        $this->bucket('private-key-d', '2026-11-30 01:00', 2, 20);
        $this->bucket('private-key-d', '2026-11-30 05:00', 1, 1000); // Future bucket.

        $summary = $this->getJson(self::API.'/summary?days=2')->assertOk()
            ->assertJsonPath('timezone', self::ZONE)->assertJsonPath('period_start', '2026-11-29')
            ->assertJsonPath('period_end', '2026-11-30')->assertJsonPath('enrolled_installations', 4)
            ->assertJsonPath('reporting_installations', 3)->assertJsonPath('active_installations', 2)
            ->assertJsonPath('opens', 5)->assertJsonPath('foreground_seconds', 165)
            ->assertJsonPath('daily.0.active_installations', 1)->assertJsonPath('daily.1.active_installations', 2)
            ->assertJsonPath('daily.0.foreground_seconds', 75)->assertJsonPath('daily.1.foreground_seconds', 90)
            ->assertJsonPath('peak_hour', 0)->assertJsonPath('hourly.0.foreground_seconds', 145)
            ->assertJsonPath('hourly.1.opens', 2)->assertJsonPath('hourly.23.opens', 1)
            ->assertJsonCount(24, 'hourly')->assertJsonCount(3, 'versions')->assertDontSee('private-key');
        $versions = collect($summary->json('versions'))->keyBy('version');
        $this->assertSame(0, $versions['1.1.0']['active_installations']);
        $this->assertSame(2, $versions['1.2.0']['installations']);
        $this->assertSame(2, $versions['1.2.0']['active_installations']);
        $this->assertSame(1, $versions['']['installations']);
    }

    public function test_paginated_aliases_do_not_expose_keys_or_turn_unmeasured_usage_into_zero(): void
    {
        $this->admin();
        for ($i = 1; $i <= 11; $i++) {
            $this->install(sprintf('secret-installation-%02d', $i), '1.0.0', $i <= 2 ? 'usage' : 'enrollment', $i <= 2);
        }
        $this->bucket('secret-installation-01', '2026-11-30 01:00', 1, 10);
        $this->bucket('secret-installation-01', '2026-11-30 01:30', 0, 11);
        $this->bucket('secret-installation-01', '2026-11-30 02:00', 1, 20);
        $page = $this->getJson(self::API.'/installations?days=1')->assertOk()
            ->assertJsonPath('current_page', 1)->assertJsonPath('last_page', 2)->assertJsonPath('total', 11)
            ->assertJsonCount(10, 'data')->assertJsonPath('data.0.foreground_seconds', 41)
            ->assertJsonPath('data.0.opens', 2)->assertJsonPath('data.0.peak_hour', 1)
            ->assertJsonPath('data.1.foreground_seconds', 0)->assertJsonPath('data.1.peak_hour', null)
            ->assertJsonPath('data.2.has_reported', false)->assertJsonPath('data.2.foreground_seconds', null)
            ->assertJsonPath('data.2.opens', null)->assertJsonPath('data.2.version_source', 'enrollment')
            ->assertJsonMissingPath('data.0.install_key')->assertDontSee('secret-installation');
        $alias = $page->json('data.0.alias');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{12}$/', $alias);
        $this->assertCount(10, array_unique(array_column($page->json('data'), 'alias')));
        $this->getJson(self::API.'/installations?days=7')->assertJsonPath('data.0.alias', $alias);
        $this->getJson(self::API.'/installations?days=1&page=2')->assertOk()->assertJsonCount(1, 'data');
    }
}
