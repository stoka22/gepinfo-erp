<?php

namespace App\Console\Commands;

use App\Models\ShiftPattern;
use App\Services\Calendar\FridayShiftCalculator;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * PRÓBA: megmutatja a következő N péntekre (kéthetente) a napnyugtához igazodó javasolt
 * délutános kezdés/vég időt -- nem ír semmit az adatbázisba, csak kiírja a javaslatot, hogy
 * ellenőrizhető legyen a számítás, mielőtt egy admin ténylegesen felveszi a ShiftPatternDay
 * felülbírálást a Műszak minták felületén.
 */
class PreviewFridayShift extends Command
{
    protected $signature = 'attendance:preview-friday-shift
        {--from= : az első vizsgált péntek (Y-m-d), alapértelmezett: a következő péntek}
        {--count=6 : hány kéthetes alkalmat írjon ki}';

    protected $description = 'Próba: kiírja a napnyugtához igazodó javasolt pénteki délutános kezdés/véget, DB-írás nélkül.';

    public function handle(FridayShiftCalculator $calculator): int
    {
        $morning = ShiftPattern::where('name', 'Délelőtt')->first();
        $afternoon = ShiftPattern::where('name', 'Délután')->first();

        if (! $morning || ! $afternoon) {
            $this->error('Nem található a "Délelőtt" és/vagy "Délután" műszak minta.');

            return self::FAILURE;
        }

        $from = $this->option('from')
            ? Carbon::parse($this->option('from'))
            : Carbon::now()->next(Carbon::FRIDAY);

        if (! $from->isFriday()) {
            $this->error('A --from dátumnak péntekre kell esnie.');

            return self::FAILURE;
        }

        $count = (int) $this->option('count');

        $this->table(
            ['Péntek', 'Napnyugta', 'Javasolt kezdés', 'Javasolt vég'],
            collect(range(0, $count - 1))->map(function (int $i) use ($from, $calculator, $morning, $afternoon) {
                $friday = $from->copy()->addWeeks($i * 2);
                $result = $calculator->compute(
                    friday: $friday,
                    standardStartHm: substr($afternoon->start_time, 0, 5),
                    standardEndHm: substr($afternoon->end_time, 0, 5),
                    minStartHm: '08:00',
                    maxStartHm: substr($morning->end_time, 0, 5),
                );

                return [$friday->toDateString(), $result['sunset'], $result['start'], $result['end']];
            })->all()
        );

        return self::SUCCESS;
    }
}
