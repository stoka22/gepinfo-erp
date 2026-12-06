<?php

use App\Filament\Resources\EmployeeResource\Pages\CreateEmployee;
use App\Filament\Resources\EmployeeResource\Pages\EditEmployee;
use App\Filament\Resources\EmployeeResource\Pages\ListEmployees;
use App\Models\Company;
use App\Models\Employee;
use App\Models\User;
use Livewire\Livewire;

// Regressziós teszt: a rfid mező ("Kártyaszám") egy nemlétező DB oszlopra hivatkozott, a
// "Műszak" select és a "Belépőkártyák" relation manager pedig ugyanazt (műszakrend, kártya)
// duplán kezelte egy másik, azóta egyedüli helyükké vált fülhöz/oldalhoz képest -- mindhármat
// eltávolítottuk, ez a teszt azt ellenőrzi, hogy az oldal emiatt nem romlott el.

function actingAsAdminForEmployees(): User
{
    $company = Company::create(['name' => 'Dolgozó Teszt Kft.']);
    \Spatie\Permission\Models\Role::findOrCreate('admin', 'web');
    $admin = User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);
    $admin->assignRole('admin');
    test()->actingAs($admin);

    return $admin;
}

it('renders the employee list page', function () {
    actingAsAdminForEmployees();
    Livewire::test(ListEmployees::class)->assertOk();
});

it('renders the employee create form', function () {
    actingAsAdminForEmployees();
    Livewire::test(CreateEmployee::class)->assertOk();
});

it('renders the employee edit form', function () {
    $admin = actingAsAdminForEmployees();
    $employee = Employee::forceCreate(['name' => 'Szerkesztett Dolgozó', 'company_id' => $admin->company_id]);

    Livewire::test(EditEmployee::class, ['record' => $employee->getRouteKey()])->assertOk();
});

// Regressziós teszt: a "position" oszlop (a "Terület" mező) ki volt kommentezve az
// Employee::$fillable-ból -- az űrlapon beírt/hozzáadott érték mentéskor némán elveszett,
// sosem íródott az adatbázisba (élesben észlelve: Árki Bence, "Raktáros" terület).
it('persists the "Terület" (position string) field when saving the edit form', function () {
    $admin = actingAsAdminForEmployees();
    $position = \App\Models\Position::create(['company_id' => $admin->company_id, 'name' => 'Operátor', 'active' => true]);
    $employee = Employee::forceCreate([
        'name' => 'Árki Bence', 'company_id' => $admin->company_id, 'position_id' => $position->id,
        'employment_type' => 'full_time', 'daily_quota_hours' => '8.00',
    ]);

    Livewire::test(EditEmployee::class, ['record' => $employee->getRouteKey()])
        ->fillForm(['position' => 'Raktáros'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($employee->refresh()->position)->toBe('Raktáros');
});

// Regressziós teszt: a lista a statikus employees.shift_pattern_id relációt mutatta, miközben
// a dolgozó adatlapján lévő "Műszakrend-hozzárendelések" fülön (employee_shift_assignments,
// dátum-tartományos) beállított, ténylegesen érvényes minta eltérhetett tőle -- a táblázatnak
// MOST MÁR ugyanazt a forrást (Employee::shiftPatternOn()) kell mutatnia, amit az üzleti logika
// (pl. a túlóra/ünnepnap-számítás) is használ.
it('shows the currently-valid shift pattern from the date-ranged assignment, not the stale static relation', function () {
    $admin = actingAsAdminForEmployees();
    $oldPattern = \App\Models\ShiftPattern::create(['name' => 'Régi (statikus)', 'start_time' => '06:00:00', 'end_time' => '14:00:00', 'days_mask' => 31]);
    $newPattern = \App\Models\ShiftPattern::create(['name' => 'Új (hozzárendelt)', 'start_time' => '14:00:00', 'end_time' => '22:00:00', 'days_mask' => 31]);

    $employee = Employee::forceCreate([
        'name' => 'Műszak Teszt', 'company_id' => $admin->company_id, 'shift_pattern_id' => $oldPattern->id,
    ]);
    \App\Models\EmployeeShiftAssignment::create([
        'employee_id' => $employee->id, 'shift_pattern_id' => $newPattern->id,
        'valid_from' => '2026-11-01', 'valid_to' => null,
    ]);

    Livewire::test(ListEmployees::class)
        ->assertSeeText('Új (hozzárendelt)')
        ->assertDontSeeText('Régi (statikus)');
});
