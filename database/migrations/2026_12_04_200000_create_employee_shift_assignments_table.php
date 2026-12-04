<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Ugyanaz a dátum-tartományos minta, mint a resource_shift_assignments (gépek) táblánál --
// enélkül egy dolgozó műszakrendje egyetlen statikus employees.shift_pattern_id mező, ami
// kéthetente változó (pl. napnyugtakor záró délutános péntek) műszaknál felülírná a korábbi
// időszakokra érvényes mintát, és a visszamenőleges jelenléti ív a MAI (téves) idősávval
// számolna a múltbeli napokra is.
return new class extends Migration {
    public function up(): void {
        Schema::create('employee_shift_assignments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $t->foreignId('shift_pattern_id')->constrained('shift_patterns')->cascadeOnDelete();

            $t->date('valid_from');
            $t->date('valid_to')->nullable(); // null = nyílt vég (jelenleg is érvényes)
            $t->timestamps();

            $t->index(['employee_id', 'valid_from']);
        });
    }
    public function down(): void {
        Schema::dropIfExists('employee_shift_assignments');
    }
};
