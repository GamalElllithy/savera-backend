<?php

namespace App\Filament\Resources\WorldResource\Pages;

use App\Filament\Resources\WorldResource;
use Filament\Resources\Pages\EditRecord;

class EditWorld extends EditRecord
{
    use GuardsWorldPublishing;

    protected static string $resource = WorldResource::class;

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $this->guardWorldPublishing($data, $this->record);

        return $data;
    }
}
