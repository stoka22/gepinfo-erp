<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ShiftPattern extends Model
{
    protected $fillable = ['name', 'start_time', 'end_time', 'days_mask', 'works_on_holidays']; // ← add ide!
    protected $casts = ['days_mask' => 'integer', 'works_on_holidays' => 'boolean'];

    public static function dayMap(): array {
        // 1<<0=1=H, 1<<1=2=K, … 1<<6=64=V
        return [1=>'H', 2=>'K', 4=>'Sze', 8=>'Cs', 16=>'P', 32=>'Szo', 64=>'V'];
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(ResourceShiftAssignment::class);
    }

    public function breaks(): HasMany
    {
        return $this->hasMany(ShiftBreak::class, 'shift_pattern_id')->orderBy('start_time');
    }

     /** @return array<int> pl. [1,2,3,4,5] H–P */
    public function getDaysAttribute(): array
    {
        $out = [];
        for ($i = 0; $i <= 6; $i++) {
            if (($this->days_mask & (1 << $i)) !== 0) $out[] = $i;
        }
        return $out;
    }

    /** @param array<int> $days */
    public function setDaysAttribute(array $days): void
    {
        $mask = 0;
        foreach ($days as $d) {
            $d = (int)$d;
            if ($d >=0 && $d <=6) $mask |= (1 << $d);
        }
        $this->attributes['days_mask'] = $mask;
    }

    public function employees(): HasMany
    {
        return $this->hasMany(Employee::class);
    }

    // Elnevezés: NEM "days" -- az már a fenti getDaysAttribute()/setDaysAttribute() virtuális
    // (days_mask-ból számolt tömb) attribútum neve, és Eloquent a magic __get()-ben az accessort
    // előbb találja meg, mint egy ugyanilyen nevű kapcsolat-metódust (ez okozott egy éles hibát:
    // "Call to a member function isNotEmpty() on array" a $this->days hívásnál).
    public function dayOverrides(): HasMany
    {
        return $this->hasMany(ShiftPatternDay::class)->orderBy('day_of_week');
    }

    /**
     * A dow-ra (0=hétfő..6=vasárnap) ÉS a konkrét dátumra vonatkozó nap-specifikus felülbírálás,
     * ha van -- egy napnak több, egymást követő időszakra szóló sora is lehet (pl. a kéthetente
     * változó pénteki idősáv), ezért a dátum dönti el, melyik érvényes. Több egyidejűleg
     * illeszkedő sor esetén a legkésőbbi valid_from nyer.
     */
    public function dayOverride(int $dow, \Carbon\CarbonInterface|string $date): ?ShiftPatternDay
    {
        $dateStr = $date instanceof \Carbon\CarbonInterface ? $date->toDateString() : (string) $date;

        return $this->dayOverrides
            ->where('day_of_week', $dow)
            ->filter(function (ShiftPatternDay $o) use ($dateStr) {
                $fromOk = ! $o->valid_from || $o->valid_from->toDateString() <= $dateStr;
                $toOk = ! $o->valid_to || $o->valid_to->toDateString() >= $dateStr;
                return $fromOk && $toOk;
            })
            ->sortByDesc(fn (ShiftPatternDay $o) => $o->valid_from?->toDateString() ?? '0000-01-01')
            ->first();
    }

    /**
     * Van-e EGYÁLTALÁN nap-specifikus felülbírálás erre a napra (dátumtól függetlenül) --
     * FONTOS: csak az ADOTT nap sorait nézi, nem azt, hogy a mintának van-e bármilyen
     * felülbírálása VALAMELYIK napra (korábbi hiba: egy csak péntekre felvett sor miatt a hétfő
     * is tévesen "nem munkanappá" vált volna). Ha erre a napra nincs felülbírálás, a minta alap
     * days_mask-ja dönt.
     */
    public function appliesToDow(int $dow): bool
    {
        if ($this->dayOverrides->where('day_of_week', $dow)->isNotEmpty()) {
            return true;
        }

        return ($this->days_mask & (1 << $dow)) !== 0;
    }

    /** A dow napon, az adott dátumon érvényes kezdés -- nap-specifikus felülbírálás, vagy ennek hiányában az alap start_time. */
    public function startTimeForDow(int $dow, \Carbon\CarbonInterface|string $date): ?string
    {
        return $this->dayOverride($dow, $date)?->start_time ?? $this->start_time;
    }

    /** A dow napon, az adott dátumon érvényes vég -- nap-specifikus felülbírálás, vagy ennek hiányában az alap end_time. */
    public function endTimeForDow(int $dow, \Carbon\CarbonInterface|string $date): ?string
    {
        return $this->dayOverride($dow, $date)?->end_time ?? $this->end_time;
    }

    public function getDaysLabelAttribute(): string {
        $labels = [];
        foreach (self::dayMap() as $bit => $label) {
            if (($this->days_mask & $bit) === $bit) $labels[] = $label;
        }
        return $labels ? implode(', ', $labels) : '—';
    }
}
