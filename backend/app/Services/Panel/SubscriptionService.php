<?php

namespace App\Services\Panel;

use App\Exceptions\ApiException;
use App\Models\AppSetting;
use App\Models\Device;
use App\Support\VpnUriParser;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * اشتراکِ هر دستگاه روی پنل VPN.
 *
 * هر دستگاهِ ثبت‌نام‌شده دقیقاً یک کاربر روی پنل دارد. حقیقتِ سهمیه روی پنل است
 * (پنل ترافیک هر UUID را می‌شمارد و خودش قطع می‌کند)؛ این کلاس فقط آن کاربر را
 * می‌سازد، تمدید می‌کند، کانفیگ‌هایش را سمت سرور می‌گیرد و به اپ تحویل می‌دهد.
 * لینک ساب هرگز به کلاینت داده نمی‌شود.
 *
 * کاربر «تنبل» ساخته می‌شود: در اولین درخواست کانفیگ، نه هنگام ثبت‌نام، تا
 * ثبت‌نامِ دستگاه به بالا بودنِ پنل وابسته نباشد.
 */
class SubscriptionService
{
    /** کانفیگ‌ها تا این مدت کش می‌شوند؛ چرخش لینک با تغییرِ sub_version باطلشان می‌کند. */
    private const CONFIG_TTL = 300;

    /** وضعیت سهمیه داغ است (اپ مرتب می‌پرسد) ولی نباید زیاد کهنه شود. */
    private const QUOTA_TTL = 30;

    /** آخرین فهرستِ سالم، برای وقتی که پنل قطع است. */
    private const LAST_GOOD_DAYS = 7;

    /**
     * عمرِ قفل‌ها باید از بدترین حالتِ کارِ داخلشان بیشتر باشد: تمدید تا ۵ تماسِ
     * پیاپی با پنل است (هر GET تا ~۲۰ ثانیه با retry). اگر قفل وسط کار منقضی شود،
     * درخواستِ دوم هم تمدید می‌کرد (دو برابر حجم، دو بار revoke).
     */
    private const LOCK_TTL = 120;

    private const LOCK_WAIT = 10;

    public function __construct(private readonly PanelDriver $panel)
    {
    }

    public static function enabled(): bool
    {
        return AppSetting::current()->panelConfigured();
    }

    /**
     * نام کاربری پایدار روی پنل. پاسارگارد فقط [A-Za-z0-9_] با طول ۳ تا ۳۲ می‌پذیرد.
     *
     * هش از *کلِ* شناسه، نه پیشوندش: شناسه‌ها UUIDv7 هستند که ۴۸ بیتِ اولشان مُهر
     * زمانِ میلی‌ثانیه است و ۱۲ بیتِ بعدی هم شمارنده‌ی یکنوا در همان میلی‌ثانیه، نه
     * تصادفی. برداشتنِ پیشوند یعنی دستگاه‌هایی که هم‌زمان ثبت‌نام می‌کنند یک کاربرِ
     * پنل مشترک می‌گرفتند (سهمیه، کانفیگ و حجمِ تبلیغ مشترک). ۲۰ رقم هگز = ۸۰ بیت یکنواخت.
     */
    public static function usernameFor(Device $device): string
    {
        return 'fv_' . substr(hash('sha256', (string) $device->id), 0, 20);
    }

    // ------------------------------------------------------------ کاربر

    /**
     * کاربرِ پنلِ دستگاه، با کش کوتاه‌مدت. اگر نبود ساخته و اگر دوره‌اش تمام شده بود تمدید می‌شود.
     */
    public function user(Device $device, bool $fresh = false): PanelUser
    {
        if (! $fresh) {
            $cached = PanelUser::fromCacheArray(Cache::get($this->quotaKey($device)));
            // کاربری که باید تمدید شود را از کش برنگردان: تمدید باید همین حالا انجام
            // شود، وگرنه تا ۳۰ ثانیه کانفیگ‌هایی تحویل می‌دادیم که روی پنل مرده‌اند.
            $needsRenew = $cached !== null
                && $cached->needsRenewal()
                && AppSetting::current()->panel_renew_on_open;
            if ($cached !== null && ! $needsRenew) {
                return $cached;
            }
        }

        return $this->ensure($device);
    }

