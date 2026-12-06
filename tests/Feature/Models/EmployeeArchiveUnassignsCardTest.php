<?php

use App\Models\Card;
use App\Models\Company;
use App\Models\Employee;
use App\Models\TimeEntry;

it('unassigns the employee\'s card when the employee is archived (soft-deleted)', function () {
    $company = Company::create(['name' => 'Archiválás Kft.']);
    $employee = Employee::create(['name' => 'Archiválandó Dolgozó', 'company_id' => $company->id]);
    $card = Card::create(['uid' => 'ARCHIVE-UID-1', 'employee_id' => $employee->id, 'status' => 'assigned', 'assigned_at' => now()]);

    $employee->delete(); // archiválás = soft delete

    $card->refresh();
    expect($card->employee_id)->toBeNull();
    expect($card->status)->toBe('available');
    expect($card->assigned_at)->toBeNull();
    expect($employee->fresh()->trashed())->toBeTrue();
});

it('does nothing (no error) when an employee without a card is archived', function () {
    $company = Company::create(['name' => 'Kártya Nélkül Kft.']);
    $employee = Employee::create(['name' => 'Kártya Nélküli Dolgozó', 'company_id' => $company->id]);

    $employee->delete();

    expect($employee->fresh()->trashed())->toBeTrue();
});

it('keeps the employee\'s time entries untouched by archiving or a later card reassignment', function () {
    $company = Company::create(['name' => 'Jelenléti Ív Kft.']);
    $employee = Employee::create(['name' => 'Régi Kártyás Dolgozó', 'company_id' => $company->id]);
    $card = Card::create(['uid' => 'ARCHIVE-UID-2', 'employee_id' => $employee->id, 'status' => 'assigned', 'assigned_at' => now()]);
    $entry = TimeEntry::create([
        'employee_id' => $employee->id, 'company_id' => $company->id,
        'type' => 'presence', 'status' => 'checked_out',
        'start_date' => '2026-01-05', 'start_time' => '08:00:00',
        'end_date' => '2026-01-05', 'end_time' => '16:00:00',
    ]);

    $employee->delete();
    // a leválasztott kártyát egy MÁSIK dolgozóhoz rendeljük -- a régi jelenléti ív
    // (employee_id szerint tárolva) ettől nem változik.
    $otherEmployee = Employee::create(['name' => 'Új Kártyás Dolgozó', 'company_id' => $company->id]);
    $card->refresh()->update(['employee_id' => $otherEmployee->id, 'status' => 'assigned', 'assigned_at' => now()]);

    expect($entry->fresh()->employee_id)->toBe($employee->id);
});
