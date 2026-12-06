<?php

namespace App\Console\Commands;

use App\Enums\TimeEntryStatus;
use App\Enums\TimeEntryType;
use App\Models\TimeEntry;
use App\Services\Attendance\StalePresenceCloser;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Console\Command;

/**
 * Egyszeri adatjavítás a 2026-11-06-i incidens (Csiszár Józsefné) óta azonosított, a régi
 * (direction-alapú, dátum-ablakos) terminál-webhook logika által tévesen összepárosított
 * jelenlét-bejegyzésekre -- ld. StalePresenceCloser / TerminalWebhookController. Egy ilyen
 * bejegyzés két, valójában különböző napi esemény (egy elfelejtett kilépésű nyitott bejegyzés
 * + egy ÚJABB, a régi logika által hozzá tévesen párosított esemény) összeolvadásából áll; a
 * start_time/end_time pontosan a két eredeti esemény időbélyege, csak a köztük levő ~12 óránál
 * hosszabb rés hamis "ledolgozott idő"-ként jelenik meg.
 *
 * Csak az EGYÉRTELMŰ eseteket javítja automatikusan (legfeljebb 48 óra rés -- ez pontosan egy
 * elmulasztott be-/kilépésnek felel meg): a bejegyzést a StalePresenceCloser ugyanazon
 * szabálya szerint kezdés+12 órára zárja (needs_review + auto_corrected), majd a MÁSIK felét
 * egy új, nyitott bejegyzésként hozza létre az eredeti végénél -- pontosan azt, amit az immár
 * élesített webhook-logika is tenne, ha ez az esemény ma érkezne. 48 óránál hosszabb rés esetén
 * (több nap is hiányozhat, nem rekonstruálható biztonsággal) csak needs_review-ra jelöli, az
 * adatot nem módosítja.
 */
class FixNovemberStalePairing extends Command
{
    protected $signature = 'attendance:fix-stale-pairing {--year=2026} {--month=11} {--apply : Tényleges mentés -- nélküle csak száraz futás (dry-run)}';
    protected $description = 'A régi direction-alapú webhook-logika által tévesen összepárosított jelenlét-bejegyzések egyszeri javítása egy adott hónapra';

    /** Ennél hosszabb rés esetén nem rekonstruálható biztonsággal, csak felülvizsgálatra jelöljük. */
    private const MAX_AUTO_FIX_HOURS = 48;

    public function handle(StalePresenceCloser $closer): int
    {
        $year = (int) $this->option('year');
        $month = (int) $this->option('month');
        $apply = (bool) $this->option('apply');

        $periodStart = Carbon::create($year, $month, 1)->startOfMonth();
        $periodEnd = $periodStart->copy()->endOfMonth();

        $candidates = TimeEntry::query()
            ->where('type', TimeEntryType::Presence->value)
            ->whereBetween('start_date', [$periodStart->toDateString(), $periodEnd->toDateString()])
            ->whereNotNull('end_date')
            ->whereNotNull('end_time')
            ->where(fn ($q) => $q->whereNull('entry_method')->orWhere('entry_method', '!=', 'worklog-import'))
            // Egy ember által már kézzel javított bejegyzésbe (is_modified) ne nyúljunk --
            // azt a döntést a human review már meghozta, akármilyen hosszú is a végeredmény.
            ->where('is_modified', false)
            ->get();

        // A valódi rést a NYERS időbélyegekből számoljuk, nem a tárolt `hours` oszlopból --
        // azt a TimeEntryObserver minden mentéskor felülírja (pl. null-ra, ha >24 óra), ezért
        // nem megbízható forrás egy még nem javított bejegyzés eredeti réséhez.
        $withGap = $candidates->map(fn (TimeEntry $e) => [
            'entry' => $e,
            'gapHours' => $closer->startedAt($e)->diffInMinutes(
                Carbon::parse($e->end_date->toDateString() . ' ' . $e->end_time->format('H:i:s'))
            ) / 60,
        ])->filter(fn (array $row) => $row['gapHours'] > StalePresenceCloser::MAX_OPEN_HOURS);

        $autoFixed = 0;
        $flaggedOnly = 0;

        foreach ($withGap as ['entry' => $entry, 'gapHours' => $hours]) {
            $label = "#{$entry->id} (dolgozó {$entry->employee_id}, {$entry->start_date->toDateString()} {$entry->start_time->format('H:i')} -> {$entry->end_date->toDateString()} {$entry->end_time->format('H:i')}, " . round($hours, 2) . "h)";

            if ($hours > self::MAX_AUTO_FIX_HOURS) {
                $this->line("FELÜLVIZSGÁLANDÓ (rés > 48h, nem javítható automatikusan): {$label}");
                $flaggedOnly++;
                if ($apply) {
                    $entry->needs_review = true;
                    $entry->save();
                }
                continue;
            }

            $this->line("JAVÍTVA (rés <= 48h, egy elmulasztott be-/kilépésnek felel meg): {$label}");
            $autoFixed++;

            if (! $apply) {
                continue;
            }

            DB::transaction(function () use ($entry, $closer) {
                $originalEnd = Carbon::parse($entry->end_date->toDateString() . ' ' . $entry->end_time->format('H:i:s'));

                $closer->closeIfStale($entry, $originalEnd);

                TimeEntry::create([
                    'employee_id'  => $entry->employee_id,
                    'company_id'   => $entry->company_id,
                    'type'         => TimeEntryType::Presence->value,
                    'status'       => TimeEntryStatus::CheckedIn->value,
                    'start_date'   => $originalEnd->toDateString(),
                    'start_time'   => $originalEnd->format('H:i:s'),
                    'end_date'     => null,
                    'end_time'     => null,
                    'hours'        => null,
                    'note'         => "2026. novemberi adatjavítás -- a #{$entry->id} bejegyzésből leválasztott második esemény.",
                    'location'     => $entry->location,
                    'requested_by' => $entry->requested_by,
                    'approved_by'  => $entry->approved_by,
                    'needs_review' => true,
                    'auto_corrected' => true,
                ]);
            });
        }

        $this->info("Automatikusan javítva: {$autoFixed}, csak felülvizsgálatra jelölve: {$flaggedOnly}" . ($apply ? '' : ' (dry-run, --apply nélkül nem mentve)'));

        return self::SUCCESS;
    }
}
