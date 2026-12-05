<?php

use App\Services\Calendar\FridayShiftCalculator;
use App\Support\TimeRounding;
use Illuminate\Support\Carbon;

function friday_shift_minutes(string $hm): int
{
    [$h, $m] = array_map('intval', explode(':', $hm));

    return $h * 60 + $m;
}

function friday_shift_hm(int $minutes): string
{
    return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
}

it('ends the shift one hour before sunset, rounded to the nearest half hour', function () {
    $calculator = new FridayShiftCalculator();
    $friday = Carbon::parse('2026-12-11'); // péntek

    $sunsetInfo = date_sun_info($friday->copy()->startOfDay()->getTimestamp(), FridayShiftCalculator::LATITUDE, FridayShiftCalculator::LONGITUDE);
    $sunset = $friday->copy()->setTimestamp((int) $sunsetInfo['sunset']);
    $expectedEnd = TimeRounding::roundToNearestHalfHour($sunset->copy()->subHour()->format('H:i'));

    $result = $calculator->compute($friday, '14:30', '23:00', '08:00', '14:30');

    expect($result['end'])->toBe($expectedEnd);
});

it('keeps the standard shift duration by moving the start back by the same amount as the end, when that stays within bounds', function () {
    // Május eleje: elég hosszú a nap ahhoz, hogy a napnyugta-alapú vég -- és az abból
    // visszaszámolt, teljes (510 perces) műszakhosszt megtartó kezdés -- a 8:00-14:30 sávon
    // belül maradjon, tehát nem kell levágni (szemben a december közepi, rövid napokkal).
    $calculator = new FridayShiftCalculator();
    $friday = Carbon::parse('2026-05-01');

    // 14:30-23:00 = 8:30 (510 perc) a standard műszakhossz.
    $result = $calculator->compute($friday, '14:30', '23:00', '08:00', '14:30');

    expect(friday_shift_minutes($result['end']) - friday_shift_minutes($result['start']))->toBe(510);
});

it('clamps the start up to the minimum when the duration-preserving calculation would fall before it', function () {
    // Előbb lekérdezzük a tényleges (napnyugta-alapú) véget, majd EBBŐL SZÁMOLT -- nem
    // találgatott -- mesterséges időtartammal garantáltan 7:00-ra tennénk a kezdést, ami a
    // minimum (8:00) alá esik -- ez a reális tél közepi eset is (rövid nap -> korai napnyugta).
    $calculator = new FridayShiftCalculator();
    $friday = Carbon::parse('2026-12-11');

    $probe = $calculator->compute($friday, '14:30', '23:00', '08:00', '14:30');
    $endMinutes = friday_shift_minutes($probe['end']);
    $artificialDuration = $endMinutes - friday_shift_minutes('07:00');

    $result = $calculator->compute($friday, '00:00', friday_shift_hm($artificialDuration), '08:00', '14:30');

    expect($result['end'])->toBe($probe['end'])
        ->and($result['start'])->toBe('08:00');
});

it('clamps the start down to the maximum (the morning shift\'s end) when the duration-preserving calculation would fall after it', function () {
    $calculator = new FridayShiftCalculator();
    $friday = Carbon::parse('2026-12-11');

    // 5 perces mesterséges időtartammal a kezdés a vég közvetlen közelébe esne, ami egy
    // dél utáni/esti vég esetén biztosan a maximum (14:30) fölé esik.
    $artificialDuration = 5;

    $result = $calculator->compute($friday, '00:00', friday_shift_hm($artificialDuration), '08:00', '14:30');

    expect($result['start'])->toBe('14:30');
});

it('suggests a start exactly the standard duration before the raw sunset, without any min/max clamp or -1 hour buffer', function () {
    // A Napcsoport-szerkesztő "pipa" gombja (és péntekre az alapértelmezett feltöltés) ezt
    // hívja -- egyszerű eltolás a nyers napnyugtából, NINCS -1 órás puffer és NINCS min/max
    // korlát (szemben a compute()-tal), mert itt a felhasználó bármikor felülírhatja kézzel.
    $calculator = new FridayShiftCalculator();
    $friday = Carbon::parse('2026-12-11');

    $end = $calculator->sunset($friday);
    $start = $calculator->startSuggestion($friday);

    expect(friday_shift_minutes($end) - friday_shift_minutes($start))->toBe(FridayShiftCalculator::DEFAULT_SHIFT_DURATION_MINUTES);
});

it('rounds to the nearest half hour, not just up', function () {
    expect(TimeRounding::roundToNearestHalfHour('19:14'))->toBe('19:00')
        ->and(TimeRounding::roundToNearestHalfHour('19:16'))->toBe('19:30')
        ->and(TimeRounding::roundToNearestHalfHour('23:46'))->toBe('00:00');
});
