<?php

namespace App\Http\Controllers\Api;

use App\Enums\TimeEntryStatus;
use App\Enums\TimeEntryType;
use App\Http\Controllers\Controller;
use App\Models\Card;
use App\Models\TerminalWebhookFailure;
use App\Models\TimeEntry;
use App\Models\User;
use App\Services\Attendance\StalePresenceCloser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Carbon\Carbon;

class TerminalWebhookController extends Controller
{
    /** Egymás után túl gyorsan (pl. véletlen dupla koppintás) érkező esemény eldobásának ablaka. */
    private const DEBOUNCE_SECONDS = 120;

    public function __construct(private StalePresenceCloser $closer)
    {
    }

    public function store(Request $request): JsonResponse
    {
        $token = $request->header('X-Auth-Token');
        if (!$token || !hash_equals((string) config('services.terminal.secret'), $token)) {
            $this->logEvent($request, 'unauthorized', 401, 'Hiányzó vagy hibás X-Auth-Token.');
            return response()->json(['ok' => false, 'error' => 'unauthorized'], 401);
        }

        try {
            $data = $request->validate([
                'card_uid'   => ['required', 'string'],
                'direction'  => ['required', 'in:in,out'],
                'timestamp'  => ['required', 'date'],
                'event_id'   => ['nullable', 'string'], // opcionális, de erősen ajánlott dedup-hoz
                'location'   => ['nullable', 'string', 'max:255'], // bejelentkezési helyszín (több telephely esetén)
            ]);
        } catch (ValidationException $e) {
            $this->logEvent($request, 'validation', 422, json_encode($e->errors(), JSON_UNESCAPED_UNICODE));
            throw $e;
        }

        $card = Card::with('employee')
            ->where('uid', $data['card_uid'])
            ->whereNotNull('employee_id')
            ->first();

        if (!$card || !$card->employee) {
            Log::warning('Terminal webhook: unknown or unassigned card', ['card_uid' => $data['card_uid']]);
            $this->logEvent($request, 'unknown_card', 404, 'A kártya nem ismert, vagy nincs dolgozóhoz rendelve.');
            return response()->json(['ok' => false, 'error' => 'unknown_card'], 404);
        }

        $employee = $card->employee;
        // Ha a szolgáltató UTC-t vagy más eltolást küld (pl. "...Z"), konvertáljuk az alkalmazás
        // időzónájára, hogy a start_time/end_time mindig helyi (magyar) időt tükrözzön.
        $ts = Carbon::parse($data['timestamp'])->setTimezone(config('app.timezone'));

        // Idempotencia: ha a szolgáltató küld event_id-t, és már feldolgoztuk, ne duplikáljunk.
        if (!empty($data['event_id'])) {
            $exists = TimeEntry::where('employee_id', $employee->id)
                ->where('note', 'like', '%terminal_event_id=' . $data['event_id'] . '%')
                ->exists();
            if ($exists) {
                $this->logEvent($request, 'duplicate', 200, 'Már feldolgozott event_id, nem duplikáltuk.');
                return response()->json(['ok' => true, 'duplicate' => true]);
            }
        }

        $requestedBy = $employee->account_user_id
            ?? User::where('company_id', $employee->company_id)->where('role', 'admin')->value('id')
            ?? User::where('role', 'admin')->value('id');

        if (!$requestedBy) {
            Log::error('Terminal webhook: no fallback user found for requested_by', ['employee_id' => $employee->id]);
            $this->logEvent($request, 'no_system_user', 500, 'Nincs elérhető rendszerfelhasználó (requested_by) ehhez a dolgozóhoz.');
            return response()->json(['ok' => false, 'error' => 'no_system_user'], 500);
        }

        $note = !empty($data['event_id']) ? 'terminal_event_id=' . $data['event_id'] : null;

        // A szolgáltató saját be-/kilépés állapota megbízhatatlan -- a terminál rendszere napokig
        // "bejelentkezve" tud tartani egy kártyát, úgyhogy a mezőben kapott direction nem jelenti
        // megbízhatóan azt, hogy a dolgozó ténylegesen éppen érkezett vagy távozott. A tényleges
        // irányt MI döntjük el, kizárólag a saját állapotunk (van-e friss nyitott bejegyzés) és az
        // esemény időbélyege alapján; a nyers direction-t csak megőrizzük (ld. $note /
        // terminal_event_id, amiben a szolgáltató saját event-azonosítója benne van), a logikában
        // nem használjuk fel. Élesben azonosítva: Csiszár Józsefné, 2026-11-06 — a korábbi,
        // dátum-alapú "2 napos ablak" engedte, hogy egy 2 nappal később érkező, a szolgáltató
        // által "kilépés"-nek címkézett esemény tévesen zárjon le egy elfelejtett kilépésű, azóta
        // is nyitva álló bejegyzést, 72 órás "ledolgozott időt" generálva egyetlen napra.
        $baseQuery = fn (): Builder => TimeEntry::where('employee_id', $employee->id)
            ->where('type', TimeEntryType::Presence->value)
            // A worklog-importból származó, szándékosan nyitva hagyott régi sorokat (lásd
            // AutoCheckoutStalePresence) a terminál nem veheti figyelembe aktuális állapotként.
            ->where(fn ($q) => $q->whereNull('entry_method')->orWhere('entry_method', '!=', 'worklog-import'));

        // Debounce: egy véletlen dupla koppintás (pár másodperc/perc) ne válthasson irányt --
        // a dolgozó legutóbb érintett bejegyzéséhez (nyitva: a kezdete, lezárva: a vége) képest
        // túl közeli eseményt egyszerűen eldobjuk.
        $latestEntry = $baseQuery()->orderByDesc('id')->first();
        if ($latestEntry) {
            $lastTouchedAt = $latestEntry->end_time
                ? Carbon::parse($latestEntry->end_date->toDateString() . ' ' . $latestEntry->end_time->format('H:i:s'))
                : $this->closer->startedAt($latestEntry);

            if (abs($lastTouchedAt->diffInSeconds($ts, false)) <= self::DEBOUNCE_SECONDS) {
                $this->logEvent($request, 'debounced', 200, 'Túl közeli ismételt koppintás, figyelmen kívül hagyva.');
                return response()->json(['ok' => true, 'ignored' => 'debounced']);
            }
        }

        $open = $baseQuery()->whereNull('end_time')->whereNull('end_date')->orderByDesc('id')->first();

        if ($open && $this->closer->closeIfStale($open, $ts)) {
            // Elavult (12 óránál régebb óta nyitva álló) bejegyzés — lezártuk, úgy tekintjük,
            // mintha a dolgozónak NEM lenne jelenleg nyitott jelenléte.
            $open = null;
        }

        if ($open) {
            // Van friss nyitott bejegyzés -> ez az esemény a kilépés.
            // A note-hoz HOZZÁFŰZZÜK (nem felülírjuk!) ennek az eseménynek az event_id-ját, hogy a
            // belépés eredeti terminal_event_id-ja megmaradjon a dedup-hoz — ellenkező esetben egy
            // utólag megismételt belépés-esemény már nem lenne felismerhető duplikátumként, mert a
            // note időközben a kilépés event_id-jára cserélődött volna.
            $combinedNote = $note ? trim(($open->note ? $open->note . ';' : '') . $note) : $open->note;

            $open->update([
                'end_date' => $ts->toDateString(),
                'end_time' => $ts->format('H:i:s'),
                'status'   => TimeEntryStatus::CheckedOut->value,
                'note'     => $combinedNote,
            ]);

            $this->logEvent($request, 'ok', 200, 'Kilépés rögzítve: ' . $employee->name);
        } else {
            // Nincs friss nyitott bejegyzés -> ez az esemény a belépés.
            TimeEntry::create([
                'employee_id'  => $employee->id,
                'company_id'   => $employee->company_id,
                'type'         => TimeEntryType::Presence->value,
                'status'       => TimeEntryStatus::CheckedIn->value,
                'start_date'   => $ts->toDateString(),
                'start_time'   => $ts->format('H:i:s'),
                'end_date'     => null,
                'end_time'     => null,
                'hours'        => null,
                'note'         => $note,
                'location'     => $data['location'] ?? null,
                'requested_by' => $requestedBy,
                'approved_by'  => $requestedBy,
            ]);

            $this->logEvent($request, 'ok', 200, 'Belépés rögzítve: ' . $employee->name);
        }

        return response()->json(['ok' => true]);
    }

    /**
     * Minden beérkező terminál-kérést rögzít (siker és hiba egyaránt), hogy a vezérlőpulton
     * és a "Webhook napló" listában a teljes adatfolyam látható legyen, nem csak a hibák.
     */
    protected function logEvent(Request $request, string $errorCode, int $httpStatus, ?string $message = null): void
    {
        try {
            $payload = $request->all();

            TerminalWebhookFailure::create([
                'error_code'  => $errorCode,
                'http_status' => $httpStatus,
                'card_uid'    => $payload['card_uid'] ?? null,
                'direction'   => $payload['direction'] ?? null,
                'message'     => $message,
                'payload'     => $payload,
                'ip_address'  => $request->ip(),
                'created_at'  => now(),
            ]);
        } catch (\Throwable $e) {
            // A diagnosztikai naplózás sosem akaszthatja meg a tényleges válasz visszaküldését.
            Log::error('Terminal webhook: failed to record failure log entry', ['exception' => $e->getMessage()]);
        }
    }
}
