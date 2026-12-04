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
