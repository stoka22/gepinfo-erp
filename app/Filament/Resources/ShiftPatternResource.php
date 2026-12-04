<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ShiftPatternResource\Pages;
use App\Models\EmployeeShiftAssignment;
use App\Models\ShiftPattern;
use App\Models\ShiftPatternDay;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;

class ShiftPatternResource extends Resource
{
    protected static ?string $model = ShiftPattern::class;
    protected static ?string $navigationIcon = 'heroicon-o-clock';
    protected static ?string $navigationGroup = 'Törzsadatok';
    protected static ?string $label = 'Műszak minta';
    protected static ?string $pluralLabel = 'Műszak minták';

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('name')->label('Név')->required(),
            Forms\Components\CheckboxList::make('days_mask')   // ← ugyanaz a név, mint a DB oszlop
                ->label('Napok')
                ->options(\App\Models\ShiftPattern::dayMap())
                ->columns(3)

                // DB -> űrlap (int -> tömb)
                ->afterStateHydrated(function ($component, $state) {
                    $mask = (int) ($state ?? 0);
                    $selected = [];
                    foreach (\App\Models\ShiftPattern::dayMap() as $bit => $label) {
                        if (($mask & (int)$bit) === (int)$bit) {
                            $selected[] = (string)$bit;
                        }
                    }
                    $component->state($selected);
                })

                // űrlap -> DB (tömb -> int)
                ->dehydrateStateUsing(function ($state) {
                    return array_reduce($state ?? [], fn ($sum, $bit) => $sum + (int)$bit, 0);
                })
                ->dehydrated(true),
                
            Forms\Components\TimePicker::make('start_time')
                ->label('Műszak kezdete')->seconds(false)->required(),

            Forms\Components\TimePicker::make('end_time')
                ->label('Műszak vége')->seconds(false)->required()
                ->helperText('Ha a vége kisebb, mint a kezdés, a minta átlóg másnapra.'),

            Forms\Components\Repeater::make('dayOverrides')
                ->label('Nap-specifikus felülbírálás')
                ->relationship()
                ->orderable(false)
                ->collapsed()
                ->schema([
                    Forms\Components\Select::make('day_of_week')->label('Nap')
                        ->options(ShiftPatternDay::dayMap())->required(),
                    Forms\Components\TimePicker::make('start_time')->label('Kezdés')->seconds(false)->required(),
                    Forms\Components\TimePicker::make('end_time')->label('Vég')->seconds(false)->required(),
                    Forms\Components\DatePicker::make('valid_from')->label('Érvényes ettől')
                        ->helperText('Üresen hagyva: visszamenőleg is érvényes.'),
                    Forms\Components\DatePicker::make('valid_to')->label('Érvényes eddig')
                        ->helperText('Üresen hagyva: a következő (újabb kezdésű) sorig / visszavonásig érvényes.'),
                ])
                ->helperText('Csak azokhoz a napokhoz adj sort, amik a fenti alap kezdés/vég időtől eltérnek (pl. a péntek a napnyugtához igazodó délutános műszaknál). Egy napnak TÖBB, egymást követő időszakra szóló sora is lehet -- ez minden erre a mintára beállított dolgozóra egyszerre érvényes, nem kell dolgozónként külön beállítani.')
                ->createItemButtonLabel('Nap hozzáadása')
                ->columns(4)
                ->columnSpanFull(),

            Forms\Components\Placeholder::make('assignments_info')
                ->label('Érvényességi időszakok (dolgozói hozzárendelések)')
                ->content(function (?ShiftPattern $record) {
                    if (! $record) {
                        return 'Mentés után látszik, mely dolgozókhoz melyik időszakra van ez a minta hozzárendelve.';
                    }

                    $rows = EmployeeShiftAssignment::query()
                        ->where('shift_pattern_id', $record->id)
                        ->with('employee')
                        ->orderByDesc('valid_from')
                        ->get();

                    if ($rows->isEmpty()) {
                        return 'Nincs dolgozói hozzárendelés ehhez a mintához (a dolgozó szerkesztőjén, a "Műszakrend-hozzárendelések" fülön vehető fel).';
                    }

                    $lines = $rows->map(fn (EmployeeShiftAssignment $a) => sprintf(
                        '%s: %s – %s',
                        $a->employee?->name ?? '(törölt dolgozó)',
                        $a->valid_from?->toDateString(),
                        $a->valid_to?->toDateString() ?? 'nyitott',
                    ));

                    return new HtmlString(implode('<br>', $lines->all()));
                })
                ->columnSpanFull(),

            Forms\Components\Repeater::make('breaks')
                ->label('Műszak közbeni szünetek')
                ->relationship() // ShiftPattern::breaks
                ->orderable(false)
                ->collapsed()
                ->schema([
                    Forms\Components\TextInput::make('name')->label('Megnevezés')->maxLength(100),
                    Forms\Components\TimePicker::make('start_time')->label('Kezdés')->seconds(false)->required(),
                    Forms\Components\TextInput::make('duration_min')->label('Időtartam (perc)')
                        ->numeric()->minValue(1)->required(),
                ])
                ->createItemButtonLabel('Szünet hozzáadása')
                ->columns(3),
         ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            Tables\Columns\TextColumn::make('name')->label('Név')->searchable(),
             Tables\Columns\TextColumn::make('days_mask')
                ->label('Napok')
                ->getStateUsing(fn (\App\Models\ShiftPattern $record) => $record->days_label)
                ,
            Tables\Columns\TextColumn::make('start_time')->label('Kezdés'),
            Tables\Columns\TextColumn::make('end_time')->label('Vége'),
        ])->actions([
            Tables\Actions\EditAction::make()->label('')->tooltip('Szerkesztés'),
            Tables\Actions\DeleteAction::make()->label('')->tooltip('Törlés'),
        ])->bulkActions([
            Tables\Actions\DeleteBulkAction::make(),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListShiftPatterns::route('/'),
            'create' => Pages\CreateShiftPattern::route('/create'),
            'edit' => Pages\EditShiftPattern::route('/{record}/edit'),
        ];
    }
}
