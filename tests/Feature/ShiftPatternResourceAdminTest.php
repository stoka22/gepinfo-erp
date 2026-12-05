<?php

use App\Filament\Resources\ShiftPatternResource\Pages\CreateShiftPattern;
use App\Filament\Resources\ShiftPatternResource\Pages\EditShiftPattern;
use App\Filament\Resources\ShiftPatternResource\Pages\ListShiftPatterns;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeShiftAssignment;
use App\Models\ShiftPattern;
use App\Models\User;
use App\Services\Calendar\FridayShiftCalculator;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

// Regressziós teszt: a ShiftPatternResource form()-ja mostantól egy relationship()-es
// Repeatert (dayOverrides) és egy, az EmployeeShiftAssignment-eket lekérdező Placeholdert is
// tartalmaz -- ezeket korábban semmi nem renderelte ténylegesen (ld. DeviceResourceAdminTest
// dokkommentje egy hasonló, élesben csak megnyitáskor kiderült 500-as hibáról).

function actingAsAdminForShiftPatterns(): User
{
    $company = Company::create(['name' => 'Műszak Teszt Kft.']);
    \Spatie\Permission\Models\Role::findOrCreate('admin', 'web');
    $admin = User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);
    $admin->assignRole('admin');
    test()->actingAs($admin);

    return $admin;
}

it('renders the shift pattern list page', function () {
    actingAsAdminForShiftPatterns();
    Livewire::test(ListShiftPatterns::class)->assertOk();
});

it('renders the shift pattern create form', function () {
    actingAsAdminForShiftPatterns();
    Livewire::test(CreateShiftPattern::class)->assertOk();
});

it('renders the shift pattern edit form, including its day-override repeater and the assignment-validity placeholder, with no assignments yet', function () {
    actingAsAdminForShiftPatterns();
    $pattern = ShiftPattern::create([
        'name' => 'Délután', 'days_mask' => 0b0011111, 'start_time' => '14:30:00', 'end_time' => '23:00:00',
    ]);

    Livewire::test(EditShiftPattern::class, ['record' => $pattern->getRouteKey()])
        ->assertOk()
        ->assertSeeText('Nincs dolgozói hozzárendelés');
});

it('renders the shift pattern edit form with an existing day override and employee assignment', function () {
    $admin = actingAsAdminForShiftPatterns();
    $pattern = ShiftPattern::create([
        'name' => 'Délután', 'days_mask' => 0b0011111, 'start_time' => '14:30:00', 'end_time' => '23:00:00',
    ]);
    $pattern->dayOverrides()->create(['day_of_week' => 4, 'start_time' => '12:00:00', 'end_time' => '20:30:00']);
    $employee = Employee::forceCreate(['name' => 'Teszt Dolgozó', 'company_id' => $admin->company_id]);
    EmployeeShiftAssignment::create([
        'employee_id' => $employee->id, 'shift_pattern_id' => $pattern->id,
        'valid_from' => '2026-11-14', 'valid_to' => null,
    ]);

    Livewire::test(EditShiftPattern::class, ['record' => $pattern->getRouteKey()])
        ->assertOk()
        ->assertSeeText('Teszt Dolgozó');
});

it('generates a Friday day-override from the sunset suggestion when the generator button is used, and saves it', function () {
    actingAsAdminForShiftPatterns();

    $friday = Carbon::parse('2026-12-11');
    $expectedStart = (new FridayShiftCalculator())->startSuggestion($friday);
    expect($expectedStart)->not->toBe('14:30'); // a teszt csak akkor bizonyít valamit, ha tényleg eltér az alaptól

    $test = Livewire::test(CreateShiftPattern::class)
        ->fillForm([
            'name' => 'Délután',
            'start_time' => '14:30',
            'end_time' => '23:00',
            'generate_friday_override_for' => '2026-12-11',
            'breaks' => [], // a Repeater alapértelmezett üres sablonsora kötelező mezőket hagyna validálatlanul
        ])
        ->call('mountFormComponentAction', 'data.generate_friday_override_for', 'generateFridayOverride');

    $overrides = collect($test->get('data.dayOverrides'));
    expect($overrides)->toHaveCount(1);
    expect($overrides->first())->toMatchArray([
        'day_of_week' => 4,
        'start_time' => $expectedStart,
        'end_time' => '23:00',
        'valid_from' => '2026-12-11',
        'valid_to' => '2026-12-11',
    ]);

    $test->call('create')->assertHasNoFormErrors();

    $pattern = ShiftPattern::where('name', 'Délután')->first();
    $saved = $pattern->dayOverrides()->where('day_of_week', 4)->first();
    expect($saved)->not->toBeNull();
    expect($saved->start_time)->toBe($expectedStart . ':00');
    expect($saved->valid_from->toDateString())->toBe('2026-12-11');
});
