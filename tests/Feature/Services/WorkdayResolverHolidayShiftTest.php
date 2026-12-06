<?php

use App\Models\Employee;
use App\Models\ShiftPattern;
use App\Services\Calendar\HuWorkCalendar;
use App\Services\Calendar\WorkdayResolver;
use Carbon\CarbonImmutable;

it('treats a public holiday as a working day only for a pattern explicitly flagged to work through holidays', function () {
    $resolver = new WorkdayResolver(new HuWorkCalendar());

    // 2026-01-01 (Újév) egy csütörtök.
    $holiday = CarbonImmutable::parse('2026-01-01');

    $noPatternEmployee = Employee::create(['name' => 'Hétköznapi dolgozó']);
    expect($resolver->isWorkingDayForEmployee($noPatternEmployee, $holiday))->toBeFalse();

    $weekdayOnlyEmployee = Employee::create(['name' => 'Hétfő-péntek dolgozó']);
    $weekdayPattern = ShiftPattern::create([
        'name' => 'Hétfő-péntek', 'days_mask' => 1 | 2 | 4 | 8 | 16,
        'start_time' => '08:00:00', 'end_time' => '16:00:00',
    ]);
    $weekdayOnlyEmployee->shift_pattern_id = $weekdayPattern->id;
    $weekdayOnlyEmployee->save();
    // works_on_holidays alapból false -- a csütörtök a mintája szerint munkanap lenne,
    // de az ünnep nélküle NEM törhető át.
    expect($resolver->isWorkingDayForEmployee($weekdayOnlyEmployee, $holiday))->toBeFalse();

    $continuousShiftEmployee = Employee::create(['name' => 'Folyamatos üzemi dolgozó']);
    $continuousPattern = ShiftPattern::create([
        'name' => 'Folyamatos (7/7)', 'days_mask' => 127, 'works_on_holidays' => true,
        'start_time' => '06:00:00', 'end_time' => '14:00:00',
    ]);
    $continuousShiftEmployee->shift_pattern_id = $continuousPattern->id;
    $continuousShiftEmployee->save();
    expect($resolver->isWorkingDayForEmployee($continuousShiftEmployee, $holiday))->toBeTrue();
});
