<?php

namespace App\Filament\Resources\Tutorials\Pages;

use App\Filament\Resources\Tutorials\TutorialResource;
use App\Services\Admin\TutorialsResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageTutorials extends ManageRecords
{
    protected static string $resource = TutorialResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('افزودن آموزش')->using(fn (array $data) => TutorialsResource::save($data))];
    }
}
