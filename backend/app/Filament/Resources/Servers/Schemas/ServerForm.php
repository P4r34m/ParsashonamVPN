<?php

namespace App\Filament\Resources\Servers\Schemas;

use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Schema;

class ServerForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                // مهم‌ترین (و تنها) فیلد ضروری: بقیه از روی همین لینک استخراج می‌شوند.
                Textarea::make('config')
                    ->label('کانفیگ (URI کامل)')
                    ->placeholder('vless://... یا vmess://... یا trojan://... یا ss://...')
                    ->helperText('کافی است همین لینک را بچسبانی: پروتکل، هاست و پورت خودکار از آن استخراج می‌شوند. در دیتابیس رمزنگاری‌شده ذخیره می‌شود و فقط رمزنگاری‌شده به اپ می‌رسد.')
                    ->rows(4)
                    ->required()
                    ->columnSpanFull(),

                TextInput::make('name')
                    ->label('نام نمایشی')
                    ->placeholder('Germany #1')
                    ->helperText('خالی بگذاری، از نام داخل خود لینک (#remark) برداشته می‌شود.'),

                TextInput::make('country_code')
                    ->label('کد کشور (ISO-2)')
                    ->placeholder('DE')
                    ->maxLength(2)
                    ->helperText('برای نمایش پرچم در اپ'),

                TextInput::make('country_name')
                    ->label('نام کشور')
                    ->placeholder('Germany'),

                Select::make('protocol')
                    ->label('پروتکل')
                    ->options([
                        'vless'       => 'VLESS',
                        'vmess'       => 'VMess',
                        'trojan'      => 'Trojan',
                        'shadowsocks' => 'Shadowsocks',
                    ])
                    ->default('vless')
                    ->helperText('هنگام ذخیره از روی خود لینک تصحیح می‌شود.'),

                TextInput::make('host')
                    ->label('هاست')
                    ->disabled()
                    ->dehydrated(false)
                    ->helperText('خودکار از روی کانفیگ پر می‌شود.'),

                TextInput::make('port')
                    ->label('پورت')
                    ->numeric()
                    ->disabled()
                    ->dehydrated(false)
                    ->helperText('خودکار از روی کانفیگ پر می‌شود.'),

                Toggle::make('is_active')
                    ->label('فعال')
                    ->default(true),

                Toggle::make('is_premium')
                    ->label('پرمیوم (نیازمند تبلیغ جایزه‌دار)')
                    ->default(false),

                TextInput::make('sort_order')
                    ->label('ترتیب')
                    ->numeric()
                    ->default(0)
                    ->required(),

                TextInput::make('note')
                    ->label('یادداشت'),
            ]);
    }
}
