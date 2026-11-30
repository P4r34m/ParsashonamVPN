<?php

namespace App\Services\Panel;

use Carbon\CarbonInterface;

/**
 * قرارداد کار با پنل VPN (پاسارگارد، و در آینده مرزبان/مرزنشین).
 *
 * تمام واحدها صریح‌اند: حجم بر حسب «بایت» و زمان بر حسب «ثانیه»، تا در مرز
 * درایور هیچ ابهامی نماند. پیاده‌سازی موظف است تفاوت‌های پنل‌ها (unix timestamp
 * در برابر ISO، group_ids در برابر inbounds) را همین‌جا جذب کند.
 */
interface PanelDriver
{
    /**
     * کاربر تازه با سقف حجم و تاریخ انقضا می‌سازد.
     *
     * @param  int|null  $dataLimitBytes  null یا 0 یعنی نامحدود
     * @param  int[]     $groupIds        گروه‌هایی که دسترسی را تعیین می‌کنند
     * @param  int|null  $onHoldSeconds   اگر داده شود کاربر on_hold ساخته می‌شود و
     *                                    شمارش مدت از «اولین اتصال» شروع می‌شود
     */
    public function createUser(
        string $username,
        ?int $dataLimitBytes,
        ?CarbonInterface $expiresAt,
        array $groupIds = [],
        ?int $onHoldSeconds = null,
    ): PanelUser;

    /** null یعنی چنین کاربری روی پنل نیست. */
    public function getUser(string $username): ?PanelUser;

    /**
     * ویرایش مطلقِ کاربر. فقط پارامترهای غیر null فرستاده می‌شوند.
     *
     * @param  int|null  $dataLimitBytes  صفر یعنی نامحدود
     * @param  string|null  $status  active | disabled | on_hold
     */
    public function updateUser(
        string $username,
        ?CarbonInterface $expiresAt = null,
        ?int $dataLimitBytes = null,
        ?string $status = null,
        bool $clearExpire = false,
        ?array $groupIds = null,
    ): PanelUser;

    /**
     * افزودن (یا کم کردن، با مقدار منفی) حجم به‌صورت اتمیک.
     * مسیر «تبلیغ ببین، حجم بگیر» باید از همین عبور کند تا race نداشته باشیم.
     */
    public function addQuotaBytes(int $panelUserId, int $deltaBytes): void;

    /** افزودن (یا کم کردن) زمان انقضا بر حسب ثانیه، به‌صورت اتمیک. */
    public function addSeconds(int $panelUserId, int $deltaSeconds): void;

    /**
     * باطل‌کردن لینک ساب و بازتولید UUIDها.
     * پس از این، کانفیگ‌های قبلی — حتی آن‌هایی که کاربر پخش کرده — می‌میرند،
     * بنابراین اپ موظف است بلافاصله کانفیگ‌ها را دوباره بگیرد.
     */
    public function revokeSub(string $username): PanelUser;

    /** صفر کردن مصرف دوره‌ی جاری (بدون دست زدن به سقف). */
    public function resetUsage(string $username): void;

    /**
     * محتوای اشتراک کاربر را سمت سرور می‌گیرد.
     * عمداً با شناسه‌ی عددی کار می‌کند و لینک ساب هرگز به کلاینت داده نمی‌شود.
     *
     * @return string[] فهرست URIهای کانفیگ (vless://…، vmess://…)
     */
    public function fetchConfigs(int $panelUserId): array;

    /**
     * گروه‌های موجود روی پنل، برای انتخاب در پنل ادمین.
     *
     * @return array<int,string> نگاشت id => نام
     */
    public function listGroups(): array;

    /** تست سلامت اتصال و اعتبار کلید؛ پیام قابل نمایش به ادمین برمی‌گرداند. */
    public function testConnection(): string;
}