    /**
     * قفل per-device لازم است: دو درخواستِ هم‌زمانِ یک دستگاهِ تازه هر دو کاربر
     * می‌ساختند، و دو تمدیدِ هم‌زمان دو بار حجم می‌دادند.
     */
    public function ensure(Device $device): PanelUser
    {
        return Cache::lock('panel:ensure:' . $device->id, self::LOCK_TTL)->block(self::LOCK_WAIT, function () use ($device) {
            $device->refresh();
            if ($device->status !== 'active') {
                // ردیفِ superseded/revoked: لینک‌کردنش usernameِ جانشین را می‌دزدید (unique)
                // یا کاربرِ پنلِ یتیم با سهمیه‌ی کامل می‌ساخت
                throw new ApiException('device_disabled', "device status={$device->status}");
            }
            $settings = AppSetting::current();
            $username = $device->panel_username ?: self::usernameFor($device);
            $prevId = $device->panel_user_id;

            $user = $this->panel->getUser($username);
            if ($user === null) {
                // یا دستگاه تازه است، یا ادمین کاربر را از پنل پاک کرده؛ هر دو یعنی ساختن
                $user = $this->create($device, $username, $settings);
            } elseif ($prevId !== $user->id || $device->panel_username !== $username) {
                $this->link($device, $user);
            }

            if ($settings->panel_sync_groups && $user->groupIds !== null) {
                $desired = array_map('intval', $settings->panel_group_ids ?? []);
                $actual = $user->groupIds;
                sort($desired);
                sort($actual);
                if ($desired !== [] && $desired !== $actual) {
                    // Invalidate old links even if the PUT succeeds but its response is lost.
                    $this->rotated($device);
                    $user = $this->panel->updateUser($username, groupIds: $desired);
                }
            }

            // کاربرِ پنل عوض شد (ادمین پاکش کرد و دوباره ساخته شد) = UUIDهای تازه.
            // بدون این، کش v{n} و last_good تا مدت‌ها کانفیگ‌های مرده را تحویل می‌دادند
            // و /quota هم هیچ سیگنالی به اپ نمی‌داد.
            if ($prevId !== null && $prevId !== $user->id) {
                $this->rotated($device);
            }

            // تمدیدی که revoke شد و PUTش نشست ولی جوابش نرسید: همین حالا اعلامش کن
            if (! $user->needsRenewal() && Cache::pull($this->rotationKey($device))) {
                $this->rotated($device);
            }

            // وضعیت *پیش از* تمدید ثبت می‌شود: اگر تمدید بشکند، هنگامِ قطعی باید بدانیم
            // این کاربر فعال نبوده، وگرنه ConfigCatalog سرورِ دستیِ بی‌سهمیه به او می‌داد.
            // دوره‌ی تمام‌شده «expired» است حتی اگر پنل هنوز «limited» بگوید.
            $device->forceFill(['panel_status' => $user->needsRenewal() ? 'expired' : $user->status])->saveQuietly();

            if ($user->needsRenewal() && $settings->panel_renew_on_open) {
                $user = $this->renew($device, $user, $settings);
            }

            $device->forceFill(['panel_synced_at' => now(), 'panel_status' => $user->status])->saveQuietly();
            Cache::put($this->quotaKey($device), $user->toCacheArray(), self::QUOTA_TTL);

            return $user;
        });
    }

    private function create(Device $device, string $username, AppSetting $s): PanelUser
    {
        $days = (int) $s->panel_default_period_days;
        $seconds = $days > 0 ? $days * 86400 : null;
        // on_hold فقط وقتی معنا دارد که مدتی وجود داشته باشد
        $onHold = $s->panel_start_on_first_use && $seconds !== null;
        $quota = (int) $s->panel_default_quota_bytes;

        $user = $this->panel->createUser(
            username: $username,
            dataLimitBytes: $quota > 0 ? $quota : null,
            expiresAt: (! $onHold && $seconds !== null) ? now()->addSeconds($seconds) : null,
            groupIds: array_map('intval', (array) ($s->panel_group_ids ?? [])),
            onHoldSeconds: $onHold ? $seconds : null,
        );

        $this->link($device, $user);
        Log::info('panel.user_created', ['device' => $this->short($device), 'panel_user' => $user->id]);

        return $user;
    }

