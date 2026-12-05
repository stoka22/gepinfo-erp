<?php

namespace App\Services\Calendar;

use App\Support\TimeRounding;
use Carbon\CarbonInterface;

/**
 * A napnyugtához igazodó pénteki délutános műszak kezdés/vég javaslata -- a cég kéthetente
 * frissíti a pénteki idősávot úgy, hogy a műszak 1 órával napnyugta előtt zárjon, a kezdés
 * pedig (a műszakhossz megtartása érdekében) ezzel arányosan tolódik korábbra, de sosem 8:00
 * elé, és sosem a délelőttös műszak végénél (jelenleg 14:30) későbbre.
 *
 * Tisztán számoló osztály (nincs DB-írás) -- az attendance:preview-friday-shift parancs ezt
 * hívja meg "próba" jelleggel, a tényleges ShiftPatternDay felülbírálást egy admin veszi fel
 * kézzel a javasolt érték alapján.
 */
class FridayShiftCalculator
{
    /** Dombóvár (Budafer csarnok) koordinátái -- ld. date_sun_info(). */
    public const LATITUDE = 46.378;
    public const LONGITUDE = 18.132;

    /** A "Délután" minta szabványos hossza (14:30-23:00), ld. startSuggestion(). */
    public const DEFAULT_SHIFT_DURATION_MINUTES = 510; // 8:30

    public function __construct(
        private readonly float $latitude = self::LATITUDE,
        private readonly float $longitude = self::LONGITUDE,
    ) {
    }

    /**
     * @param  CarbonInterface  $friday  a vizsgált péntek napja (csak a dátuma számít)
     * @param  string  $standardStartHm  a műszak NEM pénteki (alap) kezdése, pl. "14:30"
     * @param  string  $standardEndHm  a műszak NEM pénteki (alap) vége, pl. "23:00"
     * @param  string  $minStartHm  a kezdés alsó korlátja, pl. "08:00"
     * @param  string  $maxStartHm  a kezdés felső korlátja -- az aktuális délelőttös műszak vége, pl. "14:30"
     * @return array{start: string, end: string, sunset: string}  "H:i" alakú időpontok (a sunset tájékoztató jellegű)
     */
    public function compute(
        CarbonInterface $friday,
        string $standardStartHm,
        string $standardEndHm,
        string $minStartHm,
        string $maxStartHm,
    ): array {
        $sunsetInfo = date_sun_info($friday->copy()->startOfDay()->getTimestamp(), $this->latitude, $this->longitude);
        $sunset = $friday->copy()->setTimestamp((int) $sunsetInfo['sunset']);

        $endHm = $this->sunsetMinusOneHour($friday);

        $standardDurationMinutes = $this->minutesBetween($standardStartHm, $standardEndHm);
        $endMinutes = $this->toMinutes($endHm);
        $startHm = TimeRounding::roundToNearestHalfHour($this->toHm($endMinutes - $standardDurationMinutes));

        $startHm = max($minStartHm, min($maxStartHm, $startHm));

        return ['start' => $startHm, 'end' => $endHm, 'sunset' => $sunset->format('H:i')];
    }

    /**
     * Tisztán tájékoztató érték bármely napra: napnyugta - 1 óra, legközelebbi fél órára kerekítve.
     * A compute() ezt használja a vég kiszámítására is.
     */
    public function sunsetMinusOneHour(CarbonInterface $date): string
    {
        $sunsetInfo = date_sun_info($date->copy()->startOfDay()->getTimestamp(), $this->latitude, $this->longitude);
        $sunset = $date->copy()->setTimestamp((int) $sunsetInfo['sunset']);

        return TimeRounding::roundToNearestHalfHour($sunset->copy()->subHour()->format('H:i'));
    }

    /**
     * A nyers napnyugta egy konkrét napra, legközelebbi fél órára kerekítve (nincs -1 órás
     * levonás) -- a Napcsoport-szerkesztőn ez a tájékoztató érték és a startSuggestion() alapja.
     */
    public function sunset(CarbonInterface $date): string
    {
        $sunsetInfo = date_sun_info($date->copy()->startOfDay()->getTimestamp(), $this->latitude, $this->longitude);
        $sunset = $date->copy()->setTimestamp((int) $sunsetInfo['sunset']);

        return TimeRounding::roundToNearestHalfHour($sunset->format('H:i'));
    }

    /**
     * Egyszerű kezdés-javaslat egy konkrét napra: napnyugta, mínusz a szabványos műszakhossz
     * (alapértelmezetten 8:30) -- a Napcsoport-szerkesztőn péntekre ezzel töltődik fel
     * alapértelmezetten a kezdés mező, illetve a "pipa" gomb is ezt tölti be.
     */
    public function startSuggestion(CarbonInterface $date, int $standardDurationMinutes = self::DEFAULT_SHIFT_DURATION_MINUTES): string
    {
        $endMinutes = $this->toMinutes($this->sunset($date));

        return TimeRounding::roundToNearestHalfHour($this->toHm($endMinutes - $standardDurationMinutes));
    }

    private function minutesBetween(string $startHm, string $endHm): int
    {
        $diff = $this->toMinutes($endHm) - $this->toMinutes($startHm);

        return $diff > 0 ? $diff : $diff + 1440; // éjfélen átnyúló minta esetére
    }

    private function toMinutes(string $hm): int
    {
        [$h, $m] = array_map('intval', explode(':', $hm));

        return $h * 60 + $m;
    }

    private function toHm(int $minutes): string
    {
        $minutes = (($minutes % 1440) + 1440) % 1440;

        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }
}
