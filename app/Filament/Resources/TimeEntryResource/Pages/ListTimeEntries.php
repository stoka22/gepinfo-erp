<?php

namespace App\Filament\Resources\TimeEntryResource\Pages;

use App\Filament\Resources\TimeEntryResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListTimeEntries extends ListRecords
{
    protected static string $resource = TimeEntryResource::class;

    // A szülő ListRecords ezt a tulajdonságot #[Url]-ként deklarálja, ami minden aktív
    // szűrőt (belső mezőnevekkel, pl. tableFilters[only_needs_review][isActive]=1) kiír a
    // böngésző címsorába -- itt, attribútum nélkül újradeklarálva ez megszűnik, a szűrő-állapot
    // helyette a TimeEntryTable::persistFiltersInSession() miatt a session-ben marad.
    public ?array $tableFilters = null;

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('calendar')
                ->label('Naptár nézet')
                ->icon('heroicon-o-calendar')
                ->color('gray')
                ->url(fn () => static::getResource()::getUrl('calendar')),
            Actions\CreateAction::make()->label('Új bejegyzés'),
        ];
    }
}
