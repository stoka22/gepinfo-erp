<?php

use App\Filament\Resources\EmployeeResource\Pages\EditEmployee;
use App\Filament\Resources\EmployeeResource\RelationManagers\TimeEntriesRelationManager;
use App\Models\Company;
use App\Models\Employee;
use App\Models\TimeEntry;
use App\Models\User;
use Livewire\Livewire;

function relationManagerAdmin(): array
{
    $company = Company::create(['name' => 'Relman Kft.']);
    \Spatie\Permission\Models\Role::findOrCreate('admin', 'web');
    $admin = User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);
    $admin->assignRole('admin');
    $employee = Employee::create(['name' => 'Meizner Teszt', 'company_id' => $company->id]);

    return [$admin, $employee];
}

it('defaults a presence entry\'s end_date to start_date when left blank, so a same-day correction does not need it touched', function () {
    [$admin, $employee] = relationManagerAdmin();

    // A korábbi (pl. automatikus összevonásból maradt) hibás, másnapi end_date-et most
    // már csak akkor javítja a rendszer, ha a mentett adatok KIFEJEZETTEN nem adnak meg
    // kilépési dátumot -- a mező látható/szerkeszthető, az admin felülbírálhatja.
    $entry = TimeEntry::create([
        'employee_id' => $employee->id,
        'company_id' => $admin->company_id,
        'type' => 'presence',
        'status' => 'checked_out',
        'start_date' => '2026-11-11',
        'start_time' => '05:55:00',
        'end_date' => '2026-11-12',
        'end_time' => '14:30:00',
        'needs_review' => true,
    ]);

    Livewire::actingAs($admin)
        ->test(TimeEntriesRelationManager::class, [
            'ownerRecord' => $employee,
            'pageClass' => EditEmployee::class,
        ])
        ->callTableAction('edit', $entry, data: [
            'type' => 'presence',
            'start_date' => '2026-11-11',
            'end_date' => null,
            'start_time' => '05:55',
            'end_time' => '14:30',
            'status' => 'checked_out',
        ]);

    $entry->refresh();

    expect($entry->end_date->toDateString())->toBe('2026-11-11')
        ->and((float) $entry->hours)->toBe(8.5);
});

it('keeps an explicitly chosen next-day end_date for a presence entry that genuinely crosses midnight', function () {
    [$admin, $employee] = relationManagerAdmin();

    $entry = TimeEntry::create([
        'employee_id' => $employee->id,
        'company_id' => $admin->company_id,
        'type' => 'presence',
        'status' => 'checked_in',
        'start_date' => '2026-11-11',
        'start_time' => '22:00:00',
        'needs_review' => true,
    ]);

    Livewire::actingAs($admin)
        ->test(TimeEntriesRelationManager::class, [
            'ownerRecord' => $employee,
            'pageClass' => EditEmployee::class,
        ])
        ->callTableAction('edit', $entry, data: [
            'type' => 'presence',
            'start_date' => '2026-11-11',
            'start_time' => '22:00',
            'end_date' => '2026-11-12',
            'end_time' => '06:00',
            'status' => 'checked_out',
        ]);

    $entry->refresh();

    expect($entry->end_date->toDateString())->toBe('2026-11-12')
        ->and((float) $entry->hours)->toBe(8.0);
});
