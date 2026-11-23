<?php

namespace App\Filament\Resources\AppSettings\Pages;

use App\Filament\Resources\AppSettings\AppSettingResource;
use App\Services\Telegram\TelegramSettings;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditAppSetting extends EditRecord
{
    protected static string $resource = AppSettingResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }

    protected function afterSave(): void
    {
        // memo استاتیک تنظیمات تلگرام را باطل کن تا همین پروسه مقدار تازه را ببیند
        TelegramSettings::flush();

        // شناسه‌ی چت را بات هم می‌نویسد (/setchat)؛ اگر فرم دست‌نخورده ذخیره شد، مقدارِ بات
        // در دیتابیس ماند — فرمِ باز هم همان را نشان دهد و مبنای مقایسه‌ی بعدی شود
        $this->refreshFormData(['telegram_chat_id', 'telegram_chat_id_loaded']);
    }
}
