<?php

use App\Models\Company;
use App\Models\Employee;
use App\Models\User;

// Regressziós teszt: az admin "Dashboard" és a user panel "UserDashboard" osztálya korábban
// ugyanabban a megosztott app/Filament/Pages mappában élt, amit MINDKÉT panel beolvasott --
// mivel a Filament vendor Dashboard ősosztálya minden leszármazottat a panel GYÖKÉR route-jára
// ('/') regisztrál a slug-tól függetlenül, a két osztály egymás route-ját írta felül: élesben
// a /admin a user panel "nincs dolgozói adatlap" üzenetét mutatta az admin KPI-csempék helyett.
it('serves the admin panel\'s own Dashboard at /admin, not the user panel\'s UserDashboard', function () {
    $company = Company::create(['name' => 'Panel Routing Kft.']);
    \Spatie\Permission\Models\Role::findOrCreate('admin', 'web');
    $admin = User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);
    $admin->assignRole('admin');

    $response = $this->actingAs($admin)->get('/admin');

    $response->assertOk();
    // A StatsOverview widget lazy-loaded (AJAX-on töltődik be), ezért a tartalmát nem lehet
    // szinkron GET-tel ellenőrizni -- a panelek közti brandName() és a user panel saját
    // üzenete viszont a kezdő HTML-ben azonnal megjelenik, ez elég a szétválasztáshoz.
    $response->assertSee('Gepinfo Admin');
    $response->assertDontSee('Ehhez a fiókhoz nincs dolgozói adatlap társítva');
});

it('serves the user panel\'s own UserDashboard at /app, not the admin panel\'s Dashboard', function () {
    $company = Company::create(['name' => 'Panel Routing Kft. 2']);
    $employee = Employee::create(['name' => 'Panel Teszt', 'company_id' => $company->id]);
    $user = User::factory()->create(['company_id' => $company->id, 'role' => 'employee']);
    $employee->update(['account_user_id' => $user->id]);

    $response = $this->actingAs($user)->get('/app');

    $response->assertOk();
    $response->assertDontSee('Gepinfo Admin'); // ne az admin panel brand-je jelenjen meg
    $response->assertDontSee('Ehhez a fiókhoz nincs dolgozói adatlap társítva'); // van adatlapja
});