    /**
     * تمدید دوره. ترتیب حیاتی است:
     *  ۱) چرخشِ لینک (revoke_sub) + بالا بردنِ sub_version: کانفیگ‌های پخش‌شده پیش از
     *     شروعِ دوره‌ی تازه می‌میرند و اپ خبردار می‌شود.
     *  ۲) صفر کردنِ مصرف (در حالت reset).
     *  ۳) در آخر یک PUT با مقادیرِ *مطلق* (انقضا از «اکنون»، سقف، status=active).
     *
     * نوشتنی که «expired» را پاک می‌کند باید آخرین باشد: اگر هر قدمِ قبلی بشکند،
     * کاربر همچنان منقضی است و بازکردنِ بعدیِ اپ کل تمدید را از نو می‌رود؛ و همه‌ی
     * قدم‌ها دوباره‌اجراپذیرند. قبلاً PUT اول بود و اگر reset بعدش می‌شکست، کاربر
     * «active» با مصرفِ پر می‌ماند و دیگر هرگز تمدید نمی‌شد.
     */
    public function renew(Device $device, PanelUser $user, ?AppSetting $s = null): PanelUser
    {
        $s ??= AppSetting::current();
        $days = (int) $s->panel_default_period_days;
        $quota = (int) $s->panel_default_quota_bytes;

        if ($s->panel_rotate_on_renew) {
            $user = $this->panel->revokeSub($user->username);
            // UUIDها همین حالا عوض شدند. علامتِ ماندگار: اگر PUTِ آخر روی پنل بنشیند ولی
            // جوابش گم شود (تایم‌اوت/۵۰۲)، ensure() بعدی کاربرِ فعال می‌بیند و تمدید را
            // تکرار نمی‌کند؛ بدون این علامت، این چرخش هرگز به اپ اعلام نمی‌شد.
            Cache::put($this->rotationKey($device), 1, now()->addDays(30));
        }

        if ($s->panel_reset_usage_on_renew) {
            // دوره‌ی تازه = طرحِ تازه: مصرف صفر و سقف برابر با پیش‌فرضِ فعلی
            $this->panel->resetUsage($user->username);
            $limit = $quota > 0 ? $quota : 0;
        } else {
            // مصرف حفظ می‌شود و حجمِ دوره روی سقفِ فعلی می‌نشیند — مطلق و در همان PUT،
            // نه دلتای جدا: تکرارِ تمدید بعد از شکستِ نیمه‌کاره دو بار حجم نمی‌دهد.
            $limit = $quota > 0 && ! $user->isUnlimited() ? (int) $user->dataLimit + $quota : null;
        }

        $this->panel->updateUser(
            $user->username,
            // دوره‌ی صفر = بی‌انقضا؛ کاربرِ از قبل منقضی هم باید زنده شود
            expiresAt: $days > 0 ? now()->addDays($days) : null,
            dataLimitBytes: $limit,
            status: 'active',
            clearExpire: $days <= 0,
        );

        // نسخه فقط بعد از تمدیدِ *موفق* بالا می‌رود. اگر reset/PUT بشکند و این قبلاً
        // اجرا شده بود، هر درخواست یک bump و یک revoke تازه می‌ساخت (اپ هر ۶۰ ثانیه قطع
        // و وصل می‌شد) و last_good پاک‌شده کاربرِ بی‌حجم را به سرورهای دستی می‌رساند.
        // revoke دوباره در تلاشِ بعدی بی‌ضرر است.
        if ($s->panel_rotate_on_renew) {
            $this->rotated($device);
            Cache::forget($this->rotationKey($device));
        }

        $user = $this->panel->getUser($user->username) ?? $user;
        Log::info('panel.user_renewed', [
            'device'  => $this->short($device),
            'rotated' => (bool) $s->panel_rotate_on_renew,
            'days'    => $days,
        ]);

        return $user;
    }

