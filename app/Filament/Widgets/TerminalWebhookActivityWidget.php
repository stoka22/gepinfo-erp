<?php

namespace App\Filament\Widgets;

use App\Models\TerminalWebhookFailure;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;

class TerminalWebhookActivityWidget extends BaseWidget
{
    protected static ?string $heading = 'Terminál webhook adatfolyam (legutóbbi események)';
    protected static ?int $sort = -8;
    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        return $table
            ->query(TerminalWebhookFailure::query()->latest('created_at')->limit(15))
            ->columns([
                Tables\Columns\TextColumn::make('created_at')
                    ->label('Időpont')
                    ->dateTime('Y-m-d H:i:s'),

                Tables\Columns\TextColumn::make('error_code')
                    ->label('Esemény')
                    ->badge()
                    ->color(fn (string $state) => match ($state) {
                        'ok'                         => 'success',
                        'duplicate', 'ignored_already_checked_in' => 'gray',
                        'unauthorized', 'no_system_user' => 'danger',
                        default                      => 'warning',
                    })
                    ->formatStateUsing(fn (string $state) => match ($state) {
                        'ok'                         => 'Sikeres',
                        'duplicate'                  => 'Duplikátum',
                        'ignored_already_checked_in' => 'Már bejelentkezve',
                        'unauthorized'               => 'Érvénytelen token',
                        'unknown_card'               => 'Ismeretlen kártya',
                        'no_open_entry'              => 'Nincs nyitott belépés',
                        'validation'                 => 'Validációs hiba',
                        'no_system_user'             => 'Nincs rendszerfelhasználó',
                        'stale_event'                => 'Elkésett esemény',
                        default                      => $state,
                    }),

                Tables\Columns\TextColumn::make('card_uid')
                    ->label('Kártya UID')
                    ->placeholder('—'),

                Tables\Columns\TextColumn::make('direction')
                    ->label('Irány')
                    ->formatStateUsing(fn (?string $state) => match ($state) {
                        'in'  => 'Belépés',
                        'out' => 'Kilépés',
                        default => '—',
                    }),

                Tables\Columns\TextColumn::make('message')
                    ->label('Üzenet')
                    ->limit(60),
            ])
            ->paginated(false)
            ->poll('30s');
    }
}
