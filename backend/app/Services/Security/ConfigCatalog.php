<?php

namespace App\Services\Security;

use App\Exceptions\ApiException;
use App\Models\AppSetting;
use App\Models\Device;
use App\Models\Server;
use App\Services\Panel\SubscriptionService;
use Illuminate\Support\Facades\Log;

/** انتخاب کانفیگ‌های تحویلی به هر دستگاه (لایه L5: زیرمجموعه‌ی محدودکننده‌ی آسیب). */
class ConfigCatalog
{
    public function __construct(private readonly SubscriptionService $subscriptions)
    {
    }

    /**
     * منبع کانفیگ به ترتیب اولویت:
     *  ۱) پنل VPN — کانفیگ‌های اختصاصیِ همین دستگاه (اگر پنل روشن و دستگاه ثبت‌شده است)
     *  ۲) آخرین فهرستِ سالمِ پنل — وقتی پنل موقتاً در دسترس نیست
     *  ۳) سرورهای دستیِ بخش «سرورها» — آخرین پناه، تا اپ هرگز کور نشود
     *
     * @return list<array{name:string,country:?string,protocol:string,premium:bool,config:string}>
     */
    public function forDevice(?Device $device, int $rotationId): array
    {
        return $this->resolve($device, $rotationId)['configs'];
    }

    /**
     * فهرست به‌همراه منبع و نسخه‌ای که واقعاً زیرش ساخته شده.
     *
     * source: panel | last_good | manual. اپ فهرستِ «manual» را موقتی می‌داند و به
     * محضِ اینکه /quota بگوید پنل برگشته، دوباره می‌گیرد؛ نسخه برای آن تغییری نمی‌کند.
     *
     * @return array{configs: list<array<string,mixed>>, source: string, sub_version: int}
     */
    public function resolve(?Device $device, int $rotationId, bool $fresh = false): array
    {
        if ($device !== null && SubscriptionService::enabled()) {
            $s = AppSetting::current();
            $withPublic = (bool) $s->public_servers_with_panel;
            // کاربرِ بی‌حجم/غیرفعال فقط وقتی عمومی‌ها را می‌گیرد که ادمین صریحاً خواسته باشد
            $publicWhenBlocked = $withPublic && (bool) $s->public_servers_when_exhausted;

            try {
                [$configs, $version] = $this->subscriptions->configsWithVersion($device, $fresh);
                if ($configs !== []) {
                    return $this->plusPublic(
                        ['configs' => self::tag($configs, false), 'source' => 'panel', 'sub_version' => $version],
                        $withPublic, $device, $rotationId,
                    );
                }
                Log::warning('panel.no_configs', ['device' => substr((string) $device->id, 0, 8)]);
                // کاربر فعال است ولی پنل لینکی نداد (مثلاً هاستی تعریف نشده): آخرین سالم
                [$cached, $v] = $this->subscriptions->lastGoodWithVersion($device);
                if ($cached !== []) {
                    return $this->plusPublic(
                        ['configs' => self::tag($cached, false), 'source' => 'last_good', 'sub_version' => $v],
                        $withPublic, $device, $rotationId,
                    );
                }
            } catch (ApiException $e) {
                // حجم تمام/اشتراک غیرفعال: تصمیمِ پنل است، نه خرابی. سرورهای دستی فقط
                // اگر ادمین «عمومی‌ها برای بی‌حجم‌ها هم بمانند» را روشن کرده باشد.
                if ($publicWhenBlocked && self::blocksPersonal($e->errorCode)) {
                    return $this->publicOnly($device, $rotationId, $e->errorCode);
                }
                throw $e;
            } catch (\Throwable $e) {
                // عمداً گسترده: قطعی پنل، قفلِ مشغول یا پاسخ خراب نباید کاربر را با ۵۰۰
                // بی‌کانفیگ بگذارد. خطا اما پنهان نمی‌شود و ثبت می‌شود.
                Log::error('panel.configs_failed', [
                    'device' => substr((string) $device->id, 0, 8),
                    'error'  => $e::class . ': ' . $e->getMessage(),
                ]);

                [$cached, $v] = $this->subscriptions->lastGoodWithVersion($device);
                if ($cached !== []) {
                    return $this->plusPublic(
                        ['configs' => self::tag($cached, false), 'source' => 'last_good', 'sub_version' => $v],
                        $withPublic, $device, $rotationId,
                    );
                }
                // هنگامِ قطعی نمی‌دانیم حجمش چقدر است؛ ولی اگر آخرین وضعیتِ دانسته‌اش
                // «بی‌حجم/غیرفعال» بود، سرورهای دستیِ بی‌سهمیه یعنی اینترنتِ مجانی برای او
                try {
                    $this->refuseIfLastKnownInactive($device, $e);
                } catch (ApiException $refused) {
                    if ($publicWhenBlocked && self::blocksPersonal($refused->errorCode)) {
                        return $this->publicOnly($device, $rotationId, $refused->errorCode);
                    }
                    throw $refused;
                }
            }
        }

        $manual = $this->manualServers($device, $rotationId);

        // هیچ منبعی چیزی نداد = قطعی کامل سرویس برای این دستگاه، نه «لیست خالی».
        // ۵۰۳ باعث می‌شود اپ آخرین لیستِ کش‌شده‌اش را نگه دارد (و بنر هشدار بدهد)
        // و ادمین هم خبردار شود؛ ۲۰۰ خالی لیستِ سالمِ کش اپ را پاک می‌کرد.
        if ($manual === []) {
            throw new ApiException('no_servers', 'no deliverable configs (panel empty/off and no usable manual server)');
        }

        return [
            'configs'     => self::tag($manual, true),
            'source'      => 'manual',
            'sub_version' => (int) ($device?->fresh()?->panel_sub_version ?? 0),
        ];
    }