    // --------------------------------------------------------- کانفیگ‌ها

    /**
     * کانفیگ‌های دستگاه به همان شکلی که اپ از سرورهای دستی می‌گیرد.
     *
     * کاربرِ بی‌حجم/غیرفعال خطای صریح می‌گیرد، نه فهرست خالی: فهرست خالی باعث می‌شد
     * ConfigCatalog سرورهای دستیِ بی‌سهمیه را به او بدهد — یعنی اینترنتِ نامحدود
     * برای کسی که حجمش تمام شده.
     *
     * @return list<array{name:string,country:?string,protocol:string,premium:bool,config:string}>
     */
    public function configsFor(Device $device): array
    {
        return $this->configsWithVersion($device)[0];
    }

    /**
     * همان configsFor، به‌همراه sub_versionی که فهرست *واقعاً* زیرش ساخته شده.
     * پاسخ باید با همین مُهر بخورد نه با خواندنِ دوباره‌ی دیتابیس بعد از ساخت: یک
     * تمدیدِ هم‌زمان (از /quota) می‌توانست فهرستِ UUIDهای مرده را با نسخه‌ی تازه
     * مُهر بزند و اپ دیگر هرگز سیگنالِ دریافتِ دوباره نمی‌گرفت.
     *
     * @return array{0: list<array<string,mixed>>, 1: int}
     */
    public function configsWithVersion(Device $device, bool $fresh = false): array
    {
        $user = $this->user($device, $fresh);
        if (! $user->isActive()) {
            throw new ApiException(
                $user->isLimited() ? 'quota_exhausted' : 'subscription_inactive',
                "panel user status={$user->status}",
                ['status' => $user->status],
            );
        }

        // sub_version بعد از user() خوانده می‌شود، چون ممکن است همان‌جا تمدید و عوض شده باشد
        $version = (int) $device->fresh()->panel_sub_version;
        $key = "panel:configs:{$device->id}:v{$version}";

        $cached = $fresh ? null : Cache::get($key);
        if (is_array($cached) && $cached !== []) {
            return [$cached, $version];
        }

        $entries = array_values(array_filter(array_map(
            fn (string $uri) => $this->toEntry($uri),
            $this->panel->fetchConfigs($user->id),
        )));

        // فهرست خالی کش نمی‌شود: کاربری که همین حالا فعال شد نباید ۵ دقیقه منتظر بماند
        if ($entries !== []) {
            Cache::put($key, $entries, self::CONFIG_TTL);
            // همراه با نسخه، تا بعد از چرخش هرگز UUIDهای مرده زیر نسخه‌ی تازه نرود
            Cache::put($this->lastGoodKey($device), ['v' => $version, 'entries' => $entries], now()->addDays(self::LAST_GOOD_DAYS));
        }

        return [$entries, $version];
    }

    /** آخرین فهرستِ سالم، فقط اگر مالِ همین نسخه‌ی اشتراک باشد. */
    public function lastGoodConfigs(Device $device): array
    {
        return $this->lastGoodWithVersion($device)[0];
    }

    /** @return array{0: list<array<string,mixed>>, 1: int} */
    public function lastGoodWithVersion(Device $device): array
    {
        $c = Cache::get($this->lastGoodKey($device));
        $current = (int) ($device->fresh()?->panel_sub_version ?? -1);

        return is_array($c) && ($c['v'] ?? -2) === $current
            ? [(array) ($c['entries'] ?? []), $current]
            : [[], $current];
    }

    /** @return array{name:string,country:?string,protocol:string,premium:bool,config:string}|null */
    private function toEntry(string $uri): ?array
    {
        $parsed = VpnUriParser::parse($uri);
        if ($parsed === null) {
            return null; // پروتکلی که اپ نمی‌شناسد (مثلاً wireguard)
        }

        // Subscription notices may be encoded as proxies pointing back to the phone.
        $host = strtolower(trim((string) $parsed['host'], '[]'));
        $ip = @inet_pton($host);
        if (in_array($host, ['localhost', '0.0.0.0', '::', '::1'], true)
            || ($ip !== false && strlen($ip) === 4 && ord($ip[0]) === 127)) {
            return null;
        }

        $name = $parsed['remark'] ?? $parsed['host'] ?? 'Server';
        [$country, $name] = self::splitFlag($name);

        return [
            'name'     => $name,
            'country'  => $country,
            'protocol' => $parsed['protocol'],
            'premium'  => false,
            'config'   => $uri,
        ];
    }

