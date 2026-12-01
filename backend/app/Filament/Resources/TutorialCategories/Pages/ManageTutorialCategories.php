<?php

namespace App\Filament\Resources\TutorialCategories\Pages;

use App\Filament\Resources\TutorialCategories\TutorialCategoryResource;
use App\Services\Admin\TutorialCategories;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageTutorialCategories extends ManageRecords
{
    protected static string $resource = TutorialCategoryResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('افزودن دسته')->using(fn (array $data) => TutorialCategories::save($data))];
    }
}
