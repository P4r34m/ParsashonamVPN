<?php

namespace App\Filament\Resources\TutorialCategories;

use App\Filament\Resources\TutorialCategories\Pages\ManageTutorialCategories;
use App\Models\TutorialCategory;
use App\Services\Admin\TutorialCategories;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class TutorialCategoryResource extends Resource
{
    protected static ?string $model = TutorialCategory::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFolder;

    protected static ?string $modelLabel = 'دستهٔ آموزش';

    protected static ?string $pluralModelLabel = 'دسته‌های آموزش';

    protected static ?string $recordTitleAttribute = 'title';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('title')->label('نام دسته')->required()->maxLength(160),
            Select::make('parent_id')->label('دستهٔ بالادست')->placeholder('سطح اصلی')->searchable()
                ->options(fn (?TutorialCategory $record) => TutorialCategory::choices($record?->id)),
            TextInput::make('sort_order')->label('ترتیب نمایش')->default(0)->integer()->minValue(0)->maxValue(2147483647)->required(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('title')->label('نام دسته')->searchable(),
            TextColumn::make('parent.title')->label('دستهٔ بالادست')->placeholder('سطح اصلی'),
            TextColumn::make('sort_order')->label('ترتیب نمایش')->sortable(),
        ])->defaultSort('sort_order')->recordActions([
            EditAction::make()->using(fn (TutorialCategory $record, array $data) => TutorialCategories::save($data, $record->id)),
            DeleteAction::make()->using(fn (TutorialCategory $record) => TutorialCategories::delete($record->id))
                ->failureNotificationTitle('ابتدا آموزش‌ها و زیردسته‌های این دسته را منتقل یا حذف کنید.'),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageTutorialCategories::route('/')];
    }
}
