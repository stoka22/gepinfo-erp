<?php

namespace App\Console\Commands;

use App\Enums\TimeEntryStatus;
use App\Enums\TimeEntryType;
use App\Models\Employee;
use App\Models\TimeEntry;
use App\Services\Calendar\WorkdayResolver;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Napi/időszaki ellenőrzés: minden aktív dolgozó minden munkanapjára (a WorkdayResolver
 * szerint -- hétvége/ünnep/áthelyezett munkanap/egyéni műszakminta figyelembevételével),
 * ha a napra EGYETLEN TimeEntry sincs rögzítve (se jelenlét, se szabadság, se táppénz, se
 * igazolatlan távollét), egy "felülvizsgálandó" (status=pending, needs_review=true)
 * Vacation-típusú jelölőt hoz létre -- hogy a hiány a meglévő admin felülvizsgálati sorban
 * (needs_review szűrő) látszódjon, ahelyett hogy csendben, üres cellaként maradna a
 * jelenléti íven.
 *
 * Csak MÚLTBELI (a mai napnál korábbi) napokat jelöl -- a mai nap még nyitott lehet,
 * a dolgozó este még bejelentkezhet -- és csak a dolgozó felvételi dátuma (hired_at)
 * utáni napokat.
 */
class FlagMissingPresenceDays extends Command
{
    protected $signature = 'attendance:flag-missing-days
        {--from= : kezdő dátum (Y-m-d), alapértelmezett: a záró dátum előtti 30. nap}
        {--to= : záró dátum (Y-m-d), alapértelmezett: tegnap}
        {--dry : csak jelentés, nincs írás}';

    protected $description = 'Teljesen üres (semmilyen bejegyzés nélküli) munkanapokra felülvizsgálandó szabadság-jelölőt hoz létre, és törli a már elavult (azóta valódi bejegyzéssel lefedett) jelölőket.';

