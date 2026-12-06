<?php

use App\Models\Company;
use App\Models\Employee;
use App\Models\TimeEntry;
use App\Models\User;

function reviewQueueAdmin(): User
{
    config(['app.env' => 'local']);

    $company = Company::create(['name' => 'Felülvizsgálat Kft.']);
    \Spatie\Permission\Models\Role::findOrCreate('admin', 'web');
    $admin = User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);
    $admin->assignRole('admin');

    return $admin;
}

// A "normal" bejegyzés típusa szándékosan 'vacation' (a types_visible szűrő alap-
// értelmezetten LÁTHATÓVÁ teszi), hogy valódi különbséget jelentsen, ha az
// only_needs_review szűrő aktív-e: aktív szűrőnél ELTŰNIK, inaktívnál LÁTSZIK --
// a needs_review=true sor "óta" jelvénye ehhez képest NEM megbízható jelző, mert az
// mindig látszik a típus-szűrőtől függetlenül (ld. TimeEntryTable types_visible query()).
function createReviewQueueEntries(Employee $employee): void
{
    TimeEntry::forceCreate([
        'employee_id' => $employee->id, 'company_id' => $employee->company_id,
        'type' => 'presence', 'status' => 'checked_out',
        'start_date' => '2026-01-05', 'start_time' => '08:00:00',
        'end_date' => '2026-01-05', 'end_time' => '20:00:00',
        'needs_review' => true,
    ]);
    TimeEntry::forceCreate([
        'employee_id' => $employee->id, 'company_id' => $employee->company_id,
        'type' => 'vacation', 'status' => 'approved',
        'start_date' => '2026-02-10', 'start_time' => '08:00:00',
        'end_date' => '2026-02-10', 'end_time' => '16:00:00',
        'needs_review' => false,
    ]);
}

it('deep-links the only_needs_review filter via the dashboard tile\'s session-backed route', function () {
    $admin = reviewQueueAdmin();
    $employee = Employee::create(['name' => 'Felülvizsgálandó Teszt', 'company_id' => $admin->company_id]);
    createReviewQueueEntries($employee);

    $this->actingAs($admin)
        ->get(route('admin.time-entries.needs-review'))
        ->assertRedirect('/admin/time-entries');

    $response = $this->get('/admin/time-entries');

    $response->assertOk();
    $response->assertSee('óta'); // a felülvizsgálandó sor látszik
    $response->assertDontSee('2026-02-10'); // a sima vacation sor a szűrő miatt KIMARAD
});

it('no longer activates the filter from the raw query string, so the URL stays clean', function () {
    $admin = reviewQueueAdmin();
    $employee = Employee::create(['name' => 'Felülvizsgálandó Teszt 2', 'company_id' => $admin->company_id]);
    createReviewQueueEntries($employee);

    $response = $this->actingAs($admin)
        ->get('/admin/time-entries?tableFilters[only_needs_review][isActive]=1');

    $response->assertOk();
    // A query-string önmagában NEM aktiválja a szűrőt -- a sima vacation sor is látszik.
    $response->assertSee('2026-02-10');
});