    /**
     * «🇩🇪 Germany» ← [«DE», «Germany»]. پرچم دو حرفِ Regional Indicator است.
     * پرچم از نام حذف می‌شود چون اپ آن را جدا از روی کد کشور می‌کشد و وگرنه دو بار
     * دیده می‌شد.
     *
     * @return array{0:?string,1:string}
     */
    public static function splitFlag(string $name): array
    {
        if (! preg_match('/([\x{1F1E6}-\x{1F1FF}])([\x{1F1E6}-\x{1F1FF}])/u', $name, $m)) {
            return [null, $name];
        }

        $code = chr(mb_ord($m[1]) - 0x1F1E6 + 65) . chr(mb_ord($m[2]) - 0x1F1E6 + 65);
        $clean = trim(preg_replace('/[\x{1F1E6}-\x{1F1FF}]{2}/u', '', $name, 1) ?? $name);

        return [$code, $clean !== '' ? $clean : $name];
    }

    // ------------------------------------------------------ پاداش تبلیغ

    public function adsLeftToday(Device $device): ?int
    {
        $cap = (int) AppSetting::current()->ad_daily_cap;
        if ($cap <= 0) {
            return null; // بی‌سقف
        }

        $watched = $device->ads_day?->isToday() ? (int) $device->ads_watched_today : 0;

        return max(0, $cap - $watched);
    }

    /**
     * حجمِ یک تبلیغ را اضافه می‌کند. فقط پس از تأییدِ امضاشده‌ی گوگل (SSV) صدا زده
     * شود، نه با ادعای خودِ اپ — وگرنه یک APK پچ‌شده حجمِ نامحدود می‌ساخت.
     *
     * @return int بایتِ اضافه‌شده؛ صفر اگر سقف روزانه پر است
     *
     * @throws PanelException شکستِ قطعی (چیزی اعمال نشد) — تکرارِ گوگل بی‌خطر است
     * @throws AdCreditUncertain شاید اعمال شده باشد و تأیید نشد — نباید تکرار شود
     */
    public function creditAd(Device $device): int
    {
        $s = AppSetting::current();
        $bytes = (int) $s->ad_reward_bytes;
        if ($bytes <= 0) {
            return 0;
        }

        return Cache::lock('panel:ad:' . $device->id, self::LOCK_TTL)->block(self::LOCK_WAIT, function () use ($device, $bytes, $s) {
            // سقف روزانه با یک UPDATE شرطیِ اتمیک رزرو می‌شود، *پیش از* تماس با پنل؛
            // حتی اگر قفل از دست برود دو کال‌بکِ هم‌زمان از سقف رد نمی‌شوند.
            if (! $this->reserveAdSlot($device, (int) $s->ad_daily_cap)) {
                return 0;
            }

            try {
                $user = $this->user($device, fresh: true);
            } catch (\Throwable $e) {
                $this->releaseAdSlot($device); // هیچ چیزی به پنل نرفت
                throw $e;
            }

            $before = $user->dataLimit;
            try {
                // اتمیک روی پنل؛ دو تبلیغِ هم‌زمان همدیگر را بازنویسی نمی‌کنند
                $this->panel->addQuotaBytes($user->id, $bytes);
            } catch (PanelException $e) {
                if (! $e->maybeApplied) {
                    $this->releaseAdSlot($device);
                    throw $e;
                }
                // تایم‌اوت/۵xx *بعد از* ارسال: شاید پنل اعمال کرده باشد. تکرارِ کورکورانه
                // یعنی دو برابر حجم؛ پس اول می‌خوانیم.
                if (! $this->creditLanded($user, $before, $bytes)) {
                    $this->releaseAdSlot($device);
                    throw $e;
                }
            }

            // کاربری که حجمش تمام شده بود با حجمِ تازه باید دوباره وصل شود
            if ($user->isLimited()) {
                rescue(fn () => $this->panel->updateUser($user->username, status: 'active'), report: false);
            }

            Cache::forget($this->quotaKey($device));
            Log::info('panel.ad_credited', ['device' => $this->short($device), 'bytes' => $bytes]);

            return $bytes;
        });
    }

