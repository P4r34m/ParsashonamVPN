<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AppSetting extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'config_rotation_id'   => 'integer',
            'force_update'         => 'boolean',
            'ads_enabled'          => 'boolean',
            'announcement_enabled' => 'boolean',
            'entry_banner_enabled' => 'boolean',
            'maintenance_mode'     => 'boolean',

            // --- اتصال به پنل ---
            'panel_enabled'   => 'boolean',
            // کلید API مثل کانفیگ سرورها رمزنگاری‌شده ذخیره می‌شود (لایه‌ی at-rest)
            'panel_api_key'   => 'encrypted',
            'panel_group_ids' => 'array',
            'panel_sync_groups' => 'boolean',

            // --- اشتراک پیش‌فرض ---
            'panel_default_quota_bytes' => 'integer',
            'panel_default_period_days' => 'integer',
            'panel_start_on_first_use'  => 'boolean',

            // --- تمدید ---
            'panel_renew_on_open'        => 'boolean',
            'panel_rotate_on_renew'      => 'boolean',
            'panel_reset_usage_on_renew' => 'boolean',

            // --- کانفیگ‌های عمومی کنار شخصی ---
            'public_servers_with_panel'     => 'boolean',
            'public_servers_when_exhausted' => 'boolean',

            // --- پاداش تبلیغ ---
            'ad_reward_bytes' => 'integer',
            'ad_daily_cap'    => 'integer',

            // --- اعلان تلگرام ---
            'telegram_enabled'        => 'boolean',
            // مثل panel_api_key رمزنگاری‌شده ذخیره می‌شود
            'telegram_bot_token'      => 'encrypted',
            'telegram_report_clients' => 'boolean',
            'telegram_last_ok_at'     => 'datetime',
            // {"chat": "-100…", "threads": {"server": 12, …}} — بات خودش می‌سازد
            'telegram_topics'         => 'array',
            'telegram_update_offset'  => 'integer',
        ];
    }

    /** آیا تنظیمات برای تماس با پنل کامل است؟ */
    public function panelConfigured(): bool
    {
        // بدون گروه، پاسارگارد ساخت هر کاربری را با ۴۲۲ رد می‌کند؛ «پیکربندی‌شده»
        // گفتنش یعنی به‌ازای هر درخواست چند تماسِ بی‌حاصل و خرابیِ بی‌صدا.
        return $this->panel_enabled
            && filled($this->panel_base_url)
            && filled($this->panel_api_key)
            && array_filter((array) $this->panel_group_ids) !== [];
    }

    /** تنها ردیف تنظیمات را برمی‌گرداند (در صورت نبود، می‌سازد). */
    public static function current(): self
    {
        return static::first() ?? static::create([]);
    }
}
