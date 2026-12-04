<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A nap-specifikus felülbírálás (pl. a péntek idősávja) nem dolgozónként, hanem a MINTÁN
// (mindenkire egyszerre érvényesen) kell hogy periódusonként változhasson -- pl. a napnyugtához
// igazodó pénteki délutános műszak kéthetente módosul, de egyszerre mindenkire, aki a "Délután"
// mintát használja, nem dolgozónként egyesével felvéve. Ezért a shift_pattern_days soroknak
// mostantól SAJÁT érvényességi tartományuk van (ugyanaz a nullable valid_from/valid_to minta,
// mint az employee_shift_assignments-nél), így egy adott nap több, egymást követő időszakra
// szóló sort is kaphat -- a régi egy-nap-egy-sor UNIQUE megszorítás emiatt törlésre kerül.
return new class extends Migration {
    public function up(): void {
        Schema::table('shift_pattern_days', function (Blueprint $t) {
            // A törlendő UNIQUE indexre a shift_pattern_id FK támaszkodik -- előbb kell egy
            // másik index, ami ezt átveszi, különben a drop "1553 Cannot drop index" hibával elhal.
            $t->index('shift_pattern_id', 'shift_pattern_days_shift_pattern_id_idx');
            $t->dropUnique(['shift_pattern_id', 'day_of_week']);
            $t->date('valid_from')->nullable()->after('day_of_week'); // null = nincs alsó korlát
            $t->date('valid_to')->nullable()->after('valid_from');    // null = nincs felső korlát (nyitott)
        });
        Schema::table('shift_pattern_days', function (Blueprint $t) {
            $t->index(['shift_pattern_id', 'day_of_week', 'valid_from']);
        });
    }
    public function down(): void {
        Schema::table('shift_pattern_days', function (Blueprint $t) {
            $t->dropIndex(['shift_pattern_id', 'day_of_week', 'valid_from']);
        });
        Schema::table('shift_pattern_days', function (Blueprint $t) {
            $t->unique(['shift_pattern_id', 'day_of_week']);
            $t->dropIndex('shift_pattern_days_shift_pattern_id_idx');
            $t->dropColumn(['valid_from', 'valid_to']);
        });
    }
};
