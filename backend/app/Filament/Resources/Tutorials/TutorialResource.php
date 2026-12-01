<?php

namespace App\Filament\Resources\Tutorials;

use App\Filament\Resources\Tutorials\Pages\ManageTutorials;
use App\Models\Tutorial;
use App\Models\TutorialCategory;
use App\Services\Admin\TutorialsResource;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class TutorialResource extends Resource
{
    protected static ?string $model = Tutorial::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPlayCircle;

    protected static ?string $modelLabel = 'آموزش';

    protected static ?string $pluralModelLabel = 'آموزش‌ها';

    protected static ?string $recordTitleAttribute = 'title';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('title')->label('عنوان آموزش')->required()->maxLength(160)->columnSpanFull(),
            Select::make('category_id')->label('دستهٔ آموزش')->placeholder('سطح اصلی')->searchable()
                ->options(fn () => TutorialCategory::choices()),
            Select::make('source')->label('منبع ویدیو')->options(['url' => 'لینک مستقیم', 'file' => 'بارگذاری فایل'])
                ->default('url')->required()->live()->columnSpanFull(),
            TextInput::make('video_url')->label('لینک مستقیم HTTPS ویدیو')->url()->rules(['url:https'])
                ->maxLength(2048)->required()->visible(fn (Get $get) => $get('source') === 'url')->columnSpanFull(),
            FileUpload::make('video')->label('فایل MP4 (تا ۲۰ مگابایت)')->disk('local')->storeFiles(false)
                ->acceptedFileTypes(['video/mp4'])->maxSize(TutorialsResource::MAX_VIDEO_KIB)
                ->visible(fn (Get $get) => $get('source') === 'file')->columnSpanFull()
                ->required(fn (?Tutorial $record) => ! $record?->video_file)
                ->helperText(fn (?Tutorial $record) => $record?->video_file ? 'برای نگه داشتن ویدیوی فعلی، این قسمت را خالی بگذارید.' : null),
            TextInput::make('sort_order')->label('ترتیب نمایش')->default(0)->integer()->minValue(0)->maxValue(2147483647)->required(),
            Toggle::make('is_published')->label('منتشر شده')->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('title')->label('عنوان آموزش')->searchable(),
            TextColumn::make('category.title')->label('دستهٔ آموزش')->placeholder('سطح اصلی'),
            TextColumn::make('sort_order')->label('ترتیب نمایش')->sortable(),
            IconColumn::make('is_published')->label('منتشر شده')->boolean(),
        ])->defaultSort('sort_order')->recordActions([
            EditAction::make()
                ->mutateRecordDataUsing(fn (array $data, Tutorial $record) => $data + [
                    'source' => $record->video_file ? 'file' : 'url',
                    'video_url' => $record->external_url,
                ])
                ->using(fn (Tutorial $record, array $data) => TutorialsResource::save($data, $record->id)),
            DeleteAction::make()->using(function (Tutorial $record) {
                TutorialsResource::delete($record->id);

                return true;
            }),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageTutorials::route('/')];
    }
}
