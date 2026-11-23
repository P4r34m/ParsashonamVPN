<?php

namespace App\Services\Telegram;

use App\Models\AppSetting;
use App\Models\Device;
use App\Models\Server;
use App\Models\ServerKey;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * مغز بات دوطرفه: یک update از getUpdates می‌گیرد و اگر از ادمین بود جواب می‌دهد.
 *
 * سه قانون:
 *  ۱) فقط from.id هایی که در پنل ثبت شده‌اند. به بقیه هیچ پاسخی — حتی «اجازه نداری» —
 *     داده نمی‌شود: جوابِ رد هم به غریبه می‌گوید این بات زنده است و به چه کار می‌آید.
 *  ۲) هیچ استثنایی به حلقه‌ی polling نمی‌رسد و هرگز Log::error (مستقیم به همین بات
 *     برمی‌گشت).
 *  ۳) هر متن پویا فقط با TelegramFormatter::esc وارد HTML می‌شود.
 */
final class TelegramBot
{
    private const COMMANDS = ['start', 'help', 'setchat', 'topics', 'status', 'test'];

    /** فیلدهایی که یعنی «این متن را خودِ فرستنده ننوشته»؛ forward_* قدیمی هم برای رله‌های قدیمی. */
    private const NOT_OWN_TEXT = [
        'forward_origin', 'forward_from', 'forward_from_chat', 'forward_sender_name', 'forward_date',
        'is_automatic_forward', 'via_bot', 'sender_chat',
    ];

    /** نام بات بعد از این مدت از نو پرسیده می‌شود؛ اگر getMe نشد، همان نام قبلی می‌ماند. */
    private const USERNAME_REFRESH = 86400;

    public function __construct(private readonly TelegramNotifier $notifier)
    {
    }

    /** @param  array<string, mixed>  $update */
    public function handle(array $update): void
    {
        try {
            $this->dispatch($update);
        } catch (Throwable) {
            // یک update خراب نباید حلقه را بکشد؛ offset قبلاً جلو رفته، پس تکرار هم نمی‌شود
        }
    }

    /** @param  array<string, mixed>  $update */
    private function dispatch(array $update): void
    {
        // فقط پیامِ تازه؛ edited_message و channel_post و بقیه عمداً نادیده گرفته می‌شوند
        $msg = $update['message'] ?? null;
        if (! is_array($msg)) {
            return;
        }

        $settings = TelegramSettings::load();
        $api = TelegramApi::fromSettings($settings);
        $from = is_array($msg['from'] ?? null) ? $msg['from'] : [];

        // ادمینِ «ناشناس» گروه به‌صورت خودِ گروه می‌فرستد و from.id اش مال او نیست → نادیده
        if ($api === null || ! $settings->isAdmin($from['id'] ?? null) || ($from['is_bot'] ?? false) === true) {
            return;
        }

        // from.id ادمین است ولی متن نوشته‌ی او نیست: پیامِ فوروارد‌شده (یک «/setchat» از کسِ
        // دیگر)، نتیجه‌ی یک بات inline (via_bot)، یا پیامی از طرفِ یک چت/کانال
        foreach (self::NOT_OWN_TEXT as $field) {
            if (! empty($msg[$field])) {
                return;
            }
        }

        $text = $msg['text'] ?? null;
        if (! is_string($text) || ! is_int($msg['chat']['id'] ?? null)) {
            return; // عکس، استیکر، پیام سرویس و …
        }

        if (! preg_match('~^/([A-Za-z0-9_]{1,32})(?:@([A-Za-z0-9_]{3,64}))?(?:\s|$)~', ltrim($text), $m)) {
            return; // متنِ عادی؛ بات فقط دستور می‌فهمد
        }
        $command = strtolower($m[1]);

        // «/status@OtherBot» در گروهی با چند بات، خطاب به ما نیست
        if (isset($m[2]) && $m[2] !== '' && ! $this->addressedToMe($api, $m[2])) {
            return;
        }

        if (! in_array($command, self::COMMANDS, true)) {
            // در گروه ممکن است دستورِ بات دیگری باشد؛ فقط در چت خصوصی راهنمایی کن
            if (($msg['chat']['type'] ?? '') === 'private') {
                $this->reply($api, $msg, '❔ این دستور را نمی‌شناسم. فهرست دستورها: /help');
            }

            return;
        }

        $this->reply($api, $msg, match ($command) {
            'setchat' => $this->setChat($api, $msg),
            'topics'  => $this->topics($api),
            'status'  => $this->status(),
            'test'    => $this->test(),
            default   => $this->help($msg),
        });
    }

    // ------------------------------------------------------------ دستورها