    public function handle(WorkdayResolver $workdayResolver): int
    {
        $dry = (bool) $this->option('dry');

        $today = CarbonImmutable::today();
        $to = $this->option('to') ? CarbonImmutable::parse($this->option('to')) : $today->subDay();
        if ($to->gte($today)) {
            $to = $today->subDay();
        }
        $from = $this->option('from') ? CarbonImmutable::parse($this->option('from')) : $to->subDays(29);

        if ($from->gt($to)) {
            $this->info('Nincs vizsgálandó időszak (from > to).');

            return self::SUCCESS;
        }

        $created = 0;
        $cleaned = 0;

        // Egy archivált dolgozóra soha többé nem érkezhet valódi bejegyzés, ami a korábbi
        // jelölőket elavulttá tenné -- a lenti fő ciklus Employee::query() viszont (helyesen)
        // kihagyja az archivált dolgozókat, így a jelölőik örökre ottmaradnának. Ezért ezeket
        // itt, feltétel nélkül eltávolítjuk, mielőtt a tényleges (csak aktív dolgozókra
        // vonatkozó) hiányzó nap -- felülvizsgálat logika futna.
        foreach (TimeEntry::whereIn('employee_id', Employee::onlyTrashed()->pluck('id'))->where('entry_method', 'missing-day')->get() as $placeholder) {
            $employeeName = Employee::withTrashed()->find($placeholder->employee_id)?->name;
            $this->line(sprintf('%s: %s -- elavult jelölő törölve (archivált dolgozó)%s', $employeeName, CarbonImmutable::parse($placeholder->start_date)->toDateString(), $dry ? ' (dry-run)' : ''));
            $cleaned++;

            if (! $dry) {
                $placeholder->delete();
            }
        }

        // Alkalmi munkavállalónak nincs rögzített munkarendje/szabadság-jogosultsága -- nem
        // kaphat automatikusan "hiányzó nap -> felülvizsgálandó szabadság" jelölőt.
        foreach (Employee::query()->where('employment_type', '!=', 'casual')->get() as $employee) {
            $hireDate = $employee->hired_at ? CarbonImmutable::parse($employee->hired_at) : null;
            $rangeStart = ($hireDate && $hireDate->gt($from)) ? $hireDate : $from;

            if ($rangeStart->gt($to)) {
                continue;
            }

            // FONTOS: nem elég a start_date-et nézni -- egy több napos szabadság/táppénz
            // EGYETLEN sorként van rögzítve (start_date..end_date), ezért egy ilyen sor
            // puszta start_date-je csak az első napot fedné le, a többit (igazolt
            // távollét ide, EGYETLEN napra sem kapna figyelmeztetést!) tévesen
            // "hiányzó napnak" látná a rendszer.
            $overlapping = TimeEntry::query()
                ->where('employee_id', $employee->id)
                ->where('start_date', '<=', $to->toDateString())
                ->where(function ($q) use ($rangeStart) {
                    $q->where('end_date', '>=', $rangeStart->toDateString())
                        ->orWhere(function ($q2) use ($rangeStart) {
                            $q2->whereNull('end_date')->where('start_date', '>=', $rangeStart->toDateString());
                        });
                })
                ->get(['id', 'start_date', 'end_date', 'entry_method']);

            // $existingDates: BÁRMELY bejegyzés (a saját korábbi jelölőket is beleértve) --
            // ez dönti el, kell-e ÚJ jelölőt hozni. $realCoverageDates: KIZÁRÓLAG a valódi
            // (nem saját jelölő) bejegyzések -- ez dönti el, hogy egy KORÁBBAN létrehozott
            // jelölő elavulttá vált-e azóta, hogy egy valódi bejegyzés (pl. visszamenőlegesen
            // feldolgozott terminál-esemény) megérkezett ugyanarra a napra.
            $existingDates = collect();
            $realCoverageDates = collect();
            foreach ($overlapping as $entry) {
                $entryStart = CarbonImmutable::parse($entry->start_date)->max($rangeStart);
                $entryEnd = CarbonImmutable::parse($entry->end_date ?? $entry->start_date)->min($to);
                for ($day = $entryStart; $day->lte($entryEnd); $day = $day->addDay()) {
                    $existingDates->put($day->toDateString(), true);
                    if ($entry->entry_method !== 'missing-day') {
                        $realCoverageDates->put($day->toDateString(), true);
                    }
                }
            }

            foreach ($overlapping->where('entry_method', 'missing-day') as $placeholder) {
                $dateStr = CarbonImmutable::parse($placeholder->start_date)->toDateString();
                if ($realCoverageDates->has($dateStr)) {
                    $this->line(sprintf('%s: %s -- elavult jelölő törölve (azóta valódi bejegyzés fedi)%s', $employee->name, $dateStr, $dry ? ' (dry-run)' : ''));
                    $cleaned++;

                    if (! $dry) {
                        // Model-példányon keresztül töröljük (nem whereKey()->delete()-tel), hogy
                        // a törlés az Auditable trait-en keresztül a napló-táblába is bekerüljön.
                        $placeholder->delete();
                    }
                }
            }

            $d = $rangeStart;
            while ($d->lte($to)) {
                $dateStr = $d->toDateString();

                if (! $existingDates->has($dateStr) && $workdayResolver->isWorkingDayForEmployee($employee, $d)) {
                    $this->line(sprintf('%s: %s -- hiányzó nap, felülvizsgálandó szabadság-jelölő%s', $employee->name, $dateStr, $dry ? ' (dry-run)' : ''));
                    $created++;

                    if (! $dry) {
                        TimeEntry::create([
                            'employee_id'  => $employee->id,
                            'company_id'   => $employee->company_id,
                            'type'         => TimeEntryType::Vacation->value,
                            'status'       => TimeEntryStatus::Pending->value,
                            'start_date'   => $dateStr,
                            'end_date'     => $dateStr,
                            'needs_review' => true,
                            'entry_method' => 'missing-day',
                            'note'         => 'Automatikusan jelölve: nincs rögzített jelenlét/távollét erre a napra.',
                        ]);
                    }
                }

                $d = $d->addDay();
            }
        }

        $this->line('---');
        $this->info(sprintf('Összesen %d hiányzó nap jelölve, %d elavult jelölő törölve.%s', $created, $cleaned, $dry ? ' (DRY-RUN, nem íródott az adatbázisba)' : ''));

        return self::SUCCESS;
    }
}
