<?php

namespace App\Console\Commands;

use App\Http\Controllers\Api\TerminalWebhookController;
use App\Models\Card;
use App\Models\TerminalWebhookFailure;
use App\Models\TimeEntry;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Egyszeri adatjavítás: a kártya-regisztráció előtt "unknown_card" hibával elutasított
 * terminál-események ("eddig nem párosított webhook-ok") azóta dolgozóhoz rendelt
 * kártyáinak visszamenőleges feldolgozása. A régi, elutasított eseményt a tárolt nyers
 * payload-ból (TerminalWebhookFailure::payload) újraépítjük, és IDŐRENDBEN visszajátsszuk
 * a valódi TerminalWebhookController::store()-on -- nem duplikáljuk a pár(osít)ási logikát,
 * pontosan úgy épül fel a be-/kilépés-lánc, mintha az esemény annak idején sikerült volna.
 *
 * A visszajátszás után a korábban, a hiányzó adat miatt létrehozott "missing-day"
 * szabadság-jelölőket (ld. FlagMissingPresenceDays) töröljük azokra a napokra, amikre
 * most már valódi jelenlét-bejegyzés született -- különben a két bejegyzés egymás
 * mellett, ellentmondóan maradna a jelenléti íven.
 */
class ReprocessUnpairedWebhooks extends Command
{
    protected $signature = 'webhook:reprocess-unknown-cards {--apply : Tényleges mentés -- nélküle csak száraz futás (dry-run)}';
    protected $description = 'Azóta dolgozóhoz rendelt kártyák korábbi "unknown_card" terminál-eseményeinek visszamenőleges feldolgozása';

    public function handle(TerminalWebhookController $controller): int
    {
        $apply = (bool) $this->option('apply');

        $uids = TerminalWebhookFailure::where('error_code', 'unknown_card')->distinct()->pluck('card_uid');

        DB::beginTransaction();

        $totalCreated = 0;
        $touchedEmployeeIds = [];

        foreach ($uids as $uid) {
            $card = Card::with('employee')->where('uid', $uid)->whereNotNull('employee_id')->first();
            if (!$card || !$card->employee) {
                $this->line("KIHAGYVA (kártya {$uid}): még mindig nincs dolgozóhoz rendelve.");
                continue;
            }

            $before = TimeEntry::where('employee_id', $card->employee_id)->count();

            $failures = TerminalWebhookFailure::where('error_code', 'unknown_card')
                ->where('card_uid', $uid)
                ->get()
                ->sortBy(fn (TerminalWebhookFailure $f) => Carbon::parse($f->payload['timestamp']))
                ->values();

            foreach ($failures as $failure) {
                $payload = $failure->payload;
                $request = Request::create('/api/terminal-webhook', 'POST', $payload, [], [], [
                    'HTTP_X-Auth-Token' => config('services.terminal.secret'),
                ]);
                $controller->store($request);
            }

            $after = TimeEntry::where('employee_id', $card->employee_id)->count();
            $diff = $after - $before;
            $totalCreated += $diff;
            $touchedEmployeeIds[] = $card->employee_id;

            $this->line("{$card->employee->name}: {$failures->count()} esemény -> {$diff} új bejegyzés.");
        }

        $cleaned = 0;
        foreach (array_unique($touchedEmployeeIds) as $employeeId) {
            $placeholders = TimeEntry::where('employee_id', $employeeId)
                ->where('entry_method', 'missing-day')
                ->get();

            foreach ($placeholders as $placeholder) {
                $hasRealEntry = TimeEntry::where('employee_id', $employeeId)
                    ->where(fn ($q) => $q->whereNull('entry_method')->orWhere('entry_method', '!=', 'missing-day'))
                    ->whereDate('start_date', $placeholder->start_date->toDateString())
                    ->exists();

                if ($hasRealEntry) {
                    $this->line("TÖRÖLVE (elavult 'hiányzó nap' jelölő): dolgozó #{$employeeId}, {$placeholder->start_date->toDateString()}");
                    $placeholder->delete();
                    $cleaned++;
                }
            }
        }

        if ($apply) {
            DB::commit();
            $this->info("KÉSZ, mentve. Összesen {$totalCreated} új bejegyzés, {$cleaned} elavult jelölő törölve.");
        } else {
            DB::rollBack();
            $this->info("DRY-RUN, nem mentve. Összesen {$totalCreated} új bejegyzés, {$cleaned} elavult jelölő törlődne.");
        }

        return self::SUCCESS;
    }
}