    /** @param  array<string, mixed>  $msg */
    private function help(array $msg): string
    {
        return implode("\n", [
            '🤖 <b>بات هشدار Parsashonam</b>',
            'فقط به ادمین‌هایی جواب می‌دهم که شناسه‌شان در پنل ثبت شده.',
            '',
            '/setchat — همین چت را مقصد هشدارها کن (در گروهِ تاپیک‌دار، تاپیک‌های APP را هم می‌سازم)',
            '/topics — ساخت تاپیک‌های جاافتاده در چتِ ذخیره‌شده',
            '/status — خلاصه‌ی وضعیت سرویس',
            '/test — پیام آزمایشی به همه‌ی تاپیک‌ها',
            '/help — همین راهنما',
            '',
            'اگر در گروه چند بات هست، دستور را با نام بات بفرست؛ مثل /setchat@نام_بات',
            'شناسه‌ی این چت: <code>' . TelegramFormatter::esc((string) $msg['chat']['id']) . '</code>',
        ]);
    }

    /**
     * همین چت مقصد هشدارها می‌شود. در گروه فورومی تاپیک‌ها هم ساخته می‌شوند؛ اگر
     * همان چتِ قبلی باشد تاپیک‌های موجود نگه داشته و فقط جاافتاده‌ها ساخته می‌شوند.
     *
     * @param  array<string, mixed>  $msg
     */
    private function setChat(TelegramApi $api, array $msg): string
    {
        $chat = $msg['chat'];
        $chatId = (string) $chat['id'];
        $type = (string) ($chat['type'] ?? '');
        $name = filled($chat['title'] ?? null) ? ' «' . TelegramFormatter::esc((string) $chat['title']) . '»' : '';

        $row = AppSetting::query()->first();
        if ($row === null) {
            return '⛔️ ردیف تنظیمات در دیتابیس نیست.';
        }

        // تاپیکِ دستیِ قدیمی مالِ چت قبلی است؛ تاپیک‌های ذخیره‌شده هم به چت‌شان گره
        // خورده‌اند و برای چت تازه خودبه‌خود نادیده گرفته می‌شوند
        $row->forceFill(['telegram_chat_id' => $chatId, 'telegram_thread_id' => null])->saveQuietly();
        TelegramSettings::flush();

        if ($type === 'private') {
            $lines = [
                '✅ همین چت خصوصی مقصد هشدارها شد.',
                '💡 برای جدا شدن هشدارها در تاپیک‌های APP، بات را به یک گروهِ تاپیک‌دار اضافه کن و آنجا /setchat را بفرست.',
            ];
        } elseif (($chat['is_forum'] ?? false) !== true) {
            $lines = [
                "✅ گروه{$name} مقصد هشدارها شد؛ هشدارها مستقیم در همین گروه می‌آیند.",
                '💡 پیشنهاد: Topics گروه را روشن کن (تنظیمات گروه ← Topics) تا هر نوع هشدار تاپیک جدای خودش را داشته باشد، بعد دوباره /setchat را بفرست.',
                'روشن کردن Topics در گروه معمولی شناسه‌ی گروه را عوض می‌کند؛ برای همین /setchat دوباره لازم است.',
            ];
        } else {
            $lines = ["✅ گروه{$name} مقصد هشدارها شد.", '', ...$this->setupTopics($api, $chatId)];
        }

        $lines[] = '';
        $lines[] = $this->alertsLine();

        return implode("\n", $lines);
    }

    /** تاپیک‌های جاافتاده را در چتِ ذخیره‌شده می‌سازد. */
    private function topics(TelegramApi $api): string
    {
        TelegramSettings::flush();
        $chatId = TelegramSettings::load()->chatId;
        if (blank($chatId)) {
            return '❔ هنوز چت مقصدی ذخیره نشده. در گروه یا چتِ دلخواه /setchat را بفرست.';
        }

        // اگر getChat نشد (شبکه)، خودِ ساختن تاپیک معلوم می‌کند چه خبر است
        $chat = $api->call('getChat', ['chat_id' => $chatId]);
        if ($chat['ok'] && is_array($chat['result']) && ($chat['result']['is_forum'] ?? false) !== true) {
            return ($chat['result']['type'] ?? '') === 'private'
                ? '❔ چت مقصد یک چت خصوصی است و تاپیک ندارد. برای تاپیک، در یک گروهِ تاپیک‌دار /setchat را بفرست.'
                : '❔ Topics این گروه خاموش است؛ هشدارها مستقیم در خود گروه می‌آیند. برای تاپیک، Topics را در تنظیمات گروه روشن کن و دوباره /setchat را بفرست.';
        }

        return implode("\n", [
            '🗂 چت مقصد: <code>' . TelegramFormatter::esc((string) $chatId) . '</code>',
            ...$this->setupTopics($api, (string) $chatId),
        ]);
    }

