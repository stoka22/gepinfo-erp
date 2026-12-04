<?php
// app/Filament/Widgets/TodayPresenceSegmentsTable.php

namespace App\Filament\Widgets;

use App\Enums\TimeEntryType;
use App\Models\Company;
use App\Models\TimeEntry;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;
use Illuminate\Database\Eloquent\Builder;

class TodayPresenceSegmentsTable extends BaseWidget
{
    protected static ?string $heading = 'Mai ki- és bejelentkezések (összes dolgozó)';
    protected static ?int $sort = -8;
    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => $this->queryToday())
            ->columns([
                Tables\Columns\TextColumn::make('employee.name')->label('Dolgozó')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('start_time')->label('Belépés')->time('H:i')->sortable(),
                Tables\Columns\TextColumn::make('end_time')->label('Kilépés')->time('H:i')->sortable(),
                Tables\Columns\TextColumn::make('entry_method')
                    ->label('Jelleg')
                    ->formatStateUsing(fn ($state) => $state === 'card' ? 'Kártya' : 'Irodai'),
                Tables\Columns\TextColumn::make('hours')->label('Órák')->numeric(2),
            ])
            ->emptyStateHeading('Ma még nincs rögzített be- vagy kilépés')
            ->defaultSort('employee.name')
            ->paginated(false);
    }

    protected function queryToday(): Builder
    {
        $groupIds = $this->companyGroupIds();
        $today = Carbon::today()->toDateString();

        return TimeEntry::query()
            ->with('employee')
            ->when($groupIds !== null, fn ($q) => $q->whereIn('company_id', $groupIds))
            ->where('type', TimeEntryType::Presence->value)
            ->whereDate('start_date', $today)
            ->orderBy('start_time');
    }

    protected function companyGroupIds(): ?array
    {
        $tenant = Filament::getTenant();
        $company = $tenant instanceof Company ? $tenant : (Filament::auth()->user()->company ?? null);
        if (!$company) return null;

        if (isset($company->group_id)) {
            return Company::query()->where('group_id', $company->group_id)->pluck('id')->all();
        }

        if (isset($company->parent_id)) {
            $parentId = $company->parent_id ?: $company->id;
            $ids = Company::query()
                ->where(fn($q) => $q->where('id', $parentId)->orWhere('parent_id', $parentId))
                ->pluck('id')->all();
            return $ids ?: [$company->id];
        }

        return [$company->id];
    }
}
