<?php

use App\Enums\TimeEntryStatus;
use App\Enums\TimeEntryType;
use App\Filament\Widgets\ShiftPresenceTable;
use App\Models\Company;
use App\Models\Employee;
use App\Models\ShiftPattern;
use App\Models\TimeEntry;
use App\Models\User;
use Illuminate\Support\Carbon;

function baseQueryForTodayEmployeeIds(ShiftPresenceTable $widget, Carbon $today): array
{
    $method = new ReflectionMethod($widget, 'baseQueryForToday');
    $method->setAccessible(true);

    return $method->invoke($widget, $today)->pluck('id')->all();
}

it('hides employees on a day their shift pattern does not work, unless they already checked in today', function () {
    $company = Company::create(['name' => 'Jelenlét Teszt Kft.']);
    \Spatie\Permission\Models\Role::findOrCreate('admin', 'web');
    $admin = User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);
    $admin->assignRole('admin');
    test()->actingAs($admin);

    Carbon::setTestNow('2026-12-12 10:00:00'); // szombat

    $weekdayOnly = ShiftPattern::create(['name' => 'H-P', 'days_mask' => 0b0011111, 'start_time' => '08:00:00', 'end_time' => '16:00:00']);
    $sixDay = ShiftPattern::create(['name' => 'H-Szo', 'days_mask' => 0b0111111, 'start_time' => '08:00:00', 'end_time' => '16:00:00']);

    $notWorkingToday = Employee::forceCreate(['name' => 'Hétköznapos', 'company_id' => $company->id, 'shift_pattern_id' => $weekdayOnly->id]);
    $workingToday = Employee::forceCreate(['name' => 'Szombatos', 'company_id' => $company->id, 'shift_pattern_id' => $sixDay->id]);
    $checkedInAnyway = Employee::forceCreate(['name' => 'Túlórázó', 'company_id' => $company->id, 'shift_pattern_id' => $weekdayOnly->id]);

    TimeEntry::create([
        'employee_id' => $checkedInAnyway->id,
        'company_id' => $company->id,
        'type' => TimeEntryType::Presence->value,
        'status' => TimeEntryStatus::CheckedIn->value,
        'start_date' => '2026-12-12',
        'start_time' => '09:00:00',
        'entry_method' => 'office',
    ]);

    $ids = baseQueryForTodayEmployeeIds(new ShiftPresenceTable(), Carbon::today());

    expect($ids)->toContain($workingToday->id)
        ->toContain($checkedInAnyway->id)
        ->not->toContain($notWorkingToday->id);

    Carbon::setTestNow();
});
