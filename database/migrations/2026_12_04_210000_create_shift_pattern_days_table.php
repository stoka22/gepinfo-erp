<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Nap-specifikus felülbírálás a ShiftPattern alap kezdés/vég mezői FÖLÖTT -- csak azokra a
// napokra kell sort felvenni, amik eltérnek az alaptól (pl. a péntek a "Délután" mintánál).
// Ha egy adott napra nincs itt sor, a minta saját start_time/end_time/days_mask marad
// érvényben (ld. ShiftPattern::startTimeForDow()/endTimeForDow()/appliesToDow()) -- ez a
// géprend (ResourceShiftAssignment) által használt ShiftPattern-eket érintetlenül hagyja.
return new class extends Migration {
    public function up(): void {
        Schema::create('shift_pattern_days', function (Blueprint $t) {
            $t->id();
            $t->foreignId('shift_pattern_id')->constrained('shift_patterns')->cascadeOnDelete();
            $t->unsignedTinyInteger('day_of_week'); // 0=hétfő ... 6=vasárnap, mint a days_mask bitjei
            $t->time('start_time');
            $t->time('end_time');
            $t->timestamps();

            $t->unique(['shift_pattern_id', 'day_of_week']);
        });
    }
    public function down(): void {
        Schema::dropIfExists('shift_pattern_days');
    }
};
