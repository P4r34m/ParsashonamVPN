<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_analytics_installs', function (Blueprint $table) {
            $table->string('install_key', 64)->primary();
            $table->string('version', 32)->nullable();
            $table->string('version_source', 16)->default('unknown');
            $table->unsignedBigInteger('version_at_ms')->nullable();
            $table->boolean('has_reported')->default(false);
        });

        Schema::create('app_usage_buckets', function (Blueprint $table) {
            $table->string('install_key', 64);
            $table->unsignedBigInteger('start')->index();
            $table->unsignedSmallInteger('opens');
            $table->unsignedSmallInteger('foreground_seconds');
            $table->primary(['install_key', 'start']);
            $table->foreign('install_key')->references('install_key')->on('app_analytics_installs')->cascadeOnDelete();
        });

        Schema::table('devices', function (Blueprint $table) {
            $table->string('analytics_key', 64)->nullable();
        });

        DB::table('devices')->update(['analytics_key' => DB::raw('COALESCE(install_hash, sign_pub_hash, CAST(id AS CHAR(36)))')]);

        // A legacy installation may have several superseded enrollment rows.
        // Keep the latest available version without manufacturing usage events.
        $current = null;
        $rows = [];
        foreach (DB::table('devices')->select('analytics_key', 'app_version')
            ->orderBy('analytics_key')->orderByDesc('created_at')->orderByDesc('id')->lazy(500) as $device) {
            $key = $device->analytics_key;
            if ($current !== $key) {
                if (count($rows) >= 250) {
                    DB::table('app_analytics_installs')->insert(array_values($rows));
                    $rows = [];
                }
                $current = $key;
                $rows[$key] = ['install_key' => $key, 'version' => null, 'version_source' => 'unknown'];
            }
            if ($rows[$key]['version'] === null && preg_match('/\A[0-9][a-zA-Z0-9._+\-]{0,31}\z/', $device->app_version ?? '')) {
                $rows[$key]['version'] = $device->app_version;
                $rows[$key]['version_source'] = 'enrollment';
            }
        }
        if ($rows) {
            DB::table('app_analytics_installs')->insert(array_values($rows));
        }
    }

    public function down(): void
    {
        Schema::table('devices', fn (Blueprint $table) => $table->dropColumn('analytics_key'));
        Schema::dropIfExists('app_usage_buckets');
        Schema::dropIfExists('app_analytics_installs');
    }
};
