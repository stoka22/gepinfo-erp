<?php

use App\Models\Company;
use App\Models\Employee;
use App\Models\VacationBalance;

it('zeroes out the vacation balance for a casual ("alkalmi") employee instead of the normal Mt. calculation', function () {
    $company = Company::create(['name' => 'Alkalmi Szabadság Kft.']);
    $employee = Employee::create([
        'name' => 'Alkalmi Szabadság Teszt', 'company_id' => $company->id,
        'hired_at' => '2020-01-01', 'birth_date' => '1990-01-01',
        'employment_type' => 'casual',
    ]);

    Artisan::call('vacation:rebuild', ['year' => 2026]);

    $balance = VacationBalance::where('employee_id', $employee->id)->where('year', 2026)->first();
    expect($balance)->not->toBeNull();
    expect((float) $balance->base_days)->toBe(0.0);
    expect((float) $balance->age_extra_days)->toBe(0.0);
});

it('self-heals a stale non-zero balance for an employee who was later marked casual', function () {
    $company = Company::create(['name' => 'Utólag Alkalmi Kft.']);
    $employee = Employee::create([
        'name' => 'Utólag Alkalmi Teszt', 'company_id' => $company->id,
        'hired_at' => '2020-01-01', 'birth_date' => '1990-01-01',
        'employment_type' => 'casual',
    ]);
    VacationBalance::create([
        'employee_id' => $employee->id, 'company_id' => $company->id, 'year' => 2026,
        'base_days' => 20.0, 'age_extra_days' => 3.0,
    ]);

    Artisan::call('vacation:rebuild', ['year' => 2026]);

    $balance = VacationBalance::where('employee_id', $employee->id)->where('year', 2026)->first();
    expect((float) $balance->base_days)->toBe(0.0);
    expect((float) $balance->age_extra_days)->toBe(0.0);
});

it('still calculates the normal Mt. vacation balance for a full-time employee', function () {
    $company = Company::create(['name' => 'Teljes Idős Kft.']);
    $employee = Employee::create([
        'name' => 'Teljes Idős Teszt', 'company_id' => $company->id,
        'hired_at' => '2020-01-01', 'birth_date' => '1990-01-01',
        'employment_type' => 'full_time',
    ]);

    Artisan::call('vacation:rebuild', ['year' => 2026]);

    $balance = VacationBalance::where('employee_id', $employee->id)->where('year', 2026)->first();
    expect((float) $balance->base_days)->toBe(20.0);
});
