<?php

use App\Models\Employee;
use App\Models\EmployeeShiftAssignment;
use Illuminate\Database\Migrations\Migration;

/**
 * A "Műszak" mező eltávolítása óta a dolgozó-űrlapon a műszak-minta kizárólag a
 * "Műszakrend-hozzárendelések" fülön (employee_shift_assignments, dátum-tartományos) állítható
 * -- a dolgozók táblázat viszont továbbra is a RÉGI statikus employees.shift_pattern_id
 * mezőt mutatja. Mivel a formról eltűnt mező miatt senki nem tudta újra beállítani a
 * hozzárendelést, a két hely szétcsúszott: a táblázatban látszik egy műszak, a dolgozó
 * adatlapján (a hozzárendelés fülön) nem. Ez a migráció a felhasználó döntése alapján
 * minden, statikus shift_pattern_id-val rendelkező dolgozóhoz felveszi a megfelelő,
 * 2026-11-01-től nyitott hozzárendelést -- idempotens, nem duplikál egy már létező,
 * ugyanerre a napra szóló sort.
 */
return new class extends Migration
{
    public function up(): void
    {
        Employee::query()
            ->whereNotNull('shift_pattern_id')
            ->chunkById(100, function ($employees) {
                foreach ($employees as $employee) {
                    $exists = EmployeeShiftAssignment::query()
                        ->where('employee_id', $employee->id)
                        ->where('valid_from', '2026-11-01')
                        ->exists();

                    if (! $exists) {
                        EmployeeShiftAssignment::create([
                            'employee_id' => $employee->id,
                            'shift_pattern_id' => $employee->shift_pattern_id,
                            'valid_from' => '2026-11-01',
                            'valid_to' => null,
                        ]);
                    }
                }
            });
    }

    public function down(): void
    {
        EmployeeShiftAssignment::query()
            ->where('valid_from', '2026-11-01')
            ->delete();
    }
};
