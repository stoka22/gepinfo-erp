<?php

use App\Filament\Resources\EmployeeResource\Pages\EditEmployee;
use App\Filament\Resources\EmployeeResource\RelationManagers\TimeEntriesRelationManager;
use App\Models\Company;
use App\Models\Employee;
use App\Models\TimeEntry;
use App\Models\User;
use Livewire\Livewire;

it('forces end_date to match start_date when correcting a presence entry through the employee relation manager, even if a stale next-day end_date was left over from an earlier bad auto-split', function () {
    $company = Company::create(['name' => 'Relman Kft.']);
    \Spatie\Permission\Models\Role::findOrCreate('admin', 'web');
    $admin = User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);
    $admin->assignRole('admin');

    $employee = Employee::create(['name' => 'Meizner Teszt', 'company_id' => $company->id]);

    // Az end_date rejtett mező az űrlapon -- egy korábbi (pl. automatikus összevonásból
    // maradt) hibás, másnapi értéken áll, amit a Jelenlét-típusú szerkesztésnek mindig
    // felül kell írnia a kezdés napjára, különben a >24 órás szakasz nullázza az órát.
    $entry = TimeEntry::create([
        'employee_id' => $employee->id,
        'company_id' => $company->id,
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
            'start_time' => '05:55',
            'end_time' => '14:30',
            'status' => 'checked_out',
        ]);

    $entry->refresh();

    expect($entry->end_date->toDateString())->toBe('2026-11-11')
        ->and((float) $entry->hours)->toBe(8.5);
});
