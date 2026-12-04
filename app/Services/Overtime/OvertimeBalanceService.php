<?php

namespace App\Services\Overtime;

use App\Enums\TimeEntryStatus;
use App\Enums\TimeEntryType;
use App\Models\Employee;
use App\Models\OvertimeBalance;
use App\Models\TimeEntry;
use App\Support\TimeRounding;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class OvertimeBalanceService
{
    /** Standard munkanap hossza percben: 8 óra 30 perc — alapérték, ha a dolgozóhoz nincs kvóta. */
    public const STANDARD_WORKDAY_MINUTES = 510;

    /** Alapértelmezett napi kötelező munkaidő percben (8 óra), ha a dolgozóhoz nincs beállítva. */
    public const DEFAULT_DAILY_QUOTA_MINUTES = 480;

    /** A dolgozó napi kvótája fölötti "engedélyezett" ráadás percben, ami még nem túlóra (a küszöb része). */
    public const STANDARD_BUFFER_MINUTES = 30;

    /** Kijelentkezési hibahatár percben: ennyi korábbi távozás még nem számít hiánynak. */
    public const EARLY_DEPARTURE_TOLERANCE_MINUTES = 2;

    /** Túlóra hibahatár percben: a küszöb utáni idő csak eddig a percig türelmi idő, e fölött a teljes eltérés túlórának számít. */
    public const OVERTIME_TOLERANCE_MINUTES = 10;

    /**
     * A dolgozó napi túlóra-küszöbe percben: napi kötelező munkaidő + 30 perc puffer.
     * Pl. 6 órára kötelezett dolgozónál a küszöb 6:30 — ebből a deltaMinutes() 10 perc
     * türelmi idővel (azaz 6:40-től) számol tényleges túlórát, visszamenőlegesen 6:30-tól.
     */
    public function standardMinutesFor(?Employee $employee): int
    {
        $quotaMinutes = $employee?->daily_quota_hours !== null
            ? (int) round(((float) $employee->daily_quota_hours) * 60)
            : self::DEFAULT_DAILY_QUOTA_MINUTES;

        return $quotaMinutes + self::STANDARD_BUFFER_MINUTES;
    }

    /** A jelenléti bejegyzés ledolgozott ideje percben, éjszakába nyúlást kezelve. */
    public function workedMinutes(TimeEntry $entry): int
    {
        $start = Carbon::parse($entry->start_date->toDateString() . ' ' . $entry->start_time->format('H:i:s'));
        $end = Carbon::parse($entry->end_date->toDateString() . ' ' . $entry->end_time->format('H:i:s'));

        if ($end->lessThan($start)) {
            $end = $end->copy()->addDay();
        }

        return max(0, $start->diffInMinutes($end));
    }

    /**
     * A napi eltérés a standard munkaidőtől (pozitív = túlóra, negatív = hiány).
     * Hibahatárok (küszöbök, nem levonások): a hibahatáron belüli eltérés 0-nak számít,
     * afölött viszont a teljes (küszöbtől számított) eltérés túlóra/hiány, visszamenőlegesen.
     * - Korai távozás: EARLY_DEPARTURE_TOLERANCE_MINUTES percig nem számít hiánynak.
     * - Túlóra: OVERTIME_TOLERANCE_MINUTES percig nem számít túlórának.
     *
     * @param  int|null  $standardMinutes  a dolgozó saját küszöbe (ld. standardMinutesFor());
     *                                     ha nincs megadva, az alapértelmezett 8:30-as küszöböt használja.
     */
    public function deltaMinutes(int $workedMinutes, ?int $standardMinutes = null): int
    {
        $standard = $standardMinutes ?? self::STANDARD_WORKDAY_MINUTES;
        $delta = $workedMinutes - $standard;

        if ($delta < 0 && $delta >= -self::EARLY_DEPARTURE_TOLERANCE_MINUTES) {
            return 0;
        }

        if ($delta > 0 && $delta <= self::OVERTIME_TOLERANCE_MINUTES) {
            return 0;
        }

        return $delta;
    }

    /**
     * Egy adott nap Presence-szakaszai időrendi sorrendben (a raw/tényleges kezdést nézve).
     * A sorrend határozza meg, melyik szakasz számít a nap "elsőnek" (ld. effectiveStartLabel).
     *
     * @param  Collection<int, TimeEntry>  $entriesForDay  a nap ÖSSZES (nyitott is) Presence szakasza
     * @return Collection<int, TimeEntry>
     */
    public function sortEntriesForDay(Collection $entriesForDay): Collection
    {
        return $entriesForDay
            ->filter(fn (TimeEntry $e) => $e->start_date && $e->start_time)
            ->sortBy(fn (TimeEntry $e) => ($e->raw_start_time ?? $e->start_time)->format('H:i:s'))
            ->values();
    }

    /**
     * A jelenléti íven MEGJELENÍTENDŐ kezdési idő "H:i" alakban — mindig a nyers,
     * tényleges bejelentkezés, kerekítés nélkül. FONTOS: ez a "kijelzett" idő, NEM a
     * túlóra-elszámoláshoz használt "műszakkezdés" — azt ld. segmentMinutesForDay(),
     * ami a nap első szakaszánál külön, csak a számításhoz kerekít.
     */
    public function effectiveStartLabel(TimeEntry $entry, bool $isFirstOfDay): string
    {
        $rawStart = $entry->raw_start_time ?? $entry->start_time;

        return $rawStart->format('H:i');
    }

    /**
     * Egy nap összes lezárt (be- és kilépéssel is rendelkező) jelenlét-szakaszának [kezdés, vég]
     * Carbon-intervalluma, ugyanazzal a "műszakkezdés" (nap első szakaszánál fél órára felfelé
     * kerekített kezdés) és éjszakába-nyúlás logikával, amit a segmentMinutesForDay() is használ –
     * ezt a két metódus (per-szakasz hossz, ill. a napi UNIÓ hossza) közösen építi a régi
     * kettős számítás (és az abból eredő eltérés-lehetőség) elkerülésére.
     *
     * @param  Collection<int, TimeEntry>  $entriesForDay
     * @param  Employee|null  $employee  ha a NAP DÁTUMÁRA (ld. Employee::shiftPatternOn()) van
     *                                    érvényes műszakrendje, a nap első szakaszának kezdése a
     *                                    műszak hivatalos kezdetéig korlátozódik (nem azon túl),
     *                                    ha a dolgozó korábban érkezett annál – a fél órás
     *                                    kerekítés (lásd lent) enélkül a műszakkezdéshez közeli,
     *                                    de korábbi érkezést is részben ledolgozottnak számolná
     *                                    (pl. 06:00-ás műszaknál 05:29 -> 05:30-ra kerekítve). A
     *                                    dátum-alapú feloldás (statikus shift_pattern_id helyett)
     *                                    azért kell, mert egy kéthetente változó műszak (pl.
     *                                    napnyugtakor záró délutános péntek) esetén a múltbeli
     *                                    napokra a MÚLTBAN érvényes idősávval kell számolni.
     * @return array<int, array{start: Carbon, end: Carbon}>  spl_object_id($entry) => intervallum
     */
    private function closedIntervalsForDay(Collection $entriesForDay, ?Employee $employee = null): array
    {
        $sorted = $this->sortEntriesForDay($entriesForDay);
        $shiftStartHm = null;
        if ($employee && $sorted->isNotEmpty()) {
            $firstDate = $sorted->first()->start_date;
            $pattern = $employee->shiftPatternOn($firstDate);
            // dayOfWeekIso: 1=hétfő..7=vasárnap -> ugyanaz a 0=hétfő..6=vasárnap konvenció, mint a
            // ShiftPattern napi felülbírálásainál (pl. péntek önálló kezdése), ld. startTimeForDow().
            $rawPatternStart = $pattern?->startTimeForDow($firstDate->dayOfWeekIso - 1, $firstDate);
            $shiftStartHm = $rawPatternStart ? substr($rawPatternStart, 0, 5) : null;
        }

        $result = [];
        foreach ($sorted as $i => $entry) {
            if (! $entry->end_date || ! $entry->end_time) {
                continue; // nyitott szakasz: számít a sorrendbe, de nincs ledolgozott ideje
            }

            $rawStartHm = ($entry->raw_start_time ?? $entry->start_time)->format('H:i');
            $rawStart = Carbon::parse($entry->start_date->toDateString() . ' ' . $rawStartHm . ':00');
            $end = Carbon::parse($entry->end_date->toDateString() . ' ' . $entry->end_time->format('H:i:s'));

            // Az éjszakába nyúlást a NYERS (kerekítetlen) kezdéssel dőntjük el, MIELŐTT bármit
            // kerekítenénk – különben egy rövid, aznapi szakasznál a lentebb felkerekített
            // "műszakkezdés" tévesen a kilépés UTÁNRA eshet, és ez az ág hamisan majdnem egy
            // teljes napot (~24 órát) adna hozzá a ledolgozott időhöz.
            if ($end->lessThan($rawStart)) {
                $end = $end->copy()->addDay();
            }

            if ($i === 0 && $shiftStartHm !== null && $rawStartHm < $shiftStartHm) {
                $startHm = $shiftStartHm;
            } else {
                $startHm = $i === 0 ? TimeRounding::roundStartUpToHalfHour($rawStartHm) : $rawStartHm;
            }
            $start = Carbon::parse($entry->start_date->toDateString() . ' ' . $startHm . ':00');
            if ($start->lessThan($rawStart)) {
                // A fél órás kerekítés éjfélen túlra csúszott (pl. 23:45 -> 00:00) – a kerekített
                // kezdés emiatt valójában a KÖVETKEZŐ napra esik, nem a nyers kezdéssel azonos napra.
                $start = $start->addDay();
            }

            $result[spl_object_id($entry)] = ['start' => $start, 'end' => $end];
        }

        return $result;
    }

    /**
     * Egy nap összes lezárt (be- és kilépéssel is rendelkező) jelenlét-szakaszának ledolgozott
     * ideje percben, SZAKASZONKÉNT — a NAP ELSŐ szakaszánál a "műszakkezdés" fél órára
     * felfelé kerekítve (pl. 05:37 -> 06:00; a kijelentkezés innentől számítva kvóta+30
     * perc szünet+10 perc türelmi idő után minősül túlórának), minden további aznapi
     * szakasznál (ebéd utáni visszatérés stb.) és minden kilépésnél percre pontosan,
     * kerekítés nélkül. Forrástól függetlenül érvényes (kioszk, import, kézi rögzítés
     * egyaránt) — ez KIZÁRÓLAG a számításra vonatkozik, a kijelzett érkezési időt (ld.
     * effectiveStartLabel()) nem érinti.
     *
     * FONTOS: ez a SZAKASZONKÉNTI hossz (pl. az egyes bejegyzések "hours" mezőjéhez, vagy a
     * részletes jelenléti ív soraihoz) – ha a nap szakaszai ÁTFEDIK vagy EGYMÁSBA ÁGYAZOTTAK
     * (ld. totalWorkedMinutesForDay()), ennek az összege TÖBBSZÖRÖSEN számolná ugyanazt az
     * időt, ezért a napi küszöbhöz/túlórához SOSEM ezt kell összegezni, hanem a
     * totalWorkedMinutesForDay() unió-hosszát.
     *
     * @param  Collection<int, TimeEntry>  $entriesForDay  a nap ÖSSZES (nyitott is) Presence szakasza –
     *                                                       a nyitottak is kellenek a helyes sorrendhez,
     *                                                       még ha nincs is ledolgozott percük.
     * @return array<int, int>  spl_object_id($entry) => ledolgozott percek
     */
    public function segmentMinutesForDay(Collection $entriesForDay, ?Employee $employee = null): array
    {
        $result = [];
        foreach ($this->closedIntervalsForDay($entriesForDay, $employee) as $id => $interval) {
            // A kerekítés a napon belül a kilépés fölé csúsztathatja a kezdést (pl. nagyon rövid
            // szakasznál) – ilyenkor 0 a ledolgozott idő, nem negatív. A Carbon diffInMinutes()
            // alapból abszolút értéket ad vissza, ezért itt explicit előjeles különbség kell,
            // hogy a max(0, ...) ténylegesen hatni tudjon.
            $result[$id] = (int) max(0, $interval['start']->diffInMinutes($interval['end'], absolute: false));
        }

        return $result;
    }

    /**
     * Egy nap összes lezárt (be- és kilépéssel is rendelkező) jelenlét-szakaszának együttes
     * ledolgozott ideje percben — a szakaszok [kezdés, vég] intervallumainak UNIÓJA, NEM az
     * egyéni hosszak összege. A napi küszöböt és a hibahatárokat mindig erre kell alkalmazni,
     * NEM a segmentMinutesForDay() egyszerű összegére.
     *
     * A különbség akkor számít, ha egy napra TÖBB, EGYMÁST ÁTFEDŐ/EGYMÁSBA ÁGYAZOTT szakasz
     * jut — pl. egy teljes műszakot lefedő összegző bejegyzés MELLETT, ugyanazon az idősávon
     * BELÜL, egy több-olvasós telephely (csarnok/raktár közti kapu-áthaladások) granulátumban
     * exportált rövid ki-/belépései. A régi (egyszerű összegzés) logika ilyenkor a már lefedett
     * időt TÖBBSZÖRÖSEN számolta bele a napi ledolgozott időbe — élesben azonosítva: Égi Ferenc
     * 2026-08-27-i napja, ahol egy 8:30-ás (0 percnyi túlórát adó) műszak mellé 10 db, a
     * műszakon belüli rövid szakasz +4:11 hamis túlórát adott hozzá. A "hagyományos" több
     * be-/kilépéses nap (pl. valódi ebédszünet előtt/után, EGYMÁS UTÁN, nem egymásba ágyazva)
     * viselkedése változatlan marad, mert ott az unió hossza megegyezik az egyszerű összeggel.
     *
     * @param  Collection<int, TimeEntry>  $entriesForDay  a nap ÖSSZES (nyitott is) Presence szakasza
     */
    public function totalWorkedMinutesForDay(Collection $entriesForDay, ?Employee $employee = null): int
    {
        $intervals = $this->closedIntervalsForDay($entriesForDay, $employee);
        if (empty($intervals)) {
            return 0;
        }

        $ranges = array_values(array_filter(
            array_map(fn (array $iv) => [$iv['start']->getTimestamp(), $iv['end']->getTimestamp()], $intervals),
            fn (array $r) => $r[1] > $r[0] // kerekítés miatt 0/negatív hosszú szakasz nem ad hozzá semmit
        ));

        if (empty($ranges)) {
            return 0;
        }

        usort($ranges, fn (array $a, array $b) => $a[0] <=> $b[0]);

        $merged = [$ranges[0]];
        foreach (array_slice($ranges, 1) as [$start, $end]) {
            $lastIndex = count($merged) - 1;
            if ($start <= $merged[$lastIndex][1]) {
                $merged[$lastIndex][1] = max($merged[$lastIndex][1], $end);
            } else {
                $merged[] = [$start, $end];
            }
        }

        $totalSeconds = array_sum(array_map(fn (array $r) => $r[1] - $r[0], $merged));

        return (int) round($totalSeconds / 60);
    }

    /**
     * [rendes_percek, túlóra_percek] egy napi ledolgozott idő alapján.
     *
     * @param  int|null  $standardMinutes  ld. deltaMinutes()
     */
    public function splitMinutes(int $workedMinutes, ?int $standardMinutes = null): array
    {
        $standard = $standardMinutes ?? self::STANDARD_WORKDAY_MINUTES;
        $regular = min($workedMinutes, $standard);
        $overtime = max(0, $workedMinutes - $standard);
        return [$regular, $overtime];
    }

    /**
     * Göngyölt egyenleg módosítása; a keret negatív is lehet.
     *
     * @deprecated Relatív (increment-alapú) módosítás -- kötegelt műveleteknél (tömeges
     * import, tömeges jóváhagyás) bizonyítottan elcsúszhat, mert minden hívás a MÁR
     * eltárolt (esetleg épp egy másik, ugyanabban a kötegben futó mentés által még nem
     * konzisztens) értékhez képest számol. Élesben azonosítva (2026-09): egy dolgozó
     * egyenlege 173 órával tért el a saját bejegyzéseinek tényleges összegétől, az
     * eltérés egy tömeges importon és egy tömeges admin-műveleten belül, pár másodperc
     * alatt, kaotikus fel-le ugrálásokkal keletkezett. Új kód helyette a
     * recomputeBalance()-t használja, ami mindig NULLÁRÓL, a tényleges bejegyzésekből
     * számolja újra a teljes egyenleget -- ez kötegelt/ismételt hívás esetén is mindig
     * a helyes végeredményhez konvergál, sosem halmozódik hiba. Csak a
     * RecomputeOvertimeBalances parancs korábbi (már lecserélt) hívásai és esetleges
     * régi migrációk/seederek miatt maradt itt, ne használd új kódban.
     */
    public function applyDelta(int $employeeId, ?int $companyId, int $deltaMinutes): OvertimeBalance
    {
        $balance = OvertimeBalance::firstOrCreate(
            ['employee_id' => $employeeId],
            ['company_id' => $companyId, 'balance_minutes' => 0]
        );

        $balance->increment('balance_minutes', $deltaMinutes);

        return $balance->fresh();
    }

    /**
     * Göngyölt egyenleg NULLÁRÓL történő újraszámolása a dolgozó ÖSSZES (jelenlét-alapú
     * napi eltérés + jóváhagyott, túlóra-keret terhére elszámolt) bejegyzéséből -- ez a
     * kanonikus, önjavító módszer az applyDelta() relatív increment helyett: mivel
     * mindig a TÉNYLEGES adatbázis-állapotból számol abszolút végeredményt (nem egy
     * korábbi, esetleg már elcsúszott értékhez ad hozzá), kötegelt/ismételt hívás esetén
     * is mindig a helyes összeghez konvergál, sosem halmozhat hibát.
     */
    public function recomputeBalance(int $employeeId, ?int $companyId): OvertimeBalance
    {
        $presenceMinutes = (int) TimeEntry::query()
            ->where('employee_id', $employeeId)
            ->where('type', TimeEntryType::Presence->value)
            ->sum('overtime_delta_minutes');

        $consumptionMinutes = (int) TimeEntry::query()
            ->where('employee_id', $employeeId)
            ->where('type', TimeEntryType::Overtime->value)
            ->where('status', TimeEntryStatus::Approved->value)
            ->get()
            ->sum(fn (TimeEntry $e) => (int) round(((float) $e->hours) * 60));

        $balance = OvertimeBalance::firstOrCreate(
            ['employee_id' => $employeeId],
            ['company_id' => $companyId, 'balance_minutes' => 0]
        );

        $balance->company_id = $companyId ?? $balance->company_id;
        $balance->balance_minutes = $presenceMinutes + $consumptionMinutes;
        $balance->save();

        return $balance->fresh();
    }
}