    private function status(): string
    {
        TelegramSettings::flush();
        $s = TelegramSettings::load();
        $row = rescue(fn () => AppSetting::query()->first(), null, false);
        // یک کوئریِ خراب نباید کل گزارش را بکشد
        $count = fn (callable $query): string => (string) rescue(fn () => (string) $query(), '؟', false);

        $key = rescue(fn () => ServerKey::active(), null, false);
        $lastError = $row?->telegram_last_error;

        return implode("\n", [
            '📊 <b>وضعیت Parsashonam</b>',
            '<b>ارسال هشدار:</b> ' . ($s->enabled ? '🟢 روشن' : '⚪️ خاموش')
                . ' — حداقل شدت <code>' . TelegramFormatter::esc($s->minLevel) . '</code>',
            '<b>چت مقصد:</b> ' . (filled($s->chatId)
                ? '<code>' . TelegramFormatter::esc((string) $s->chatId) . '</code>'
                : 'تنظیم نشده — /setchat'),
            '<b>تاپیک‌ها:</b> ' . count($s->topics) . ' از ' . count(TelegramTopics::CATEGORIES),
            '<b>پنل VPN:</b> ' . (rescue(fn () => (bool) $row?->panelConfigured(), false, false) ? '✅ پیکربندی‌شده' : '⚪️ خاموش یا ناقص'),
            '<b>کلید سرور فعال:</b> ' . ($key !== null
                ? '✅ دارد (key_id <code>' . TelegramFormatter::esc((string) $key->key_id) . '</code>)'
                : '❌ ندارد — هیچ دستگاهی کانفیگ نمی‌گیرد'),
            '<b>سرورهای دستیِ فعال:</b> ' . $count(fn () => Server::query()->where('is_active', true)->count()),
            '<b>دستگاه‌های ثبت‌شده (فعال):</b> ' . $count(fn () => Device::query()->where('status', 'active')->count()),
            '<b>آخرین خطای تلگرام:</b> ' . (filled($lastError)
                ? TelegramFormatter::clip(TelegramFormatter::esc(TelegramFormatter::redact((string) $lastError)), 300)
                : 'ندارد'),
            '<b>زمان:</b> <code>' . TelegramFormatter::esc(TelegramFormatter::tehran()) . '</code> (تهران)',
        ]);
    }

    private function test(): string
    {
        if (blank(TelegramSettings::load()->chatId)) {
            return '❔ هنوز چت مقصدی ذخیره نشده. اول /setchat را بفرست.';
        }

        $lines = ['🧪 <b>نتیجه‌ی پیام آزمایشی</b>'];
        foreach ($this->notifier->testSaved('پیام آزمایشی با دستور /test در بات.') as $label => $error) {
            // redact: متن خطا ممکن است از رله/پراکسی آمده و آدرس کامل (با توکن) را داشته
            // باشد؛ این پاسخ را همه‌ی اعضای گروه می‌بینند
            $lines[] = '• ' . TelegramFormatter::esc($label) . ' — '
                . ($error === null ? '✅ رسید' : '❌ ' . TelegramFormatter::esc(TelegramFormatter::redact($error)));
        }

        return implode("\n", $lines);
    }

    // ------------------------------------------------------------ تاپیک‌ها

    /** @return list<string>  سطرهای پاسخ */
    private function setupTopics(TelegramApi $api, string $chatId): array
    {
        TelegramSettings::flush();
        $existing = TelegramSettings::load()->topics;

        // بی «Manage topics» ساختن رد می‌شود؛ اول بپرس تا راهنمای روشن بدهیم نه خطای خام.
        // اگر همه هستند چیزی ساخته نمی‌شود و دسترسی هم لازم نیست.
        $missing = array_diff_key(TelegramTopics::CATEGORIES, $existing) !== [];
        if ($missing && $this->canManageTopics($api, $chatId) === false) {
            return $this->rightsHelp($existing !== []);
        }

        $result = TelegramTopics::ensure($api, $chatId, $existing);
        if ($result['created'] !== []) {
            TelegramTopics::save($chatId, $result['threads']);
        }

        $lines = ['🗂 <b>تاپیک‌ها</b>'];
        foreach (array_keys(TelegramTopics::CATEGORIES) as $category) {
            $state = match (true) {
                in_array($category, $result['created'], true) => '✅ ساخته شد',
                isset($result['threads'][$category])          => '✔️ از قبل بود',
                default                                       => '❌ ساخته نشد',
            };
            $lines[] = '• ' . TelegramFormatter::esc(TelegramTopics::name($category)) . ' — ' . $state;
        }

        $error = $result['error'];
        if ($error === null) {
            return $lines;
        }
        if (preg_match('/not enough rights|CHAT_ADMIN_REQUIRED|rights/i', $error)) {
            return [...$lines, '', ...$this->rightsHelp($result['threads'] !== [])];
        }
        if (stripos($error, 'not a forum') !== false) {
            return [...$lines, '', '❔ Topics این گروه خاموش است. در تنظیمات گروه روشنش کن و دوباره /topics را بفرست.'];
        }

        return [...$lines, '', '⚠️ ' . TelegramFormatter::esc($error), 'کمی بعد دوباره /topics را بفرست.'];
    }

