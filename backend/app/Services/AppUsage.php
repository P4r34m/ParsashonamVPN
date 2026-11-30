<?php

namespace App\Services;

use App\Models\Device;
use Illuminate\Support\Facades\DB;

final class AppUsage
{
    public const VERSION_PATTERN = '/\A[0-9][a-zA-Z0-9._+\-]{0,31}\z/';

    public static function installationKey(Device $device): string
    {
        return $device->analytics_key ?? $device->install_hash ?? $device->sign_pub_hash ?? $device->id;
    }

    /** Called inside the enrollment transaction. */
    public static function register(Device $device): void
    {
        $key = self::installationKey($device);
        DB::table('app_analytics_installs')->insertOrIgnore(['install_key' => $key]);
        if (preg_match(self::VERSION_PATTERN, $device->app_version ?? '')) {
            DB::table('app_analytics_installs')->where('install_key', $key)->update([
                'version' => $device->app_version,
                'version_source' => 'enrollment',
                'version_at_ms' => now()->getTimestampMs(),
            ]);
        }
    }

    /** Counters are cumulative within a half hour. A retry never adds usage twice. */
    public static function report(Device $device, string $version, int $ts, array $buckets): void
    {
        $key = self::installationKey($device);
        DB::transaction(function () use ($key, $version, $ts, $buckets) {
            DB::table('app_analytics_installs')->insertOrIgnore(['install_key' => $key]);
            $install = DB::table('app_analytics_installs')->where('install_key', $key);
            $state = (clone $install)->lockForUpdate()->first();
            $fields = ['has_reported' => true];
            if ($state->version_at_ms === null || $ts >= $state->version_at_ms || $version === $state->version) {
                $fields += [
                    'version' => $version,
                    'version_source' => 'usage',
                    'version_at_ms' => max((int) $state->version_at_ms, $ts),
                ];
            }
            $install->update($fields);

            $cutoff = intdiv(now()->subDays(7)->timestamp, 1800) * 1800;
            $recent = array_filter($buckets, fn ($bucket) => $bucket['start'] >= $cutoff
                && ($bucket['opens'] > 0 || $bucket['foreground_seconds'] > 0));
            if ($recent === []) {
                return;
            }

            $existing = DB::table('app_usage_buckets')->where('install_key', $key)
                ->whereIn('start', array_column($recent, 'start'))->lockForUpdate()->get()->keyBy('start');
            $rows = [];
            foreach ($recent as $bucket) {
                $old = $existing->get($bucket['start']);
                $rows[] = [
                    'install_key' => $key,
                    'start' => $bucket['start'],
                    'opens' => max($old->opens ?? 0, $bucket['opens']),
                    'foreground_seconds' => max($old->foreground_seconds ?? 0, $bucket['foreground_seconds']),
                ];
            }
            DB::table('app_usage_buckets')->upsert($rows, ['install_key', 'start'], ['opens', 'foreground_seconds']);
        }, 3);
    }
}
