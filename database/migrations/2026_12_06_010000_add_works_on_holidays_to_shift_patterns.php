<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shift_patterns', function (Blueprint $table) {
            $table->boolean('works_on_holidays')->default(false)->after('days_mask');
        });
    }

    public function down(): void
    {
        Schema::table('shift_patterns', function (Blueprint $table) {
            $table->dropColumn('works_on_holidays');
        });
    }
};
