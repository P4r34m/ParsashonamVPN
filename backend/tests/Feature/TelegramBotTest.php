<?php

namespace Tests\Feature;

use App\Exceptions\ApiException;
use App\Exceptions\ApiExceptionReporter;
use App\Filament\Resources\AppSettings\Pages\EditAppSetting;
use App\Models\AppSetting;
use App\Models\Device;
use App\Models\Server;
use App\Models\User;
use App\Services\Telegram\TelegramMessage;
use App\Services\Telegram\TelegramNotifier;
use App\Services\Telegram\TelegramSettings;
use App\Services\Telegram\TelegramTopics;
use Closure;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * بات دوطرفه: فقط ادمین، /setchat و تاپیک‌های APP، مسیریابی هشدار به تاپیکِ دسته،
 * ساختِ دوباره‌ی تاپیکِ پاک‌شده، و offset پایدارِ getUpdates.
 */
class TelegramBotTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = '123456789:AAEEtesttesttesttesttesttesttest';
    private const ADMIN = 111111111;
    private const FORUM = -1001234567890;

    /** @var list<array{0: string, 1: array<string, mixed>}> */
    private array $calls = [];

    /** @var array<string, list<array<string, mixed>|Closure>> */
    private array $responses = [];

    private int $updateId = 1000;

    private int $nextThread = 100;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        // «ارسال هشدار» عمداً خاموش: /setchat باید پیش از روشن کردن هشدارها کار کند
        AppSetting::current()->update([
            'telegram_enabled'   => false,
            'telegram_bot_token' => self::TOKEN,
            'telegram_admin_ids' => (string) self::ADMIN,
            'telegram_min_level' => 'error',
        ]);
        TelegramSettings::flush();

        $this->on('getMe', ['ok' => true, 'result' => ['id' => 123456789, 'is_bot' => true, 'username' => 'FreeVpnAlertBot']]);
        $this->on('createForumTopic', fn (Request $r) => ['ok' => true, 'result' => [
            'message_thread_id' => ++$this->nextThread, 'name' => $r['name'], 'icon_color' => $r['icon_color'],
        ]]);

        Http::fake(function (Request $r) {
            $method = Str::afterLast((string) parse_url($r->url(), PHP_URL_PATH), '/');
            $this->calls[] = [$method, $r->data()];

            // صف پاسخ‌ها؛ آخری تکرار می‌شود
            $queue = $this->responses[$method] ?? [['ok' => true, 'result' => ['message_id' => 1]]];
            $next = count($queue) > 1 ? array_shift($this->responses[$method]) : $queue[0];
            if ($next instanceof Closure) {
                $next = $next($r);
            }
            $status = (int) ($next['_status'] ?? 200);
            unset($next['_status']);

            return Http::response($next, $status);
        });
    }

    protected function tearDown(): void
    {
        TelegramSettings::flush();
        parent::tearDown();
    }

    // ------------------------------------------------------------ کمکی‌ها

    private function on(string $method, array|Closure ...$responses): void
    {
        $this->responses[$method] = $responses;
    }

    /** @return list<array<string, mixed>> بدنه‌ی درخواست‌های یک متد */
    private function sent(string $method): array
    {
        return array_values(array_map(
            fn (array $c) => $c[1],
            array_filter($this->calls, fn (array $c) => $c[0] === $method),
        ));
    }

    /** @return array<string, mixed> */
    private function message(string $text, int $from = self::ADMIN, array $chat = [], array $extra = []): array
    {
        $id = ++$this->updateId;

        return ['update_id' => $id, 'message' => [
            'message_id' => $id,
            'from'       => ['id' => $from, 'is_bot' => false, 'first_name' => 'Admin'],
            'chat'       => $chat + ['id' => self::FORUM, 'type' => 'supergroup', 'title' => 'Ops', 'is_forum' => true],
            'date'       => time(),
            'text'       => $text,
        ] + $extra];
    }

    private function poll(array ...$updates): int
    {
        $this->on('getUpdates', ['ok' => true, 'result' => $updates]);
        $code = Artisan::call('telegram:poll', ['--once' => true]);
        TelegramSettings::flush();

        return $code;
    }

    private function forumReady(bool $alerts = true): void
    {
        AppSetting::current()->update([
            'telegram_enabled' => $alerts,
            'telegram_chat_id' => (string) self::FORUM,
            'telegram_topics'  => ['chat' => (string) self::FORUM, 'threads' => ['server' => 11, 'app' => 12, 'security' => 13, 'ads' => 14]],
        ]);
        TelegramSettings::flush();
    }

    private function critical(string $category = 'server', string $event = 'تست'): void
    {
        app(TelegramNotifier::class)->notify(new TelegramMessage(event: $event, level: 'critical', reason: 'r', category: $category));
    }

    // ------------------------------------------------------------ فقط ادمین

    public function test_non_admin_messages_get_no_reply_at_all(): void
    {
        $this->assertSame(0, $this->poll(
            $this->message('/setchat', from: 999999999),
            $this->message('/status', from: 999999999),
            $this->message('/help', from: 999999999, chat: ['id' => 999999999, 'type' => 'private']),
        ));

        $this->assertSame([], $this->sent('sendMessage'));
        $this->assertSame([], $this->sent('createForumTopic'));
        $this->assertNull(AppSetting::current()->fresh()->telegram_chat_id);
        // ولی دیده شده‌اند: دور بعد دوباره نمی‌آیند
        $this->assertSame($this->updateId + 1, AppSetting::current()->fresh()->telegram_update_offset);
    }

    public function test_bot_is_inert_without_admin_ids_or_token(): void
    {
        AppSetting::current()->update(['telegram_admin_ids' => null]);
        TelegramSettings::flush();
        Artisan::call('telegram:poll', ['--once' => true]);

        AppSetting::current()->update(['telegram_admin_ids' => (string) self::ADMIN, 'telegram_bot_token' => null]);
        TelegramSettings::flush();
        Artisan::call('telegram:poll', ['--once' => true]);

        $this->assertSame([], $this->calls);
    }

    public function test_admin_ids_accept_persian_digits_and_any_separator(): void
    {
        $this->assertSame([111111111, 222222222, 333], TelegramSettings::parseAdminIds('111111111، ۲۲۲۲۲۲۲۲۲  333;111111111'));
        $this->assertSame([], TelegramSettings::parseAdminIds('  '));
        $this->assertSame([], TelegramSettings::parseAdminIds('12345678901234567890')); // شناسه‌ی تلگرام نیست
    }

    // ------------------------------------------------------------ /setchat

    public function test_admin_setchat_in_a_forum_creates_the_four_app_topics(): void
    {
        $this->on('getChatMember', ['ok' => true, 'result' => ['status' => 'administrator', 'can_manage_topics' => true]]);

        $this->poll($this->message('/setchat', extra: ['is_topic_message' => true, 'message_thread_id' => 77]));

        $created = $this->sent('createForumTopic');
        $this->assertCount(4, $created);
        foreach ($created as $body) {
            $this->assertStringStartsWith('APP | ', $body['name']);
            $this->assertSame((string) self::FORUM, (string) $body['chat_id']);
        }
        $this->assertEqualsCanonicalizing(
            ['APP | خطاهای سرور', 'APP | خطاهای اپ', 'APP | امنیت', 'APP | پاداش تبلیغ'],
            array_column($created, 'name'),
        );

        $s = TelegramSettings::load();
        $this->assertSame((string) self::FORUM, $s->chatId);
        $this->assertSame(['server' => 101, 'app' => 102, 'security' => 103, 'ads' => 104], $s->topics);

        // پاسخ در همان تاپیکی که دستور فرستاده شد، و بدون روشن کردن خودکارِ هشدارها
        $reply = $this->sent('sendMessage')[0];
        $this->assertSame(77, $reply['message_thread_id']);
        $this->assertStringContainsString('ساخته شد', $reply['text']);
        $this->assertStringContainsString('خاموش', $reply['text']);
        $this->assertFalse($s->enabled);

        // دوباره /setchat در همان گروه: تاپیکِ تکراری ساخته نمی‌شود
        $this->poll($this->message('/setchat@FreeVpnAlertBot'));
        $this->assertCount(4, $this->sent('createForumTopic'));
        $this->assertStringContainsString('از قبل بود', $this->sent('sendMessage')[1]['text']);
    }

    public function test_setchat_without_manage_topics_right_replies_with_instructions(): void
    {
        $this->on('getChatMember', ['ok' => true, 'result' => ['status' => 'administrator', 'can_manage_topics' => false]]);

        $this->poll($this->message('/setchat'));

        $this->assertSame([], $this->sent('createForumTopic'));
        $this->assertSame((string) self::FORUM, TelegramSettings::load()->chatId); // چت ذخیره شد؛ هشدار به General
        $text = $this->sent('sendMessage')[0]['text'];
        $this->assertStringContainsString('Manage Topics', $text);
        $this->assertStringContainsString('ادمین کن', $text);
        $this->assertStringContainsString('/topics', $text);
    }

    public function test_setchat_in_a_plain_group_or_private_chat_needs_no_topics(): void
    {
        $this->poll($this->message('/setchat', chat: ['id' => -1005555555555, 'type' => 'supergroup', 'is_forum' => false]));

        $this->assertSame('-1005555555555', TelegramSettings::load()->chatId);
        $this->assertStringContainsString('Topics', $this->sent('sendMessage')[0]['text']);

        $this->poll($this->message('/setchat', chat: ['id' => self::ADMIN, 'type' => 'private']));

        $this->assertSame((string) self::ADMIN, TelegramSettings::load()->chatId);
        $this->assertSame([], $this->sent('createForumTopic'));
        $this->assertSame([], TelegramSettings::load()->topics);
    }

    public function test_topics_created_for_another_chat_are_never_used(): void
    {
        $this->forumReady();
        $this->poll($this->message('/setchat', chat: ['id' => self::ADMIN, 'type' => 'private']));

        $this->critical('security');

        $alert = collect($this->sent('sendMessage'))->last();
        $this->assertSame((string) self::ADMIN, (string) $alert['chat_id']);
        $this->assertArrayNotHasKey('message_thread_id', $alert);
    }

    // ------------------------------------------------------------ مسیریابی

    public function test_alerts_are_routed_to_the_topic_of_their_category(): void
    {
        $this->forumReady();
        config(['telegram.security_burst' => 1]);

        $this->critical('app', 'a');
        $this->critical('zzz', 'b'); // ناشناخته ← server
        Log::critical('admob.ssv_keys_fetch_failed', ['error' => 'x']); // admob.* ← ads
        Log::critical('health.no_key', ['error' => 'y']);                // بقیه ← server
        app(ApiExceptionReporter::class)->report(new ApiException('bad_signature', 'x')); // هجوم ← security

        $this->assertSame([12, 11, 14, 11, 13], array_column($this->sent('sendMessage'), 'message_thread_id'));
    }

    public function test_missing_category_topic_falls_back_to_server_then_legacy_thread(): void
    {
        AppSetting::current()->update([
            'telegram_enabled'   => true,
            'telegram_chat_id'   => (string) self::FORUM,
            'telegram_thread_id' => '5',
            'telegram_topics'    => ['chat' => (string) self::FORUM, 'threads' => ['server' => 11]],
        ]);
        TelegramSettings::flush();
        $this->critical('ads', 'a');

        AppSetting::current()->update(['telegram_topics' => null]);
        TelegramSettings::flush();
        $this->critical('ads', 'b');

        $this->assertSame([11, 5], array_column($this->sent('sendMessage'), 'message_thread_id'));
    }

    public function test_shared_bot_sends_once_to_explicit_topic_and_never_polls(): void
    {
        $this->forumReady();
        AppSetting::current()->update(['telegram_thread_id' => '37', 'telegram_admin_ids' => null]);
        TelegramSettings::flush();
        $this->poll();
        $this->assertEmpty($this->sent('getUpdates'));
        $this->assertEmpty($this->sent('deleteWebhook'));
        app(TelegramNotifier::class)->testSaved();
        $this->critical('ads');
        $this->assertSame([37, 37], array_column($this->sent('sendMessage'), 'message_thread_id'));
    }

    public function test_a_deleted_topic_is_recreated_once_and_the_alert_retried(): void
    {
        $this->forumReady();
        $this->on('sendMessage',
            ['_status' => 400, 'ok' => false, 'error_code' => 400, 'description' => 'Bad Request: message thread not found'],
            ['ok' => true, 'result' => ['message_id' => 2]],
        );

        $this->critical('security');

        $this->assertSame([13, 101], array_column($this->sent('sendMessage'), 'message_thread_id'));
        $this->assertSame(['APP | امنیت'], array_column($this->sent('createForumTopic'), 'name'));
        $this->assertSame(
            ['server' => 11, 'app' => 12, 'security' => 101, 'ads' => 14],
            AppSetting::current()->fresh()->telegram_topics['threads'],
        );
        $this->assertNull(AppSetting::current()->fresh()->telegram_last_error);
    }

    public function test_when_the_topic_cannot_be_recreated_the_alert_lands_in_general(): void
    {
        $this->forumReady();
        $this->on('sendMessage',
            ['_status' => 400, 'ok' => false, 'description' => 'Bad Request: message thread not found'],
            ['ok' => true, 'result' => ['message_id' => 2]],
        );
        $this->on('createForumTopic', ['_status' => 400, 'ok' => false, 'description' => 'Bad Request: not enough rights to create a topic']);

        $this->critical('security');

        $sends = $this->sent('sendMessage');
        $this->assertCount(2, $sends); // فقط یک تلاشِ دوباره، نه حلقه
        $this->assertArrayNotHasKey('message_thread_id', $sends[1]);
        $this->assertSame(13, TelegramSettings::load()->topics['security']);
        $this->assertTrue(Cache::has('tg:topic-backoff'));
    }

    // ------------------------------------------------------------ polling

    public function test_offset_is_persisted_and_the_same_update_is_never_processed_twice(): void
    {
        $update = $this->message('/status');

        $this->poll($update);
        $row = AppSetting::current()->fresh();
        $this->assertSame($update['update_id'] + 1, $row->telegram_update_offset);
        $this->assertSame(123456789, (int) $row->telegram_update_bot_id);

        // تلگرام همان update را دوباره می‌دهد (مثلاً پروسه پیش از تأیید مُرد)
        $this->poll($update);

        $this->assertCount(1, $this->sent('sendMessage'));

        // هر اجرا بدون offset شروع می‌شود و دسته‌ی دیده‌شده را پیش از خروج تأیید می‌کند —
        // حتی وقتی دوباره‌رسیده بود و اجرا نشد
        $gets = $this->sent('getUpdates');
        $this->assertCount(4, $gets);
        $this->assertArrayNotHasKey('offset', $gets[0]);
        $this->assertSame($update['update_id'] + 1, $gets[1]['offset']);
        $this->assertArrayNotHasKey('offset', $gets[2]);
        $this->assertSame($update['update_id'] + 1, $gets[3]['offset']);
        $this->assertSame(['message'], $gets[0]['allowed_updates']);
        $this->assertSame(['message'], $gets[3]['allowed_updates']);
    }

    public function test_an_offset_left_by_another_bot_never_makes_the_new_bot_deaf(): void
    {
        // بات قبلی به شماره‌های بزرگ رسیده بود
        $this->updateId = 900000000;
        $this->poll($this->message('/help'));
        $this->assertSame(900000002, AppSetting::current()->fresh()->telegram_update_offset);

        // ادمین در پنل توکن بات دیگری را گذاشت؛ update_id های آن دنباله‌ی جدایی است
        AppSetting::current()->update(['telegram_bot_token' => '987654321:BBEEotherotherotherotherotherother']);
        $this->updateId = 5000;
        $this->poll($this->message('/help'));

        $this->assertCount(2, $this->sent('sendMessage'));
        $this->assertArrayNotHasKey('offset', $this->sent('getUpdates')[2]); // offsetِ بات قبلی فرستاده نشد
        $row = AppSetting::current()->fresh();
        $this->assertSame(5002, $row->telegram_update_offset);
        $this->assertSame(987654321, (int) $row->telegram_update_bot_id);
    }

    public function test_telegrams_update_id_restart_after_a_quiet_week_is_followed(): void
    {
        // همان بات؛ بعد از یک هفته بی‌پیامی تلگرام شماره را تصادفی (و این بار کوچک‌تر) از نو می‌گیرد
        AppSetting::query()->toBase()->update(['telegram_update_offset' => 900000001, 'telegram_update_bot_id' => 123456789]);
        $this->updateId = 4999;

        $this->poll($this->message('/help'));

        $this->assertCount(1, $this->sent('sendMessage'));
        $this->assertSame(5001, AppSetting::current()->fresh()->telegram_update_offset);
    }

    public function test_a_redelivered_batch_is_confirmed_and_the_loop_never_spins(): void
    {
        Carbon::setTestNow(now());
        Sleep::fake(syncWithCarbon: true);
        AppSetting::query()->toBase()->update(['telegram_update_offset' => 1011, 'telegram_update_bot_id' => 123456789]);

        // رله‌ای که offset را نادیده می‌گیرد و همیشه همان updateِ اجراشده را پس می‌دهد
        $stale = ['update_id' => 1010, 'message' => $this->message('/help')['message']];
        $this->on('getUpdates', function () use ($stale) {
            if (count($this->sent('getUpdates')) > 50) {
                Carbon::setTestNow(now()->addHour()); // ترمزِ تست: اگر برگشت، حلقه هرگز تمام نمی‌شد
            }

            return ['ok' => true, 'result' => [$stale]];
        });

        $this->assertSame(0, Artisan::call('telegram:poll', ['--seconds' => 20]));

        $gets = $this->sent('getUpdates');
        $this->assertSame([], $this->sent('sendMessage'));
        $this->assertLessThanOrEqual(10, count($gets)); // هر دور ۲ ثانیه مکث، نه صدها درخواست
        foreach (array_slice($gets, 1) as $body) {
            $this->assertSame(1011, $body['offset']); // updateِ ردشده هم تأیید شد
        }
        // یک مکث پس از هر دورِ بی‌حاصل؛ آخرین getUpdates همان تأییدِ پیش از خروج است
        Sleep::assertSlept(fn ($duration) => $duration->totalSeconds == 2, count($gets) - 1);
        $this->assertSame(1011, AppSetting::current()->fresh()->telegram_update_offset);
    }

    public function test_webhook_conflict_is_cleared_once_with_delete_webhook(): void
    {
        $this->on('getUpdates',
            ['_status' => 409, 'ok' => false, 'error_code' => 409, 'description' => "Conflict: can't use getUpdates method while webhook is active; use deleteWebhook to delete the webhook first"],
            ['ok' => true, 'result' => [$this->message('/help')]],
        );

        $this->assertSame(0, Artisan::call('telegram:poll', ['--once' => true]));

        $this->assertCount(1, $this->sent('deleteWebhook'));
        $this->assertFalse($this->sent('deleteWebhook')[0]['drop_pending_updates']);
        $this->assertCount(3, $this->sent('getUpdates')); // ۴۰۹، تلاش دوباره، تأییدِ پیش از خروج
        $this->assertStringContainsString('/setchat', $this->sent('sendMessage')[0]['text']);
    }

    public function test_conflict_with_another_poller_does_not_delete_anything(): void
    {
        $this->on('getUpdates', ['_status' => 409, 'ok' => false, 'description' => 'Conflict: terminated by other getUpdates request; make sure that only one bot instance is running']);

        Artisan::call('telegram:poll', ['--once' => true]);

        $this->assertSame([], $this->sent('deleteWebhook'));
        $this->assertSame(
            'Conflict: terminated by other getUpdates request; make sure that only one bot instance is running',
            Cache::get('tg:poll:error'),
        );
    }

    public function test_other_bots_commands_edits_and_non_text_are_ignored(): void
    {
        $this->poll(
            $this->message('/status@OtherBot'),
            $this->message('سلام'),
            ['update_id' => ++$this->updateId, 'edited_message' => $this->message('/status')['message']],
            ['update_id' => ++$this->updateId, 'channel_post' => ['chat' => ['id' => -100777, 'type' => 'channel'], 'text' => '/status']],
            ['update_id' => ++$this->updateId, 'message' => ['message_id' => 5, 'from' => ['id' => self::ADMIN], 'chat' => ['id' => self::FORUM, 'type' => 'supergroup'], 'photo' => []]],
        );
        $this->assertSame([], $this->sent('sendMessage'));

        $this->poll($this->message('/STATUS@freevpnalertbot'));
        $this->assertCount(1, $this->sent('sendMessage'));
    }

    public function test_a_mention_that_cannot_be_verified_is_not_executed(): void
    {
        $this->forumReady();
        $this->on('getMe', ['_status' => 502, 'ok' => false, 'description' => 'Bad Gateway']);

        // بات PasarGuard هم در همین گروه است؛ نام خودمان معلوم نیست ← اجرا نکن
        $this->poll(
            $this->message('/setchat@PasarGuardBot', chat: ['id' => -1007777777777, 'type' => 'supergroup', 'is_forum' => true]),
            $this->message('/status@FreeVpnAlertBot'),
        );

        $this->assertSame((string) self::FORUM, TelegramSettings::load()->chatId);
        $this->assertSame([], $this->sent('sendMessage'));
        $this->assertSame([], $this->sent('createForumTopic'));

        // دستورِ بی @ به getMe نیازی ندارد
        $this->poll($this->message('/status'));
        $this->assertCount(1, $this->sent('sendMessage'));
    }

    public function test_the_last_known_bot_name_survives_a_getme_outage(): void
    {
        $this->forumReady();
        $this->poll($this->message('/status@FreeVpnAlertBot'));
        $this->assertCount(1, $this->sent('sendMessage'));

        // دو روز بعد getMe قطع است؛ نامِ قبلی هنوز معتبر است
        $this->travel(2)->days();
        $this->on('getMe', ['_status' => 502, 'ok' => false, 'description' => 'Bad Gateway']);
        $this->poll(
            $this->message('/setchat@PasarGuardBot', chat: ['id' => -1007777777777, 'type' => 'supergroup', 'is_forum' => true]),
            $this->message('/status@FreeVpnAlertBot'),
        );

        $this->assertSame((string) self::FORUM, TelegramSettings::load()->chatId);
        $this->assertCount(2, $this->sent('sendMessage'));
        $this->assertCount(3, $this->sent('getMe')); // تازه کردن امتحان شد (هر بار ناموفق)، ولی نامِ قبلی ماند
    }

    public function test_forwarded_inline_and_on_behalf_messages_are_not_the_admins_commands(): void
    {
        $this->forumReady();
        $private = ['id' => self::ADMIN, 'type' => 'private'];

        $this->poll(
            $this->message('/setchat', chat: $private, extra: ['forward_origin' => ['type' => 'user', 'date' => time(), 'sender_user' => ['id' => 999, 'is_bot' => false, 'first_name' => 'X']]]),
            $this->message('/setchat', chat: $private, extra: ['forward_from' => ['id' => 999, 'is_bot' => false, 'first_name' => 'X'], 'forward_date' => time()]),
            $this->message('/setchat', chat: $private, extra: ['via_bot' => ['id' => 555, 'is_bot' => true, 'first_name' => 'Inline', 'username' => 'SomeInlineBot']]),
            $this->message('/setchat', chat: ['id' => -1006666666666, 'type' => 'supergroup'], extra: ['is_automatic_forward' => true]),
            $this->message('/setchat', chat: ['id' => -1006666666666, 'type' => 'supergroup'], extra: ['sender_chat' => ['id' => -1006666666666, 'type' => 'supergroup']]),
        );

        $this->assertSame((string) self::FORUM, TelegramSettings::load()->chatId);
        $this->assertCount(4, TelegramSettings::load()->topics);
        $this->assertSame([], $this->sent('sendMessage'));
    }

    // ------------------------------------------------------------ /status و /test

    public function test_status_is_a_short_persian_snapshot_without_secrets(): void
    {
        $this->forumReady(alerts: false);
        Server::create(['name' => 'M', 'protocol' => 'vless', 'config' => 'vless://m@m.example.net:443#M', 'is_active' => true]);
        Device::query()->create(['status' => 'active']);
        Device::query()->create(['status' => 'revoked']);

        $this->poll($this->message('/status'));

        $text = $this->sent('sendMessage')[0]['text'];
        $this->assertStringContainsString('وضعیت', $text);
        $this->assertStringContainsString('خاموش', $text);
        $this->assertStringContainsString('4 از 4', $text);
        $this->assertStringContainsString('سرورهای دستیِ فعال:</b> 1', $text);
        $this->assertStringContainsString('دستگاه‌های ثبت‌شده (فعال):</b> 1', $text);
        $this->assertStringContainsString('❌ ندارد', $text); // کلید سرور
        $this->assertStringNotContainsString('AAEEtest', $text);
    }

    public function test_test_command_sends_to_every_topic_and_reports_back(): void
    {
        $this->forumReady(alerts: false);

        $this->poll($this->message('/test'));

        $sends = $this->sent('sendMessage');
        $this->assertSame([11, 12, 13, 14], array_column(array_slice($sends, 0, 4), 'message_thread_id'));
        $this->assertSame(4, substr_count($sends[4]['text'], '✅ رسید'));

        // همان مسیر از خط فرمان
        $this->artisan('telegram:test')->assertSuccessful();
        $this->assertCount(9, $this->sent('sendMessage'));
    }

    public function test_test_reply_never_echoes_the_token_from_an_upstream_error(): void
    {
        AppSetting::current()->update(['telegram_chat_id' => (string) self::FORUM]); // بی‌تاپیک: یک مقصد
        TelegramSettings::flush();
        // رله‌ای که در متن خطا آدرس کاملِ بالادست را پژواک می‌کند
        $this->on('sendMessage',
            ['_status' => 502, 'ok' => false, 'description' => 'upstream error for https://api.telegram.org/bot' . self::TOKEN . '/sendMessage'],
            ['ok' => true, 'result' => ['message_id' => 2]],
        );

        $this->poll($this->message('/test'));

        $reply = $this->sent('sendMessage')[1]['text'];
        $this->assertStringContainsString('❌', $reply);
        $this->assertStringContainsString('[redacted]', $reply);
        $this->assertStringNotContainsString('AAEEtest', $reply);
        $this->assertStringNotContainsString('AAEEtest', (string) AppSetting::current()->fresh()->telegram_last_error);
    }

    // ------------------------------------------------------------ پنل

    public function test_settings_page_has_admin_ids_and_read_only_topics_instead_of_thread_input(): void
    {
        $this->forumReady();
        $setting = AppSetting::current();

        $res = $this->actingAs(User::factory()->create())->get("/admin/app-settings/{$setting->id}/edit");

        $res->assertOk();
        $res->assertSee('شناسه‌ی عددی ادمین‌ها');
        $res->assertSee('@userinfobot');
        $res->assertSee('/setchat');
        $res->assertSee('تاپیک‌های بات');
        $res->assertSee(TelegramTopics::name('security'));
        $res->assertDontSee('شناسه‌ی تاپیک (اختیاری)');
        $res->assertDontSee('AAEEtest');
    }

    public function test_panel_test_button_tests_the_saved_topics_or_just_the_typed_chat(): void
    {
        $this->forumReady(alerts: false);
        $this->actingAs(User::factory()->create());
        $page = Livewire::test(EditAppSetting::class, ['record' => AppSetting::current()->getRouteKey()]);
        $button = TestAction::make('telegramTest')->schemaComponent('telegramActions', 'form');

        // همان تنظیمات ذخیره‌شده ← هر چهار تاپیک
        $page->callAction($button)->assertNotified('پیام آزمایشی به 4 تاپیک ارسال شد.');
        $this->assertSame([11, 12, 13, 14], array_column($this->sent('sendMessage'), 'message_thread_id'));

        // چتِ تایپ‌شده و ذخیره‌نشده ← فقط خودِ همان چت، بی‌تاپیک
        $page->set('data.telegram_chat_id', '-1009999999999')->callAction($button)->assertNotified('پیام آزمایشی ارسال شد.');
        $last = collect($this->sent('sendMessage'))->last();
        $this->assertSame('-1009999999999', (string) $last['chat_id']);
        $this->assertArrayNotHasKey('message_thread_id', $last);
        $this->assertCount(5, $this->sent('sendMessage'));
    }

    public function test_saving_a_form_opened_before_setchat_keeps_the_chat_the_bot_stored(): void
    {
        // ترتیبی که خودِ پنل می‌گوید: توکن و ادمین ذخیره ← /setchat در تلگرام ← برگرد و هشدار را روشن کن
        $this->actingAs(User::factory()->create());
        $page = Livewire::test(EditAppSetting::class, ['record' => AppSetting::current()->getRouteKey()])
            ->assertSet('data.telegram_chat_id', null);

        $this->on('getChatMember', ['ok' => true, 'result' => ['status' => 'administrator', 'can_manage_topics' => true]]);
        $this->poll($this->message('/setchat'));
        $this->assertSame((string) self::FORUM, AppSetting::current()->fresh()->telegram_chat_id);

        // دکمه‌ی تست در همان فرمِ کهنه: چتِ ذخیره‌شده و هر چهار تاپیک، نه «اول چت را پر کن»
        $button = TestAction::make('telegramTest')->schemaComponent('telegramActions', 'form');
        $page->callAction($button)->assertNotified('پیام آزمایشی به 4 تاپیک ارسال شد.');

        $page->set('data.telegram_enabled', true)->call('save')->assertHasNoFormErrors();

        $row = AppSetting::current()->fresh();
        $this->assertSame((string) self::FORUM, $row->telegram_chat_id);
        $this->assertTrue($row->telegram_enabled);
        $page->assertSet('data.telegram_chat_id', (string) self::FORUM); // فرم هم مقدارِ واقعی را نشان می‌دهد

        // هشدارِ روشن‌شده واقعاً به تاپیک می‌رسد
        TelegramSettings::flush();
        $this->critical('security');
        $this->assertSame(103, collect($this->sent('sendMessage'))->last()['message_thread_id']);

        // تغییرِ دستیِ واقعی همچنان ذخیره می‌شود
        $page->set('data.telegram_chat_id', '-1009999999999')->call('save')->assertHasNoFormErrors();
        $this->assertSame('-1009999999999', AppSetting::current()->fresh()->telegram_chat_id);
    }
}
