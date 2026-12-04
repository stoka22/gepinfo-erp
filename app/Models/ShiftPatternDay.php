<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShiftPatternDay extends Model
{
    protected $fillable = ['shift_pattern_id', 'day_of_week', 'valid_from', 'valid_to', 'start_time', 'end_time'];

    protected $casts = [
        'valid_from' => 'date',
        'valid_to'   => 'date',
    ];

    public function shiftPattern(): BelongsTo
    {
        return $this->belongsTo(ShiftPattern::class);
    }

    public static function dayMap(): array
    {
        return [0 => 'Hétfő', 1 => 'Kedd', 2 => 'Szerda', 3 => 'Csütörtök', 4 => 'Péntek', 5 => 'Szombat', 6 => 'Vasárnap'];
    }
}
