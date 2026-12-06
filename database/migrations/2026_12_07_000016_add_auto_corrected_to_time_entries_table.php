<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('time_entries', function (Blueprint $table) {
            // A kézi szerkesztést jelző is_modified-tól elkülönítve: ezt a rendszer állítja
            // true-ra, amikor automatikusan (emberi beavatkozás nélkül) javít egy bejegyzést,
            // pl. StalePresenceCloser (elavult nyitott jelenlét lezárása) vagy egy egyszeri
            // adatjavító parancs.
            $table->boolean('auto_corrected')->default(false)->after('is_modified');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('time_entries', function (Blueprint $table) {
            $table->dropColumn('auto_corrected');
        });
    }
};
