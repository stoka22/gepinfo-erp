<?php

namespace App\Filament\Resources\ShiftPatternResource\Pages;

use App\Filament\Resources\ShiftPatternResource;
use Filament\Resources\Pages\EditRecord;

class EditShiftPattern extends EditRecord
{
    protected static string $resource = ShiftPatternResource::class;

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('index');
    }
}
