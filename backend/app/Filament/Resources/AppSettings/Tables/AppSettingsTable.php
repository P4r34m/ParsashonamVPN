<?php

namespace App\Filament\Resources\AppSettings\Tables;

use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class AppSettingsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('min_version')
                    ->searchable(),
                TextColumn::make('latest_version')
                    ->searchable(),
                IconColumn::make('force_update')
                    ->boolean(),
                TextColumn::make('update_url')
                    ->searchable(),
                TextColumn::make('admob_banner_id')
                    ->searchable(),
                TextColumn::make('admob_interstitial_id')
                    ->searchable(),
                TextColumn::make('admob_rewarded_id')
                    ->searchable(),
                IconColumn::make('ads_enabled')
                    ->boolean(),
                IconColumn::make('announcement_enabled')
                    ->boolean(),
                IconColumn::make('maintenance_mode')
                    ->boolean(),
                TextColumn::make('maintenance_message')
                    ->searchable(),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('config_rotation_id')
                    ->numeric()
                    ->sortable(),
            ])
            ->filters([
                //
            ])
            ->recordActions([
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
