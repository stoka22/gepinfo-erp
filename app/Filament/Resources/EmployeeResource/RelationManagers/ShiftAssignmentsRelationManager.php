<?php
// app/Filament/Resources/EmployeeResource/RelationManagers/ShiftAssignmentsRelationManager.php

namespace App\Filament\Resources\EmployeeResource\RelationManagers;

use App\Models\ShiftPattern;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;

class ShiftAssignmentsRelationManager extends RelationManager
{
    protected static string $relationship = 'shiftAssignments';
    protected static string $slug = 'shift-assignments';
    protected static ?string $title = 'Műszakrend-hozzárendelések';

    public function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Select::make('shift_pattern_id')
                ->label('Műszak minta')
                ->options(fn () => ShiftPattern::query()
                    ->orderBy('start_time')
                    ->orderBy('name')
                    ->get()
                    ->mapWithKeys(fn (ShiftPattern $p) => [
                        $p->id => "{$p->name} ({$p->start_time}-{$p->end_time})",
                    ]))
                ->searchable()
                ->required(),

            Forms\Components\DatePicker::make('valid_from')->label('Érvényes ettől')->required(),
            Forms\Components\DatePicker::make('valid_to')->label('Érvényes eddig')
                ->helperText('Üresen hagyva: visszavonásig / a következő hozzárendelésig érvényes.'),
        ])->columns(2);
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('shiftPattern.name')->label('Műszak minta'),
                Tables\Columns\TextColumn::make('shiftPattern.start_time')->label('Kezdés'),
                Tables\Columns\TextColumn::make('shiftPattern.end_time')->label('Vége'),
                Tables\Columns\TextColumn::make('valid_from')->date('Y-m-d')->label('Ettől'),
                Tables\Columns\TextColumn::make('valid_to')->date('Y-m-d')->label('Eddig')->placeholder('nyitott'),
            ])
            ->headerActions([Tables\Actions\CreateAction::make()])
            ->actions([
                Tables\Actions\EditAction::make()->label('')->tooltip('Szerkesztés'),
                Tables\Actions\DeleteAction::make()->label('')->tooltip('Törlés'),
            ])
            ->defaultSort('valid_from', 'desc');
    }
}
