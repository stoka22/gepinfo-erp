<?php

use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeShiftAssignment;
use App\Models\ShiftPattern;

it('resolves the shift pattern that was valid on a given date, not the employee\'s current static one', function () {
    // A kéthetente változó délutános péntek: két hozzárendelés, egymást követő időszakokra.
    $company = Company::create(['name' => 'Váltóműszak Kft.']);
    $early = ShiftPattern::create([
        'name' => 'Délutános (korai péntek)', 'days_mask' => 0b1111111,
        'start_time' => '14:00:00', 'end_time' => '19:30:00',
    ]);
    $late = ShiftPattern::create([
        'name' => 'Délutános (késői péntek)', 'days_mask' => 0b1111111,
        'start_time' => '14:00:00', 'end_time' => '20:30:00',
    ]);
    $employee = Employee::forceCreate(['name' => 'Váltóműszakos', 'company_id' => $company->id]);

    EmployeeShiftAssignment::create([
        'employee_id' => $employee->id, 'shift_pattern_id' => $early->id,
        'valid_from' => '2026-11-01', 'valid_to' => '2026-11-13',
    ]);
    EmployeeShiftAssignment::create([
        'employee_id' => $employee->id, 'shift_pattern_id' => $late->id,
        'valid_from' => '2026-11-14', 'valid_to' => null,
    ]);

    expect($employee->shiftPatternOn('2026-11-06')->id)->toBe($early->id)
        ->and($employee->shiftPatternOn('2026-11-20')->id)->toBe($late->id);
});

it('falls back to the employee\'s static shift_pattern_id when no assignment covers the date', function () {
    $company = Company::create(['name' => 'Statikus Kft.']);
    $pattern = ShiftPattern::create([
        'name' => 'Reggeles', 'days_mask' => 0b1111111, 'start_time' => '06:00:00', 'end_time' => '14:00:00',
    ]);
    $employee = Employee::forceCreate([
        'name' => 'Nem migrált', 'company_id' => $company->id, 'shift_pattern_id' => $pattern->id,
    ]);

    expect($employee->shiftPatternOn('2026-01-01')->id)->toBe($pattern->id);
});
