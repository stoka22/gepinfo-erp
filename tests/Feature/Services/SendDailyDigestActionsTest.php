<?php

use App\Models\Company;
use App\Models\Employee;
use App\Models\TimeEntry;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;

// Regressziós teszt: a "Napi összefoglaló" admin-értesítés eddig puszta szöveg volt, a
// felhasználó nem tudta, hol találja a mögötte lévő 362 felülvizsgálandó bejegyzést --
// most minden sorhoz tartozik egy kattintható link a megfelelő listára.
it('attaches a clickable action pointing at the review queue when there are entries to review', function () {
    $company = Company::create(['name' => 'Digest Kft.']);
    \Spatie\Permission\Models\Role::findOrCreate('admin', 'web');
    $admin = User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);
    $admin->assignRole('admin');

    $employee = Employee::create(['name' => 'Digest Teszt', 'company_id' => $company->id]);
    TimeEntry::forceCreate([
        'employee_id' => $employee->id, 'company_id' => $company->id,
        'type' => 'presence', 'status' => 'checked_out',
        'start_date' => '2026-01-05', 'start_time' => '08:00:00',
        'end_date' => '2026-01-05', 'end_time' => '20:00:00',
        'needs_review' => true,
    ]);

    Artisan::call('digest:daily');

    $notification = $admin->fresh()->notifications()->latest()->first();
    expect($notification)->not->toBeNull();
    expect($notification->data['actions'][0]['url'])->toBe(route('admin.time-entries.needs-review'));
});