    private static function blocksPersonal(string $code): bool
    {
        return $code === 'quota_exhausted' || $code === 'subscription_inactive';
    }

    /** هر ورودی می‌داند عمومی است یا شخصی؛ اپ برچسب می‌زند و گیتِ حجم را با آن می‌سنجد. */
    private static function tag(array $entries, bool $public): array
    {
        return array_map(fn (array $e) => $e + ['public' => $public], $entries);
    }

    private function plusPublic(array $resolved, bool $withPublic, Device $device, int $rotationId): array
    {
        if ($withPublic) {
            $resolved['configs'] = array_merge($resolved['configs'], self::tag($this->manualServers($device, $rotationId), true));
        }

        return $resolved;
    }

    /**
     * کانفیگِ شخصی بسته است (بی‌حجم/غیرفعال) و ادمین خواسته عمومی‌ها بمانند.
     * «personal» به اپ می‌گوید چرا فقط عمومی‌ها آمده‌اند.
     */
    private function publicOnly(Device $device, int $rotationId, string $personal): array
    {
        $manual = $this->manualServers($device, $rotationId);
        if ($manual === []) {
            throw new ApiException($personal, 'personal config blocked and no public server');
        }

        return [
            'configs'     => self::tag($manual, true),
            'source'      => 'public',
            'sub_version' => (int) ($device->fresh()?->panel_sub_version ?? 0),
            'personal'    => $personal,
        ];
    }

    private function refuseIfLastKnownInactive(Device $device, \Throwable $cause): void
    {
        $status = (string) $device->fresh()?->panel_status;
        $code = match ($status) {
            'limited'  => 'quota_exhausted',
            'disabled' => 'subscription_inactive',
            // منقضی و تمدید روشن: فقط پنل نمی‌تواند الان تمدید کند → گذرا
            'expired'  => AppSetting::current()->panel_renew_on_open ? 'panel_unavailable' : 'subscription_inactive',
            default    => null,
        };
        if ($code !== null) {
            throw new ApiException($code, "panel down; last known status={$status}", ['status' => $status], previous: $cause);
        }
    }

    /**
     * سرورهای دستی. اگر subset_size=0 یا کمتر از تعداد کل باشد، همه‌ی سرورهای فعال
     * برگردانده می‌شوند؛ در غیر این صورت زیرمجموعه‌ای قطعی و پایدار (به ازای
     * device+rotation) انتخاب می‌شود.
     */
    private function manualServers(?Device $device, int $rotationId): array
    {
        $out = [];
        foreach (Server::active()->get() as $s) {
            try {
                // کست encrypted اینجا رمزگشایی می‌کند و اگر APP_KEY عوض شده باشد
                // می‌ترکد؛ یک ردیف خراب نباید کل پاسخ را بکشد.
                $config = (string) $s->config;
            } catch (\Throwable $e) {
                Log::critical('server.config_undecryptable', ['server' => $s->id, 'error' => $e::class]);

                continue;
            }
            if ($config === '') {
                continue;
            }
            // «🇩🇪 Germany» ← پرچم جدا می‌شود، مثل کانفیگ‌های پنل؛ اپ پرچم را خودش از
            // روی کد کشور می‌کشد و وگرنه دو بار دیده می‌شد.
            [$flagCountry, $name] = SubscriptionService::splitFlag((string) $s->name);
            $out[$s->id] = [
                'name'     => $name,
                'country'  => $s->country_code ?: $flagCountry,
                'protocol' => $s->protocol,
                'premium'  => (bool) $s->is_premium,
                'config'   => $config,
            ];
        }

        // زیرمجموعه *بعد* از کنار گذاشتنِ ردیف‌های خراب: وگرنه دستگاهی که زیرمجموعه‌اش
        // فقط ردیفِ خراب داشت «بی‌سرور» (۵۰۳) می‌گرفت در حالی که سرورِ سالم هست
        $subsetSize = (int) config('vpn.configs.subset_size', 0);
        if ($subsetSize > 0 && count($out) > $subsetSize) {
            $seed = hash('sha256', ($device?->id ?? 'anon') . ':' . $rotationId);
            uksort($out, fn ($a, $b) => strcmp(hash('sha256', $seed . ':' . $a), hash('sha256', $seed . ':' . $b)));
            $out = array_slice($out, 0, $subsetSize, true);
        }

        return array_values($out);
    }
}