    /**
     * آیا دلتا واقعاً روی پنل نشست؟ اگر حتی خواندن هم ممکن نشد نتیجه نامعلوم است:
     * AdCreditUncertain، تا کنترلر نه پاداش را دوباره بدهد نه بی‌صدا گمش کند.
     */
    private function creditLanded(PanelUser $user, ?int $before, int $bytes): bool
    {
        try {
            $now = $this->panel->getUser($user->username);
        } catch (\Throwable $e) {
            throw new AdCreditUncertain('ad credit outcome unknown: ' . $e->getMessage(), previous: $e);
        }

        return $now !== null && (int) $now->dataLimit >= (int) $before + $bytes;
    }

    private function reserveAdSlot(Device $device, int $cap): bool
    {
        $today = now()->toDateString(); // تولیدِ سرور؛ ورودی کاربر نیست
        $q = Device::query()->whereKey($device->id);
        if ($cap > 0) {
            $q->whereRaw('(ads_day IS NULL OR date(ads_day) <> ? OR ads_watched_today < ?)', [$today, $cap]);
        }

        // ترتیب مهم است: MySQL مقادیرِ SET را از چپ به راست و با مقدارِ تازه حساب می‌کند
        return $q->update([
            'ads_watched_today' => DB::raw("CASE WHEN date(ads_day) = '{$today}' THEN ads_watched_today + 1 ELSE 1 END"),
            'ads_day'           => $today,
        ]) === 1;
    }

    private function releaseAdSlot(Device $device): void
    {
        Device::query()->whereKey($device->id)->where('ads_watched_today', '>', 0)->decrement('ads_watched_today');
    }

    // ------------------------------------------------------------ داخلی

    private function link(Device $device, PanelUser $user): void
    {
        $device->forceFill([
            'panel_user_id'  => $user->id,
            'panel_username' => $user->username,
        ])->saveQuietly();
    }

    /**
     * UUIDها عوض شدند: نسخه بالا می‌رود (کش v{n} باطل و اپ از طریق /quota خبردار
     * می‌شود) و last_good پاک می‌شود. افزایش اتمیک در دیتابیس، تا دو چرخشِ هم‌زمان
     * در یک عدد ادغام نشوند.
     */
    private function rotated(Device $device): void
    {
        $device->incrementQuietly('panel_sub_version');
        Cache::forget($this->lastGoodKey($device));
    }

    private function quotaKey(Device $device): string
    {
        return "panel:user:{$device->id}";
    }

    private function lastGoodKey(Device $device): string
    {
        return "panel:configs:last_good:{$device->id}";
    }

    private function rotationKey(Device $device): string
    {
        return "panel:rotation_pending:{$device->id}";
    }

    /**
     * ثبت‌نامِ دوباره‌ی همان گوشی با کلیدِ تازه: آخرین فهرستِ سالم هم منتقل شود تا
     * هنگامِ قطعیِ پنل کاربرِ فعال کور نشود (کلیدِ کش به شناسه‌ی دستگاه بسته است).
     */
    public static function carryLastGood(Device $from, Device $to): void
    {
        $c = Cache::get("panel:configs:last_good:{$from->id}");
        if (is_array($c)) {
            Cache::put("panel:configs:last_good:{$to->id}", $c, now()->addDays(self::LAST_GOOD_DAYS));
        }
    }

    /** شناسه‌ی کوتاه برای لاگ؛ کل شناسه‌ی دستگاه لازم نیست در لاگ پخش شود. */
    private function short(Device $device): string
    {
        return substr((string) $device->id, 0, 8);
    }
}
