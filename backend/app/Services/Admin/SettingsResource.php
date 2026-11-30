<?php

namespace App\Services\Admin;

use App\Models\AppSetting;
use App\Services\Panel\PanelException;
use App\Services\Panel\PasarGuardDriver;
use App\Services\Telegram\TelegramFormatter;
use App\Services\Telegram\TelegramNotifier;
use App\Services\Telegram\TelegramSettings;
use App\Services\Telegram\TelegramTopics;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class SettingsResource
{
    private const UNITS = [
        'panel_default_quota_bytes' => 1073741824,
        'ad_reward_bytes' => 1048576,
    ];

    private const LEVELS = [
        'warning' => 'هشدار و بالاتر',
        'error' => 'خطا و بالاتر',
        'critical' => 'فقط بحرانی',
    ];

    private const STANDALONE_FIELDS = [
        'telegram_bot_token', 'telegram_admin_ids', 'telegram_chat_id', 'telegram_thread_id',
        'telegram_api_base', 'telegram_topics_view',
    ];

    private const GROUPS = [
        'اتصال به پنل VPN (پاسارگارد)' => [
            'panel_enabled' => ['استفاده از پنل', 'boolean'],
            'panel_base_url' => ['آدرس پنل', 'text'],
            'panel_api_key' => ['کلید API پنل', 'secret'],
            'panel_group_ids' => ['گروه‌های کاربر جدید', 'multiselect'],
            'panel_sync_groups' => ['اعمال گروه‌ها روی کاربران قبلی اپ', 'boolean'],
            'public_servers_with_panel' => ['نمایش کانفیگ‌های عمومی کنار کانفیگ شخصی', 'boolean'],
            'public_servers_when_exhausted' => ['دسترسی به سرورهای عمومی بعد از تمام شدن حجم', 'boolean'],
        ],
        'اشتراک پیش‌فرض کاربر جدید' => [
            'panel_default_quota_bytes' => ['حجم اولیه (گیگابایت)', 'decimal'],
            'panel_default_period_days' => ['مدت اشتراک (روز)', 'integer'],
            'panel_start_on_first_use' => ['شروع مدت از اولین اتصال', 'boolean'],
        ],
        'تمدید' => [
            'panel_renew_on_open' => ['تمدید خودکار هنگام ورود', 'boolean'],
            'panel_rotate_on_renew' => ['چرخش لینک پیش از تمدید', 'boolean'],
            'panel_reset_usage_on_renew' => ['صفر کردن مصرف در تمدید', 'boolean'],
        ],
        'پاداش تبلیغ جایزه‌دار' => [
            'ad_reward_bytes' => ['حجم هر تبلیغ (مگابایت)', 'decimal'],
            'ad_daily_cap' => ['سقف تبلیغ روزانه برای هر کاربر', 'integer'],
        ],
        'اعلان تلگرام به ادمین' => [
            'telegram_enabled' => ['ارسال هشدار', 'boolean'],
            'telegram_bot_token' => ['توکن بات', 'secret'],
            'telegram_admin_ids' => ['شناسه‌های عددی ادمین', 'text'],
            'telegram_chat_id' => ['شناسه چت', 'text'],
            'telegram_thread_id' => ['شناسهٔ تاپیک اعلان (ربات مشترک)', 'text'],
            'telegram_topics_view' => ['تاپیک‌های بات', 'readonly'],
            'telegram_min_level' => ['حداقل شدت', 'select'],
            'telegram_report_clients' => ['ارسال خطاهای اپ', 'boolean'],
            'telegram_api_base' => ['آدرس API تلگرام', 'text'],
            'telegram_status' => ['وضعیت آخرین ارسال', 'readonly'],
            'telegram_bot_status' => ['وضعیت دریافت دستورها', 'readonly'],
        ],
        'بروزرسانی اپ' => [
            'min_version' => ['حداقل نسخه مجاز', 'text'],
            'latest_version' => ['آخرین نسخه', 'text'],
            'force_update' => ['اجبار به نصب آخرین نسخه', 'boolean'],
            'update_url' => ['لینک مستقیم HTTPS فایل APK', 'text'],
        ],
        'تبلیغات (AdMob)' => [
            'ads_enabled' => ['تبلیغات فعال', 'boolean'],
            'admob_banner_id' => ['شناسه بنر', 'text'],
            'admob_interstitial_id' => ['شناسه میان‌صفحه‌ای', 'text'],
            'admob_rewarded_id' => ['شناسه جایزه‌دار', 'text'],
        ],
        'اطلاع‌رسانی و نگهداری' => [
            'announcement_enabled' => ['نمایش اطلاعیه', 'boolean'],
            'announcement' => ['متن اطلاعیه', 'text'],
            'announcement_image_url' => ['لینک HTTPS عکس اطلاعیه', 'text'],
            'maintenance_mode' => ['حالت نگهداری', 'boolean'],
            'maintenance_message' => ['پیام حالت نگهداری', 'text'],
        ],
        'بنر هنگام ورود' => [
            'entry_banner_enabled' => ['نمایش بنر هنگام ورود', 'boolean'],
            'entry_banner_text' => ['متن بنر هنگام ورود', 'text'],
            'entry_banner_image_url' => ['لینک HTTPS عکس بنر هنگام ورود', 'text'],
        ],
        'اطلاعات تنظیمات' => [
            'config_rotation_id' => ['شناسه چرخش کانفیگ', 'readonly'],
            'created_at' => ['زمان ساخت', 'readonly'],
            'updated_at' => ['آخرین ویرایش', 'readonly'],
        ],
    ];

    public static function fields(): array
    {
        $fields = [];
        $managed = TelegramSettings::load()->managed;
        foreach (self::GROUPS as $group => $entries) {
            foreach ($entries as $key => [$label, $type]) {
                if ($managed && in_array($key, self::STANDALONE_FIELDS, true)) {
                    continue;
                }
                if ($managed && $key === 'telegram_enabled') {
                    $fields[] = ['group' => $group, 'key' => 'telegram_managed_chat_id', 'label' => 'گروه مقصد در FreeV2RayBot', 'type' => 'readonly'];
                    $fields[] = ['group' => $group, 'key' => 'telegram_managed_thread_id', 'label' => 'تاپیک مقصد در FreeV2RayBot', 'type' => 'readonly'];
                }
                $field = compact('group', 'key', 'label', 'type');
                if ($type === 'secret') {
                    $field['write_only'] = true;
                }
                if (($type === 'text' && ! in_array($key, ['min_version', 'latest_version'], true))
                    || $key === 'panel_api_key') {
                    $field['nullable'] = true;
                }
                if (in_array($key, ['min_version', 'latest_version'], true)) {
                    $field['required'] = true;
                    $field['default'] = '1.0.0';
                }
                if ($key === 'telegram_min_level') {
                    $field['options'] = self::LEVELS;
                }
                $fields[] = $field;
            }
        }

        return $fields;
    }

    public static function values(AppSetting $model): array
    {
        $values = ['id' => $model->getKey()];
        foreach (self::fields() as $field) {
            if ($field['type'] === 'secret') {
                continue;
            }
            $key = $field['key'];
            $values[$key] = match ($key) {
                'telegram_managed_chat_id' => TelegramSettings::load()->managedChatId,
                'telegram_managed_thread_id' => TelegramSettings::load()->managedThreadId,
                'telegram_topics_view' => self::topics($model),
                'telegram_status' => $model->telegram_last_error
                    ? TelegramFormatter::redact($model->telegram_last_error)
                    : ($model->telegram_last_ok_at?->toIso8601String() ?? 'هنوز پیامی فرستاده نشده است.'),
                'telegram_bot_status' => self::pollStatus($model),
                'panel_default_quota_bytes', 'ad_reward_bytes' => $model->$key / self::UNITS[$key],
                default => $model->$key,
            };
        }

        return $values;
    }

    public static function attributes(Request $request, bool $creating, ?AppSetting $record = null): array
    {
        $rules = [];
        $labels = [];
        foreach (self::fields() as $field) {
            if ($field['type'] === 'readonly') {
                continue;
            }
            $key = $field['key'];
            $labels[$key] = $field['label'];
            $rules[$key] = match ($field['type']) {
                'boolean' => ['boolean'],
                'integer' => ['integer', 'min:0', 'max:4294967295'],
                'decimal' => ['numeric', 'min:0', 'max:'.intdiv(PHP_INT_MAX, self::UNITS[$key])],
                'select' => ['in:'.implode(',', array_keys(self::LEVELS))],
                'multiselect' => ['array', 'list'],
                default => ['nullable', 'string', 'max:255'],
            };
        }

        if (array_diff(array_keys($request->all()), array_keys($rules))) {
            throw ValidationException::withMessages(['fields' => 'فیلد ناشناخته یا فقط‌خواندنی است.']);
        }

        foreach (['min_version', 'latest_version'] as $version) {
            // A new row inherits the version defaults from its database schema.
            $rules[$version] = ['sometimes', 'required', 'string', 'max:255'];
        }

        $rules['panel_group_ids.*'] = ['integer', 'min:1', 'distinct'];
        $rules['panel_base_url'][] = 'url:http,https';
        $rules['telegram_api_base'][] = 'url:http,https';
        $rules['update_url'][] = 'url:https';
        $rules['telegram_chat_id'] = ['nullable', 'string', 'max:32', 'regex:/^-?\d{5,}$/'];
        $rules['telegram_thread_id'] = ['nullable', 'string', 'regex:/^[1-9][0-9]{0,15}$/'];
        $rules['telegram_bot_token'][] = 'regex:/^\d{5,}:[A-Za-z0-9_\-]{20,}$/';
        $rules['telegram_admin_ids'] = ['nullable', 'string', 'max:65535', 'regex:/^[\d۰-۹٠-٩\s,،;]*$/u'];
        $rules['announcement_image_url'] = ['nullable', 'string', 'max:2048', 'url:https'];
        $rules['announcement'] = ['nullable', 'string', 'max:65535'];
        $rules['entry_banner_text'] = $rules['announcement'];
        $rules['entry_banner_image_url'] = $rules['announcement_image_url'];
        $rules['panel_api_key'] = ['nullable', 'string', 'max:8192'];

        $data = Validator::make($request->all(), $rules, [], $labels)->validate();

        if (($data['panel_enabled'] ?? $record?->panel_enabled)
            && empty($data['panel_group_ids'] ?? $record?->panel_group_ids)) {
            throw ValidationException::withMessages(['panel_group_ids' => 'وقتی پنل روشن است دست‌کم یک گروه انتخاب کن.']);
        }
        if (isset($data['panel_group_ids'])) {
            $data['panel_group_ids'] = array_map('intval', $data['panel_group_ids']);
        }
        foreach (self::UNITS as $key => $scale) {
            if (isset($data[$key])) {
                $data[$key] = (int) round((float) $data[$key] * $scale);
            }
        }
        if (array_key_exists('telegram_admin_ids', $data)) {
            $ids = TelegramSettings::parseAdminIds($data['telegram_admin_ids']);
            $data['telegram_admin_ids'] = $ids ? implode(', ', $ids) : null;
        }
        if (blank($data['telegram_bot_token'] ?? null)) {
            unset($data['telegram_bot_token']);
        }

        return $data;
    }

    public function testPanel(AppSetting $model): JsonResponse
    {
        $panel = self::driver($model);
        try {
            $message = $panel->testConnection();
        } catch (PanelException $e) {
            return self::panelFailure($e);
        }
        Cache::forget('panel_groups:'.sha1($model->panel_base_url.'|'.$model->panel_api_key));

        return response()->json(['message' => $message]);
    }

    public function groups(AppSetting $model): JsonResponse
    {
        $panel = self::driver($model);
        try {
            $groups = $panel->listGroups();
        } catch (PanelException $e) {
            return self::panelFailure($e);
        }

        return response()->json(['data' => (object) $groups]);
    }

    private static function driver(AppSetting $model): PasarGuardDriver
    {
        if (blank($model->panel_base_url) || blank($model->panel_api_key)) {
            throw ValidationException::withMessages(['panel_base_url' => 'آدرس پنل و کلید API را وارد کن.']);
        }

        return new PasarGuardDriver($model->panel_base_url, $model->panel_api_key);
    }

    private static function panelFailure(PanelException $e): JsonResponse
    {
        // Drivers can include the upstream body or a URL containing credentials in errors.
        $message = $e->unauthorized ? 'دسترسی پنل رد شد.' : 'دریافت پاسخ معتبر از پنل ممکن نشد.';

        return response()->json(['message' => $message], 502);
    }

    public function testTelegram(AppSetting $model): JsonResponse
    {
        TelegramSettings::flush();
        $managed = TelegramSettings::load()->managed;
        if (! $managed && (blank($model->telegram_bot_token) || blank($model->telegram_chat_id))) {
            throw ValidationException::withMessages(['telegram_chat_id' => 'ابتدا توکن بات و شناسه چت را وارد کن.']);
        }

        $notifier = app(TelegramNotifier::class);
        if ($managed || $model->is(AppSetting::query()->first())) {
            $results = $notifier->testSaved('پیام آزمایشی از مدیریت اپ.');
        } else {
            $results = ['چت' => $notifier->sendTest($model->telegram_bot_token, $model->telegram_chat_id,
                $model->telegram_thread_id, $model->telegram_api_base, 'پیام آزمایشی از مدیریت اپ.')];
        }
        if ($failed = array_filter($results)) {
            return response()->json(['message' => 'ارسال ناموفق به '.implode('، ', array_keys($failed))], 502);
        }

        return $managed
            ? response()->json(['message' => 'پیام آزمایشی در صف ارسال FreeV2RayBot قرار گرفت.', 'queued' => true], 202)
            : response()->json(['message' => 'پیام آزمایشی ارسال شد.']);
    }

    private static function topics(AppSetting $model): string
    {
        $threads = TelegramTopics::forChat($model->telegram_topics, $model->telegram_chat_id);
        if ($threads === []) {
            return $model->telegram_thread_id ? 'تاپیک دستی #'.$model->telegram_thread_id : 'هنوز تاپیکی نیست.';
        }
        $lines = [];
        foreach (TelegramTopics::CATEGORIES as $category => $meta) {
            $lines[] = $meta['name'].' — '.(isset($threads[$category]) ? '#'.$threads[$category] : 'ساخته نشده');
        }

        return implode("\n", $lines);
    }

    private static function pollStatus(AppSetting $model): string
    {
        if (TelegramSettings::load()->managed) {
            return 'اعلان‌ها در صف FreeV2RayBot قرار می‌گیرند و ربات مشترک آن‌ها را دریافت می‌کند.';
        }
        if (! filled($model->getRawOriginal('telegram_bot_token')) || TelegramSettings::parseAdminIds($model->telegram_admin_ids) === []) {
            return 'برای دریافت دستور، توکن و شناسه‌های ادمین را ثبت کن.';
        }
        $seen = Cache::get('tg:poll:seen');
        if (! is_numeric($seen)) {
            return 'دریافت دستور هنوز اجرا نشده است.';
        }
        $error = Cache::get('tg:poll:error');
        $at = Carbon::createFromTimestamp((int) $seen)->toIso8601String();

        return filled($error) ? TelegramFormatter::redact($error).' — '.$at : 'فعال — '.$at;
    }
}
