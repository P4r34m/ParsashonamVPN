<?php

namespace App\Filament\Resources\Servers\Pages;

use App\Filament\Resources\Servers\ServerResource;
use App\Models\AppSetting;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;

class ListServers extends ListRecords
{
    protected static string $resource = ServerResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),

            // چرخش کانفیگ‌ها: کش و زیرمجموعه‌های کلاینت را باطل می‌کند.
            Action::make('rotate')
                ->label('چرخش کانفیگ‌ها')
                ->icon('heroicon-o-arrow-path')
                ->color('warning')
                ->requiresConfirmation()
                ->action(function () {
                    $s = AppSetting::current();
                    $s->increment('config_rotation_id');
                    Notification::make()
                        ->title("چرخش انجام شد → rotation_id={$s->config_rotation_id}")
                        ->success()
                        ->send();
                }),
        ];
    }
}
