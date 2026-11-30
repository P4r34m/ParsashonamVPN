<?php

namespace App\Filament\Resources\AppSettings\Schemas;

use App\Models\AppSetting;
use App\Services\Panel\PanelException;
use App\Services\Panel\PasarGuardDriver;
use App\Services\Telegram\TelegramNotifier;
use App\Services\Telegram\TelegramSettings;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Cache;

class AppSettingForm
{
    private const GB = 1024 * 1024 * 1024;
    private const MB = 1024 * 1024;

    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            self::panelSection(),
            self::subscriptionSection(),
            self::renewalSection(),
            self::adRewardSection(),
            self::telegramSection(),
            self::appUpdateSection(),
            self::adsSection(),
            // «شناسه‌ی چرخش کانفیگ» عمداً دیگر در فرم نیست: اپ هرگز آن را نمی‌خواند (هر اجرا
            // فهرست را تازه می‌گیرد و چرخشِ کانفیگِ شخصی با sub_version خودکار است)، پس
            // فیلدی بود که مهم به نظر می‌رسید و هیچ کاری نمی‌کرد. ستونش در دیتابیس می‌ماند.
            self::noticeSection(),
        ]);
    }

    // ----------------------------------------------------- اتصال به پنل

    private static function panelSection(): Section
    {
        return Section::make('اتصال به پنل VPN (پاسارگارد)')
            ->description('همه‌ی مقادیر همین‌جا ذخیره می‌شوند؛ نیازی به ویرایش .env نیست. کلید API رمزنگاری‌شده در دیتابیس نگه داشته می‌شود.')
            ->columns(2)
            ->schema([
                Toggle::make('panel_enabled')
                    ->label('استفاده از پنل')
                    ->live()
                    ->helperText('تا وقتی خاموش است، اپ همان سرورهای دستیِ بخش «سرورها» را می‌گیرد.')
                    ->columnSpanFull(),

                TextInput::make('panel_base_url')
                    ->label('آدرس پنل')
                    ->placeholder('https://panel.example.com')
                    ->url()
                    // با هر کلید نه؛ فقط وقتی فیلد رها شد فهرست گروه‌ها تازه شود
                    ->live(onBlur: true),

                TextInput::make('panel_api_key')
                    ->label('کلید API')
                    ->password()
                    ->revealable()
                    ->placeholder('pg_key_…')
                    ->helperText('در پنل پاسارگارد: بخش API Keys ← ساخت کلید. توکن JWT هم پذیرفته می‌شود ولی منقضی می‌شود.')
                    ->live(onBlur: true),

                Actions::make([
                    Action::make('testPanel')
                        ->label('تست اتصال و خواندن گروه‌ها')
                        ->icon('heroicon-o-signal')
                        ->action(function (Get $get, Set $set): void {
                            [$url, $key] = [(string) $get('panel_base_url'), (string) $get('panel_api_key')];

                            if ($url === '' || $key === '') {
                                Notification::make()
                                    ->title('ابتدا آدرس پنل و کلید API را وارد کن.')
                                    ->warning()
                                    ->send();

                                return;
                            }

                            try {
                                $groups = (new PasarGuardDriver($url, $key))->listGroups();
                                Cache::put(self::groupsCacheKey($url, $key), $groups, 60);
                                if ($groups !== []) {
                                    $set('panel_group_ids', self::visibleGroupIds($get('panel_group_ids'), $groups));
                                }
                                $message = $groups === [] ? 'اتصال برقرار شد، ولی هیچ گروهی پیدا نشد.'
                                    : 'اتصال برقرار است — ' . count($groups) . ' گروه پیدا شد.';
                                Notification::make()->title($message)->success()->send();
                            } catch (PanelException $e) {
                                Notification::make()
                                    ->title('اتصال ناموفق')
                                    ->body($e->getMessage())
                                    ->danger()
                                    ->send();
                            } catch (\Throwable $e) {
                                Notification::make()
                                    ->title('اتصال ناموفق')
                                    ->body('پنل پاسخ نداد. آدرس را بررسی کن.')
                                    ->danger()
                                    ->send();
                            }
                        }),
                ])->columnSpanFull(),

                CheckboxList::make('panel_group_ids')
                    ->label('گروه‌های کاربر جدید')
                    ->helperText('فهرست زنده از خودِ پنل خوانده می‌شود. اگر خالی است، آدرس و کلید را وارد کن و روی «تست اتصال» بزن.')
                    ->options(fn (Get $get): array => self::panelGroups($get))
                    ->afterStateHydrated(function (CheckboxList $component, Get $get, $state): void {
                        $groups = self::panelGroups($get);
                        if ($groups !== []) {
                            $component->state(self::visibleGroupIds($state, $groups));
                        }
                    })
                    // بدون گروه، پاسارگارد ساخت کاربر را رد می‌کند
                    ->required(fn (Get $get): bool => (bool) $get('panel_enabled'))
                    ->minItems(fn (Get $get): int => $get('panel_enabled') ? 1 : 0)
                    ->validationMessages(['required' => 'وقتی پنل روشن است، دست‌کم یک گروه انتخاب کن.'])
                    ->columns(3)
                    ->columnSpanFull(),

                Toggle::make('panel_sync_groups')
                    ->label('اعمال گروه‌های انتخاب‌شده روی کاربران قبلی اپ')
                    ->helperText('با بررسی بعدی اشتراک هر دستگاه، عضویت گروه آن کاربر در پاسارگارد با انتخاب بالا جایگزین می‌شود.')
                    ->columnSpanFull(),

                Toggle::make('public_servers_with_panel')
                    ->label('کانفیگ‌های عمومی هم کنار کانفیگ شخصی بمانند')
                    ->helperText('سرورهای بخش «سرورها» به‌عنوان «عمومی» در فهرستِ همه، کنار کانفیگ شخصیِ پنل، دیده می‌شوند.')
                    ->live()
                    ->columnSpanFull(),

                Toggle::make('public_servers_when_exhausted')
                    ->label('وقتی حجم شخصی تمام شد هم عمومی‌ها در دسترس بمانند')
                    ->helperText('خاموش: کاربرِ بی‌حجم (یا با اشتراکِ غیرفعال) هیچ سروری نمی‌گیرد تا تبلیغ ببیند. روشن: فقط به عمومی‌ها وصل می‌شود.')
                    ->visible(fn (Get $get): bool => (bool) $get('public_servers_with_panel'))
                    ->columnSpanFull(),
            ]);
    }

    /**
     * گروه‌ها را با همان آدرس و کلیدی که الان در فرم است (حتی ذخیره‌نشده) می‌خواند.
     * نتیجه ۶۰ ثانیه کش می‌شود، چون این تابع با هر بار رندر فرم اجرا می‌شود.
     *
     * @return array<int,string>
     */
    private static function panelGroups(Get $get): array
    {
        $url = (string) $get('panel_base_url');
        $key = (string) $get('panel_api_key');
        if ($url === '' || $key === '') {
            return [];
        }

        try {
            return Cache::remember(self::groupsCacheKey($url, $key), 60,
                fn (): array => (new PasarGuardDriver($url, $key))->listGroups());
        } catch (PanelException) {
            return [];
        }
    }

    private static function visibleGroupIds(?array $selected, array $groups): array
    {
        return array_values(array_intersect($selected ?? [], array_keys($groups)));
    }

    private static function groupsCacheKey(string $url, string $key): string
    {
        // خودِ کلید در نام کش نمی‌آید
        return 'panel_groups:' . sha1($url . '|' . $key);
    }

    // ----------------------------------------------- اشتراک کاربر جدید

    private static function subscriptionSection(): Section
    {
        return Section::make('اشتراک پیش‌فرض کاربر جدید')
            ->description('هر دستگاهِ تازه با این مقادیر روی پنل ساخته می‌شود.')
            ->columns(3)
            ->schema([
                self::gigabytes('panel_default_quota_bytes', 'حجم اولیه (گیگابایت)')
                    ->helperText('صفر یعنی نامحدود.'),

                TextInput::make('panel_default_period_days')
                    ->label('مدت اشتراک (روز)')
                    ->numeric()
                    ->minValue(0)
                    ->default(30)
                    ->helperText('صفر یعنی بی‌انقضا.'),

                Toggle::make('panel_start_on_first_use')
                    ->label('شروع مدت از اولین اتصال')
                    ->helperText('کاربر روی پنل on_hold ساخته می‌شود؛ شمارش از اولین اتصال واقعی شروع می‌شود، نه از نصب.')
                    ->inline(false),
            ]);
    }

    // ------------------------------------------------------------ تمدید

    private static function renewalSection(): Section
    {
        return Section::make('تمدید')
            ->columns(3)
            ->schema([
                Toggle::make('panel_renew_on_open')
                    ->label('تمدید خودکار هنگام باز شدن اپ')
                    ->helperText('وقتی مدت تمام شده باشد و کاربر اپ را باز کند.')
                    ->inline(false),

                Toggle::make('panel_rotate_on_renew')
                    ->label('چرخش لینک پیش از تمدید')
                    ->helperText('UUIDها عوض می‌شوند تا کانفیگ‌هایی که کاربر پخش کرده از کار بیفتند.')
                    ->inline(false),

                Toggle::make('panel_reset_usage_on_renew')
                    ->label('صفر کردن مصرف در تمدید')
                    ->helperText('خاموش باشد، حجم تازه روی باقی‌مانده اضافه می‌شود.')
                    ->inline(false),
            ]);
    }

    // ------------------------------------------------------ پاداش تبلیغ

    private static function adRewardSection(): Section
    {
        return Section::make('پاداش تبلیغ جایزه‌دار')
            ->description('حجم فقط پس از تأییدِ امضاشده‌ی گوگل (AdMob SSV) اضافه می‌شود، نه با ادعای اپ.')
            ->columns(2)
            ->schema([
                TextInput::make('ad_reward_bytes')
                    ->label('حجم هر تبلیغ (مگابایت)')
                    ->numeric()
                    ->minValue(0)
                    ->formatStateUsing(fn ($state) => $state === null ? null : (int) round(((int) $state) / self::MB))
                    ->dehydrateStateUsing(fn ($state) => (int) round(((float) $state) * self::MB)),

                TextInput::make('ad_daily_cap')
                    ->label('سقف تبلیغ در روز برای هر کاربر')
                    ->numeric()
                    ->minValue(0)
                    ->helperText('ترمزِ سوءاستفاده؛ صفر یعنی بی‌سقف.'),
            ]);
    }

    // ------------------------------------------------- بخش‌های قبلی

    // ----------------------------------------------------- اعلان تلگرام

    private static function telegramSection(): Section
    {
        $managed = fn (): bool => TelegramSettings::load()->managed;

        return Section::make('اعلان تلگرام به ادمین')
            ->description(fn (): string => $managed()
                ? 'اعلان‌ها را FreeV2RayBot به گروه و تاپیک زیر می‌فرستد.'
                : 'خطاهای مهم سرور، خطاهای اپ، هجوم‌های امنیتی و پاداش‌های تبلیغیِ نامعلوم به این چت می‌آید؛ در گروهِ تاپیک‌دار هر دسته در تاپیک «APP | …» خودش. برای ربات مشترکِ دارای وب‌هوک، شناسهٔ ادمین‌ها را خالی بگذار و گروه و تاپیک مقصد را دستی انتخاب کن. برای ربات اختصاصی، توکن و شناسهٔ خودت را ذخیره کن و در گروه /setchat بفرست. تکرارها خلاصه می‌شوند و راز‌ها (توکن، کلید پنل، لینک کانفیگ) هرگز فرستاده نمی‌شوند.')
            ->columns(2)
            ->schema([
                Toggle::make('telegram_enabled')
                    ->label('ارسال هشدار')
                    ->helperText(fn (): string => $managed()
                        ? 'با پیام آزمایشی، دریافت اعلان در تاپیک مقصد را بررسی کن.'
                        : 'اول چت را با /setchat تنظیم و با «پیام آزمایشی» تست کن، بعد روشن کن. دستورهای بات به این کلید وابسته نیستند.')
                    ->columnSpanFull(),

                TextInput::make('telegram_bot_token')
                    ->hidden($managed)
                    ->label('توکن بات')
                    ->password()
                    ->revealable()
                    ->placeholder(fn (?AppSetting $record) => filled(rescue(fn () => $record?->telegram_bot_token, null, false))
                        ? '•••••• ذخیره شده — خالی بگذاری، همان می‌ماند'
                        : '123456789:AA…')
                    ->helperText('از @BotFather بگیر. مقدار ذخیره‌شده هیچ‌وقت به مرورگر فرستاده نمی‌شود.')
                    // مقدار ذخیره‌شده هرگز در فرم بارگذاری نمی‌شود
                    ->formatStateUsing(fn () => null)
                    // خالی = دست نزن (نه اینکه با رشته‌ی خالی پاک شود)
                    ->dehydrated(fn (?string $state) => filled($state))
                    ->rule('regex:/^\d{5,}:[A-Za-z0-9_\-]{20,}$/')
                    ->validationMessages(['regex' => 'قالب توکن درست نیست؛ باید شبیه 123456789:AA… باشد.']),

                TextInput::make('telegram_admin_ids')
                    ->hidden($managed)
                    ->label('شناسه‌ی عددی ادمین‌ها (لازم برای دستورهای بات)')
                    ->placeholder('123456789, 987654321')
                    ->helperText('بات فقط به همین شناسه‌ها جواب می‌دهد و بقیه را کاملاً نادیده می‌گیرد؛ خالی = به هیچ‌کس جواب نمی‌دهد. چندتا را با کاما یا فاصله جدا کن. شناسه‌ی خودت را از @userinfobot بگیر. در گروه «ناشناس» (Remain anonymous) نباش، وگرنه بات تو را نمی‌شناسد.')
                    ->rule('regex:/^[\d۰-۹٠-٩\s,،;]*$/u')
                    ->validationMessages(['regex' => 'فقط شناسه‌ی عددی، جداشده با کاما یا فاصله.'])
                    // «۱۲۳،۴۵۶» ← «123, 456»: دقیقاً همان چیزی که بات می‌خواند ذخیره شود
                    ->dehydrateStateUsing(fn (?string $state) => ($ids = TelegramSettings::parseAdminIds($state)) === [] ? null : implode(', ', $ids)),

                TextInput::make('telegram_chat_id')
                    ->hidden($managed)
                    ->label('شناسه‌ی چت')
                    ->placeholder('-1001234567890')
                    ->helperText('لازم نیست دستی پر کنی: در گروه یا چت خصوصیِ مقصد، دستور /setchat را برای بات بفرست تا خودکار پر شود (و در گروهِ تاپیک‌دار، تاپیک‌ها ساخته شوند). دستی: عدد کاربر، یا -100… برای گروه.')
                    ->rule('regex:/^-?\d{5,}$/')
                    // این ستون را بات هم می‌نویسد (/setchat)، معمولاً وقتی همین فرم باز است.
                    // فقط وقتی ادمین واقعاً عوضش کرده ذخیره شود؛ وگرنه ذخیره‌ی فرم مقدار کهنه
                    // (معمولاً خالی) را روی چتِ بات می‌نوشت و هشدارها بی‌صدا قطع می‌شد.
                    ->dehydrated(fn (mixed $state, Get $get): bool => (string) $state !== (string) $get('telegram_chat_id_loaded')),

                TextInput::make('telegram_thread_id')
                    ->hidden($managed)
                    ->label('شناسهٔ تاپیک اعلان (ربات مشترک)')
                    ->helperText('برای ارسال با ربات فعلی، آن را به گروه اضافه کن، شناسهٔ گروه و تاپیک را وارد کن و شناسهٔ ادمین‌ها را خالی بگذار. در این حالت دریافت پیام‌ها همچنان با ربات فعلی است.')
                    ->rule('regex:/^[1-9][0-9]{0,15}$/')
                    ->maxLength(16)
                    ->dehydrated(fn (mixed $state, Get $get): bool => (string) $state !== (string) $get('telegram_thread_id_loaded')),
                \Filament\Forms\Components\Hidden::make('telegram_thread_id_loaded')
                    ->formatStateUsing(fn (?AppSetting $record) => $record?->telegram_thread_id)
                    ->dehydrated(false),

                // مقدارِ شناسه‌ی چت در لحظه‌ی باز شدن فرم؛ فقط برای مقایسه، هرگز ذخیره نمی‌شود
                \Filament\Forms\Components\Hidden::make('telegram_chat_id_loaded')
                    ->formatStateUsing(fn (?AppSetting $record) => $record?->telegram_chat_id)
                    ->dehydrated(false),

                // تاپیک‌ها را فقط خودِ بات می‌سازد (/setchat، /topics)؛ اینجا فقط نمایش
                TextEntry::make('telegram_managed_chat_id')
                    ->label('گروه مقصد در FreeV2RayBot')
                    ->visible($managed)
                    ->state(fn () => TelegramSettings::load()->managedChatId),

                TextEntry::make('telegram_managed_thread_id')
                    ->label('تاپیک مقصد در FreeV2RayBot')
                    ->visible($managed)
                    ->state(fn () => TelegramSettings::load()->managedThreadId),

                TextEntry::make('telegram_topics_view')
                    ->hidden($managed)
                    ->label('تاپیک‌های بات')
                    ->state(function (?AppSetting $record): array {
                        $threads = \App\Services\Telegram\TelegramTopics::forChat(
                            rescue(fn () => $record?->telegram_topics, null, false),
                            $record?->telegram_chat_id,
                        );

                        if ($threads === []) {
                            return [filled($record?->telegram_thread_id)
                                ? 'تاپیک انتخاب‌شده: #' . $record->telegram_thread_id
                                : 'هنوز تاپیکی نیست؛ هشدارها در خودِ چت می‌آیند. برای تاپیک‌های جدا، در یک گروهِ تاپیک‌دار (Topics روشن) به بات /setchat بفرست.'];
                        }

                        $lines = [];
                        foreach (\App\Services\Telegram\TelegramTopics::CATEGORIES as $category => $meta) {
                            $lines[] = $meta['name'] . ' — ' . (isset($threads[$category])
                                ? '#' . $threads[$category]
                                : 'ساخته نشده (در بات /topics را بفرست)');
                        }

                        return $lines;
                    })
                    ->listWithLineBreaks()
                    ->columnSpanFull(),

                Select::make('telegram_min_level')
                    ->label('حداقل شدت')
                    ->options([
                        'warning'  => 'هشدار و بالاتر (پرحرف)',
                        'error'    => 'خطا و بالاتر (پیشنهادی)',
                        'critical' => 'فقط بحرانی',
                    ])
                    ->default('error')
                    ->selectablePlaceholder(false),

                Toggle::make('telegram_report_clients')
                    ->label('خطاهای گزارش‌شده از اپ هم بیاید')
                    ->default(true)
                    ->inline(false),

                TextInput::make('telegram_api_base')
                    ->hidden($managed)
                    ->label('آدرس API تلگرام (اختیاری)')
                    ->placeholder('https://api.telegram.org')
                    ->url()
                    ->helperText('فقط اگر سرور به api.telegram.org دسترسی ندارد: آدرس یک رله (مثلاً Cloudflare Worker).')
                    ->columnSpanFull(),

                TextEntry::make('telegram_status')
                    ->label('وضعیت آخرین ارسال')
                    ->state(function (?AppSetting $record): string {
                        if ($record?->telegram_last_error) {
                            // خطاهای قدیمی‌تر ممکن است پیش از پاک‌سازی ذخیره شده باشند
                            return '❌ ' . \App\Services\Telegram\TelegramFormatter::redact($record->telegram_last_error);
                        }

                        return $record?->telegram_last_ok_at
                            ? '✅ موفق — ' . $record->telegram_last_ok_at->diffForHumans()
                            : 'هنوز پیامی فرستاده نشده.';
                    })
                    ->columnSpanFull(),

                TextEntry::make('telegram_bot_status')
                    ->label('وضعیت بات (دریافت دستورها)')
                    ->state(function (?AppSetting $record): string {
                        if (TelegramSettings::load()->managed) {
                            return 'اعلان‌ها در صف FreeV2RayBot قرار می‌گیرند و ربات مشترک آن‌ها را دریافت می‌کند.';
                        }
                        if (blank(rescue(fn () => $record?->telegram_bot_token, null, false))) {
                            return 'خاموش — توکن بات را وارد و ذخیره کن.';
                        }
                        if (TelegramSettings::parseAdminIds($record?->telegram_admin_ids) === []) {
                            return 'فقط ارسال اعلان — این پنل دستورهای تلگرام را دریافت نمی‌کند.';
                        }

                        // telegram:poll هر دقیقه از زمان‌بند اجرا می‌شود و این دو را می‌نویسد
                        $seen = rescue(fn () => Cache::get('tg:poll:seen'), null, false);
                        $error = rescue(fn () => Cache::get('tg:poll:error'), null, false);
                        if (! is_numeric($seen)) {
                            return 'هنوز اجرا نشده — روی سرور cron «* * * * * php artisan schedule:run» لازم است.';
                        }
                        $ago = \Illuminate\Support\Carbon::createFromTimestamp((int) $seen)->diffForHumans();

                        return filled($error) ? "❌ {$error} ({$ago})" : "✅ فعال — آخرین دریافت {$ago}";
                    })
                    ->columnSpanFull(),

                Actions::make([
                    Action::make('telegramTest')
                        ->label('ارسال پیام آزمایشی')
                        ->icon('heroicon-o-paper-airplane')
                        ->action(function (Get $get): void {
                            // اگر فرم همان تنظیماتِ ذخیره‌شده است: به همه‌ی تاپیک‌های ساخته‌شده (یا
                            // خودِ چت اگر تاپیکی نیست)، از همان مسیرِ هشدار واقعی. اگر پیش از ذخیره
                            // عوض شده: فقط خودِ چتِ فرم، بی‌تاپیک — تاپیک‌ها مالِ چتِ ذخیره‌شده‌اند.
                            // توکن از مقدارِ ذخیره‌شده می‌آید، چون هرگز در فرم بارگذاری نمی‌شود.
                            TelegramSettings::flush();
                            $saved = TelegramSettings::load();

                            $notifier = app(TelegramNotifier::class);
                            if ($saved->managed) {
                                $result = $notifier->testSaved('پیام آزمایشی از پنل ادمین.');
                                if (array_filter($result)) {
                                    Notification::make()->title('ثبت پیام آزمایشی در صف ناموفق بود.')->danger()->send();
                                } else {
                                    Notification::make()->title('پیام آزمایشی در صف ارسال FreeV2RayBot قرار گرفت.')->success()->send();
                                }

                                return;
                            }

                            $token = filled($get('telegram_bot_token')) ? (string) $get('telegram_bot_token') : (string) $saved->token;
                            // فیلدِ دست‌نخورده یعنی «همان ذخیره‌شده» — شاید بات بعد از باز شدن فرم
                            // با /setchat عوضش کرده؛ همان منطقِ ذخیره‌ی فرم
                            $typed = (string) $get('telegram_chat_id');
                            $chatId = $typed === (string) $get('telegram_chat_id_loaded') ? (string) $saved->chatId : $typed;
                            $apiBase = rtrim((string) ($get('telegram_api_base') ?: config('telegram.api_base')), '/');

                            if ($token === '' || $chatId === '') {
                                Notification::make()->title('اول توکن و شناسه‌ی چت را پر کن (یا در چت مقصد /setchat را به بات بفرست).')->warning()->send();

                                return;
                            }

                            $thread = (string) $get('telegram_thread_id');
                            // وضعیتِ «آخرین ارسال» فقط وقتی ثبت می‌شود که تستِ همان تنظیماتِ ذخیره‌شده باشد
                            $results = $token === (string) $saved->token && $chatId === (string) $saved->chatId && $apiBase === $saved->apiBase && $thread === (string) $saved->threadId
                                ? $notifier->testSaved('پیام آزمایشی از پنل ادمین.')
                                : ['چت' => $notifier->sendTest($token, $chatId, $thread ?: null, $apiBase, 'پیام آزمایشی از پنل ادمین (تنظیمات ذخیره‌نشده).')];

                            $failed = array_filter($results);
                            if ($failed === []) {
                                Notification::make()
                                    ->title(count($results) > 1 ? 'پیام آزمایشی به ' . count($results) . ' تاپیک ارسال شد.' : 'پیام آزمایشی ارسال شد.')
                                    ->success()
                                    ->send();

                                return;
                            }

                            Notification::make()
                                ->title('ارسال ناموفق بود')
                                ->body(implode(' | ', array_map(fn ($label, $error) => "{$label}: {$error}", array_keys($failed), $failed)))
                                ->danger()
                                ->persistent()
                                ->send();
                        }),
                ])->key('telegramActions')->columnSpanFull(),
            ]);
    }

    private static function appUpdateSection(): Section
    {
        return Section::make('بروزرسانی اپ')
            ->columns(2)
            ->collapsed()
            ->schema([
                TextInput::make('min_version')->label('حداقل نسخه‌ی مجاز')->required()->default('1.0.0'),
                TextInput::make('latest_version')->label('آخرین نسخه')->required()->default('1.0.0'),
                Toggle::make('force_update')->label('اجبار به نصب آخرین نسخه')->inline(false),
                TextInput::make('update_url')->label('لینک مستقیم HTTPS فایل APK')->url()->helperText('لینک باید خود فایل APK را برگرداند.'),
            ]);
    }

    private static function adsSection(): Section
    {
        return Section::make('تبلیغات (AdMob)')
            ->columns(2)
            ->collapsed()
            ->schema([
                Toggle::make('ads_enabled')->label('تبلیغات فعال')->inline(false)->columnSpanFull(),
                TextInput::make('admob_banner_id')->label('شناسه‌ی بنر'),
                TextInput::make('admob_interstitial_id')->label('شناسه‌ی میان‌صفحه‌ای'),
                TextInput::make('admob_rewarded_id')->label('شناسه‌ی جایزه‌دار'),
            ]);
    }

    private static function noticeSection(): Section
    {
        return Section::make('اطلاع‌رسانی و نگهداری')
            ->columns(2)
            ->collapsed()
            ->schema([
                Toggle::make('announcement_enabled')->label('نمایش اطلاعیه')->inline(false),
                Toggle::make('maintenance_mode')->label('حالت نگهداری')->inline(false),
                Textarea::make('announcement')->label('متن اطلاعیه')->columnSpanFull(),
                TextInput::make('announcement_image_url')->label('لینک عکس اطلاعیه')
                    ->placeholder('https://example.com/banner.jpg')
                    ->helperText('اختیاری است. لینک مستقیم HTTPS عکس را وارد کنید.')
                    ->rule('url:https')->maxLength(2048)->columnSpanFull(),
                Toggle::make('entry_banner_enabled')->label('نمایش بنر هنگام ورود')->inline(false)->columnSpanFull(),
                Textarea::make('entry_banner_text')->label('متن بنر هنگام ورود')->columnSpanFull(),
                TextInput::make('entry_banner_image_url')->label('لینک عکس بنر هنگام ورود')
                    ->placeholder('https://example.com/welcome.jpg')
                    ->rule('url:https')->maxLength(2048)->columnSpanFull(),
                TextInput::make('maintenance_message')->label('پیام حالت نگهداری')->columnSpanFull(),
            ]);
    }

    /** فیلدی که در دیتابیس بایت است ولی ادمین گیگابایت می‌بیند و وارد می‌کند. */
    private static function gigabytes(string $name, string $label): TextInput
    {
        return TextInput::make($name)
            ->label($label)
            ->numeric()
            ->minValue(0)
            ->step(0.5)
            ->formatStateUsing(fn ($state) => $state === null ? null : round(((int) $state) / self::GB, 2))
            ->dehydrateStateUsing(fn ($state) => (int) round(((float) $state) * self::GB));
    }
}
