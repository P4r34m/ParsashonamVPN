<?php

namespace App\Providers;

use App\Models\AppSetting;
use App\Services\Admin\TutorialsResource;
use App\Services\Cache\SqliteRateLimitStore;
use Illuminate\Support\Facades\Cache;
use App\Services\Panel\PanelDriver;
use App\Services\Panel\PasarGuardDriver;
use App\Services\Security\Attestation\GooglePlayIntegrityVerifier;
use App\Services\Security\Attestation\NullPlayIntegrityVerifier;
use App\Services\Security\Attestation\PlayIntegrityVerifier;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // انتخاب درایور بررسی صحت دستگاه بر اساس config/vpn.php
        $this->app->bind(PlayIntegrityVerifier::class, function () {
            return match (config('vpn.attestation.driver', 'null')) {
                'google' => new GooglePlayIntegrityVerifier(
                    packageName: (string) config('vpn.attestation.android_package'),
                    credentialsPath: config('vpn.attestation.google_credentials'),
                    expectedCertSha256: (array) config('vpn.attestation.expected_cert_sha256', []),
                ),
                default => new NullPlayIntegrityVerifier(),
            };
        });

        // درایور پنل از تنظیمات دیتابیس ساخته می‌شود، نه .env — چون ادمین باید
        // بتواند آدرس و کلید را از پنل عوض کند بدون دسترسی به سرور.
        // bind (نه singleton) تا تغییر تنظیمات در همان درخواست هم اثر کند.
        $this->app->bind(PanelDriver::class, function () {
            $s = AppSetting::current();

            return match ($s->panel_driver ?? 'pasarguard') {
                default => new PasarGuardDriver(
                    baseUrl: (string) $s->panel_base_url,
                    apiKey: (string) $s->panel_api_key,
                ),
            };
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Livewire validates its temporary upload before the tutorial form runs.
        if (config('livewire.temporary_file_upload.rules') === null) {
            config(['livewire.temporary_file_upload.rules' => ['required', 'file', 'max:'.TutorialsResource::MAX_VIDEO_KIB]]);
        }

        Cache::extend('database_limiter', function ($app, $config) {
            $db = $app['config']['cache.stores.database'];
            $store = new SqliteRateLimitStore(
                $app['db']->connection($db['connection'] ?? null),
                $db['table'],
                $db['prefix'] ?? $app['config']['cache.prefix'],
            );

            return Cache::repository($store, $config);
        });

        // fail-closed: در production نباید با پیکربندی ناامن بالا بیاید.
        if (app()->environment('production')) {
            $insecure = config('vpn.attestation.driver') === 'null'
                || ! config('vpn.request.require_signature');
            if ($insecure) {
                throw new \RuntimeException(
                    'FreeVPN insecure config in production: '.
                    'set VPN_ATTESTATION_DRIVER=google and VPN_REQUIRE_SIGNATURE=true'
                );
            }
        }
    }
}