    /** @return bool|null  null یعنی معلوم نشد (مثلاً شبکه) */
    private function canManageTopics(TelegramApi $api, string $chatId): ?bool
    {
        $botId = $api->botId();
        if ($botId === null) {
            return null;
        }

        $res = $api->call('getChatMember', ['chat_id' => $chatId, 'user_id' => $botId]);
        if (! $res['ok'] || ! is_array($res['result'])) {
            return null;
        }

        $member = $res['result'];

        return ($member['status'] ?? '') === 'creator'
            || (($member['status'] ?? '') === 'administrator' && ($member['can_manage_topics'] ?? false) === true);
    }

    /** @return list<string> */
    private function rightsHelp(bool $hasSome): array
    {
        return [
            '⚠️ بات اجازه‌ی ساختن تاپیک ندارد؛ ' . ($hasSome
                ? 'هشدارهای دسته‌های بی‌تاپیک فعلاً در تاپیک «APP | خطاهای سرور» می‌آیند.'
                : 'فعلاً هشدارها در تاپیک General گروه می‌آیند.'),
            'برای ساختن تاپیک‌های APP:',
            '۱) تنظیمات گروه ← Administrators ← Add Admin ← همین بات را ادمین کن.',
            '۲) دسترسی <b>Manage Topics</b> (مدیریت تاپیک‌ها) را برایش روشن کن.',
            '۳) دوباره /topics را بفرست.',
        ];
    }

    // ------------------------------------------------------------ کمکی‌ها

    private function alertsLine(): string
    {
        return TelegramSettings::load()->enabled
            ? '🔔 ارسال خودکار هشدار روشن است.'
            : '🔕 ارسال خودکار هشدار هنوز خاموش است؛ در پنل ادمین (تنظیمات ← اعلان تلگرام) روشنش کن. با /test می‌توانی همین حالا امتحان کنی.';
    }

    /**
     * پاسخ به همان چت و همان تاپیکی که دستور در آن فرستاده شد.
     *
     * @param  array<string, mixed>  $msg
     */
    private function reply(TelegramApi $api, array $msg, string $html): void
    {
        $thread = ($msg['is_topic_message'] ?? false) === true && is_int($msg['message_thread_id'] ?? null)
            ? $msg['message_thread_id']
            : null;

        $api->sendHtml(
            (string) $msg['chat']['id'],
            $html,
            $thread,
            is_int($msg['message_id'] ?? null) ? $msg['message_id'] : null,
        );
    }

    private function addressedToMe(TelegramApi $api, string $mention): bool
    {
        $me = $this->username($api);

        // نام بات معلوم نشد (getMe هیچ‌وقت موفق نشده): «/setchat@X» شاید مال بات دیگری
        // در همین گروه باشد و اجرایش مقصد هشدارها را جابه‌جا کند — اجرا نکن. ادمین
        // می‌تواند همان دستور را بی @ بفرستد.
        return $me !== null && strcasecmp($me, $mention) === 0;
    }

    private function username(TelegramApi $api): ?string
    {
        // کلید با شناسه‌ی بات: عوض کردن توکن به بات دیگر نامِ کهنه را برنمی‌گرداند.
        // بی‌انقضا: آخرین نامِ معلوم هیچ‌وقت با قطعیِ getMe گم نمی‌شود، فقط گاهی تازه می‌شود.
        $key = 'tg:me:' . $api->botId();
        $cached = rescue(fn () => Cache::get($key), null, false);
        // رشته‌ی ساده = قالب قدیمی (فقط نام، بی زمان): معتبر ولی کهنه، پس تازه می‌شود
        $known = match (true) {
            is_string($cached) && $cached !== ''                                              => $cached,
            is_array($cached) && is_string($cached['name'] ?? null) && $cached['name'] !== '' => $cached['name'],
            default                                                                           => null,
        };
        $at = is_array($cached) ? (int) ($cached['at'] ?? 0) : 0;
        if ($known !== null && now()->timestamp - $at < self::USERNAME_REFRESH) {
            return $known;
        }

        $res = $api->call('getMe');
        $name = $res['ok'] ? ($res['result']['username'] ?? null) : null;
        if (! is_string($name) || $name === '') {
            return $known;
        }
        rescue(fn () => Cache::forever($key, ['name' => $name, 'at' => now()->timestamp]), report: false);

        return $name;
    }
}
