<?php

use App\Enums\TimeEntryStatus;
use App\Enums\TimeEntryType;
use App\Models\Card;
use App\Models\Company;
use App\Models\Employee;
use App\Models\TerminalWebhookFailure;
use App\Models\TimeEntry;
use App\Models\User;

function terminalEvent(array $overrides = []): array
{
    return array_merge([
        'card_uid'  => 'CARD-1',
        'direction' => 'in',
        'timestamp' => '2026-01-05 08:00:00',
    ], $overrides);
}

beforeEach(function () {
    config(['services.terminal.secret' => 'test-secret']);

    $this->company = Company::create(['name' => 'Test Kft.']);
    $this->admin = User::factory()->create(['company_id' => $this->company->id, 'role' => 'admin']);
    $this->employee = Employee::create([
        'name' => 'Kovács János',
        'company_id' => $this->company->id,
        'account_user_id' => $this->admin->id,
    ]);
    $this->card = Card::create(['uid' => 'CARD-1', 'employee_id' => $this->employee->id, 'status' => 'assigned']);
});

function postTerminalEvent(array $payload, ?string $token = 'test-secret')
{
    return test()->withHeaders($token ? ['X-Auth-Token' => $token] : [])
        ->postJson('/api/terminal/event', $payload);
}

it('rejects requests with a missing or wrong auth token', function () {
    postTerminalEvent(terminalEvent(), null)->assertStatus(401);
    postTerminalEvent(terminalEvent(), 'wrong')->assertStatus(401);
});

it('rejects an unknown card uid', function () {
    postTerminalEvent(terminalEvent(['card_uid' => 'NOPE']))
        ->assertStatus(404)
        ->assertJson(['ok' => false, 'error' => 'unknown_card']);
});

it('creates an open presence entry on check-in', function () {
    postTerminalEvent(terminalEvent())->assertOk()->assertJson(['ok' => true]);

    $entry = TimeEntry::where('employee_id', $this->employee->id)->first();
    expect($entry)->not->toBeNull();
    expect($entry->type)->toBe(TimeEntryType::Presence);
    expect($entry->status)->toBe(TimeEntryStatus::CheckedIn);
    expect($entry->end_time)->toBeNull();
});

// Regressziós teszt: a szolgáltató saját "direction" mezője megbízhatatlan (a szolgáltató
// rendszere napokig "bejelentkezve" tud tartani egy kártyát) -- a tényleges be-/kilépés
// irányt a rendszer a saját állapota (van-e friss nyitott bejegyzés) alapján dönti el, a
// direction mezőt csak megőrzi, nem használja fel. Egy pár másodperc/percen belüli ismételt
// koppintást (véletlen dupla olvasás) viszont eldob (debounce), nem váltja az irányt.
it('ignores a same-card event arriving within the debounce window, regardless of its direction', function () {
    postTerminalEvent(terminalEvent())->assertOk();
    postTerminalEvent(terminalEvent(['timestamp' => '2026-01-05 08:01:30']))
        ->assertOk()
        ->assertJson(['ok' => true, 'ignored' => 'debounced']);

    $entry = TimeEntry::where('employee_id', $this->employee->id)->first();
    expect(TimeEntry::where('employee_id', $this->employee->id)->count())->toBe(1);
    expect($entry->status)->toBe(TimeEntryStatus::CheckedIn); // a debounce-olt esemény nem váltott irányt
});

it('toggles to check-out on a second same-card event outside the debounce window, even if the device also calls it "in"', function () {
    postTerminalEvent(terminalEvent())->assertOk();
    postTerminalEvent(terminalEvent(['timestamp' => '2026-01-05 08:05:00'])) // direction: 'in', de már 5 perce nyitva
        ->assertOk();

    $entry = TimeEntry::where('employee_id', $this->employee->id)->first();
    expect(TimeEntry::where('employee_id', $this->employee->id)->count())->toBe(1);
    expect($entry->status)->toBe(TimeEntryStatus::CheckedOut);
});

it('closes the open entry on check-out and computes hours', function () {
    postTerminalEvent(terminalEvent())->assertOk();
    postTerminalEvent(terminalEvent(['direction' => 'out', 'timestamp' => '2026-01-05 16:30:00']))->assertOk();

    $entry = TimeEntry::where('employee_id', $this->employee->id)->first();
    expect($entry->status)->toBe(TimeEntryStatus::CheckedOut);
    expect((float) $entry->hours)->toBe(8.5);
});

it('opens a new check-in when a "check-out" event arrives with no open entry, since direction is not trusted', function () {
    postTerminalEvent(terminalEvent(['direction' => 'out']))->assertOk();

    $entry = TimeEntry::where('employee_id', $this->employee->id)->first();
    expect($entry)->not->toBeNull();
    expect($entry->status)->toBe(TimeEntryStatus::CheckedIn);
    expect($entry->end_time)->toBeNull();
});

// Regressziós teszt a 2026-11-06-i, élesben azonosított hibára (Csiszár Józsefné): egy
// elfelejtett kilépés miatt nyitva maradt bejegyzést a szolgáltató két nappal később küldött
// eseménye tévesen zárt le, 72 órás "ledolgozott időt" generálva. Mostantól egy, az eredeti
// kezdéshez képest 16 óránál régebbi eseményt a párosításkor már nem fogadunk el valódi
// kilépésként: a nyitott bejegyzés a 14 órás becsült határon zárul (felülvizsgálatra
// jelölve), a két nappal később érkező esemény pedig -- mivel nincs TÖBBÉ friss nyitott
// bejegyzés -- egy önálló, új belépésként nyílik meg, nem keveredik össze az előzővel.
it('auto-closes a stale (16h+) open entry instead of wrongly pairing it with a check-out two days later', function () {
    postTerminalEvent(terminalEvent(['timestamp' => '2026-11-06 14:30:00']))->assertOk();

    postTerminalEvent(terminalEvent(['direction' => 'out', 'timestamp' => '2026-11-08 05:00:00']))->assertOk();

    $entries = TimeEntry::where('employee_id', $this->employee->id)->orderBy('id')->get();
    expect($entries)->toHaveCount(2);

    $stale = $entries->first();
    expect($stale->status)->toBe(TimeEntryStatus::CheckedOut);
    expect($stale->needs_review)->toBeTrue();
    expect($stale->start_date->toDateString())->toBe('2026-11-06');
    expect($stale->end_date->toDateString())->toBe('2026-11-07'); // kezdés + 14 óra
    expect((float) $stale->hours)->toBe(14.0);

    $new = $entries->last();
    expect($new->status)->toBe(TimeEntryStatus::CheckedIn);
    expect($new->start_date->toDateString())->toBe('2026-11-08');
});

// A felhasználói visszajelzés alapján: egy 12 órás (vagy annál kicsit hosszabb, de legitim)
// műszak valódi kilépését a rendszer eddig tévesen a 12 órás küszöbbel vágta el, ahelyett hogy
// megvárta/elfogadta volna a tényleges kilépést. Mostantól egy nyitott bejegyzéshez képest
// 16 órán belül érkező esemény -- akár a 14 órás becsült határon túl is -- a VALÓDI
// kilépésnek számít, és nem kerül felülvizsgálatra jelölésre.
it('accepts a real checkout between 14h and 16h as the genuine exit, without flagging it for review', function () {
    postTerminalEvent(terminalEvent(['timestamp' => '2026-11-06 05:00:00']))->assertOk();
    postTerminalEvent(terminalEvent(['direction' => 'out', 'timestamp' => '2026-11-06 20:00:00'])) // 15h later
        ->assertOk();

    $entry = TimeEntry::where('employee_id', $this->employee->id)->first();
    expect(TimeEntry::where('employee_id', $this->employee->id)->count())->toBe(1);
    expect($entry->status)->toBe(TimeEntryStatus::CheckedOut);
    expect($entry->end_time->format('H:i'))->toBe('20:00');
    expect($entry->needs_review)->toBeFalse();
    expect($entry->auto_corrected)->toBeFalse();
});

// Ha a bejegyzést időközben (pl. az 5 percenkénti háttérfeladat) már automatikusan lezárta a
// 14 órás küszöb miatt, de a valódi kilépés-koppintás az EREDETI kezdéshez képest még a 16
// órás visszaállási ablakon belül érkezik, ez felülírja a becsült záróidőt ahelyett hogy
// önálló új belépésként nyílna meg.
it('lets a late checkout within the 16h recovery window overwrite an already auto-closed entry', function () {
    postTerminalEvent(terminalEvent(['timestamp' => '2026-11-06 05:00:00']))->assertOk();

    $entry = TimeEntry::where('employee_id', $this->employee->id)->first();
    app(\App\Services\Attendance\StalePresenceCloser::class)
        ->closeIfStale($entry, \Carbon\Carbon::parse('2026-11-06 19:00:00')); // 14h -> auto-close, mint a cron tenné
    expect($entry->fresh()->needs_review)->toBeTrue();

    postTerminalEvent(terminalEvent(['direction' => 'out', 'timestamp' => '2026-11-06 20:30:00'])) // 15.5h
        ->assertOk();

    expect(TimeEntry::where('employee_id', $this->employee->id)->count())->toBe(1);
    $entry->refresh();
    expect($entry->status)->toBe(TimeEntryStatus::CheckedOut);
    expect($entry->end_time->format('H:i'))->toBe('20:30');
    expect($entry->needs_review)->toBeFalse();
});

// Regressziós teszt: élesben azonosítva (Meizner Ferenc, 2026-12-07) -- a terminál néha
// napokkal/hetekkel elkésve küld el egy pufferelt eseményt. Ha ennek az időbélyege a
// jelenleg nyitott bejegyzés EREDETI kezdése előttre esik, ez semmiképp nem lehet a valódi
// kilépése -- korábban a rendszer ezt mégis hozzápárosította, egy a kezdésnél korábbi
// (értelmetlen, negatív időtartamú) end_date-et írva be. Mostantól egy ilyen, sorrenden
// kívüli eseményt egyszerűen elvetünk, a nyitott bejegyzést nem érinti.
it('ignores a late-arriving event whose timestamp is earlier than the currently open entry\'s start', function () {
    postTerminalEvent(terminalEvent(['timestamp' => '2026-12-07 05:50:00']))->assertOk();

    postTerminalEvent(terminalEvent(['direction' => 'out', 'timestamp' => '2026-11-11 05:29:05']))
        ->assertOk()
        ->assertJson(['ok' => true, 'ignored' => 'stale_event']);

    $entry = TimeEntry::where('employee_id', $this->employee->id)->first();
    expect(TimeEntry::where('employee_id', $this->employee->id)->count())->toBe(1);
    expect($entry->status)->toBe(TimeEntryStatus::CheckedIn);
    expect($entry->start_date->toDateString())->toBe('2026-12-07');
    expect($entry->end_date)->toBeNull();

    $failure = TerminalWebhookFailure::where('error_code', 'stale_event')->first();
    expect($failure)->not->toBeNull();
});

it('is idempotent when the same event_id is sent twice', function () {
    postTerminalEvent(terminalEvent(['event_id' => 'evt-1']))->assertOk();
    postTerminalEvent(terminalEvent(['event_id' => 'evt-1', 'timestamp' => '2026-01-05 08:05:00']))
        ->assertOk()
        ->assertJson(['ok' => true, 'duplicate' => true]);

    expect(TimeEntry::where('employee_id', $this->employee->id)->count())->toBe(1);
});

it('stores the location sent on check-in', function () {
    postTerminalEvent(terminalEvent(['location' => 'Gyártócsarnok 1']))->assertOk();

    $entry = TimeEntry::where('employee_id', $this->employee->id)->first();
    expect($entry->location)->toBe('Gyártócsarnok 1');
});

it('still detects a resent check-in event_id as duplicate after the entry has been checked out', function () {
    // A kilépés event_id-ja NEM írhatja felül a belépés event_id-ját a note mezőben,
    // különben egy utólag megismételt belépés-esemény már nem lenne felismerhető duplikátumként.
    postTerminalEvent(terminalEvent(['event_id' => 'evt-in-1']))->assertOk();
    postTerminalEvent(terminalEvent([
        'direction' => 'out',
        'timestamp' => '2026-01-05 16:30:00',
        'event_id'  => 'evt-out-1',
    ]))->assertOk();

    postTerminalEvent(terminalEvent(['event_id' => 'evt-in-1']))
        ->assertOk()
        ->assertJson(['ok' => true, 'duplicate' => true]);

    postTerminalEvent(terminalEvent([
        'direction' => 'out',
        'timestamp' => '2026-01-05 16:30:00',
        'event_id'  => 'evt-out-1',
    ]))
        ->assertOk()
        ->assertJson(['ok' => true, 'duplicate' => true]);

    expect(TimeEntry::where('employee_id', $this->employee->id)->count())->toBe(1);
});

it('converts an explicit UTC timestamp to the application timezone', function () {
    postTerminalEvent(terminalEvent(['timestamp' => '2026-01-05T07:00:00Z']))->assertOk();

    $entry = TimeEntry::where('employee_id', $this->employee->id)->first();
    expect($entry->start_date->toDateString())->toBe('2026-01-05');
    expect($entry->start_time->format('H:i:s'))->toBe('08:00:00'); // Europe/Budapest, téli időszámítás: UTC+1
});

it('records a failure log entry for an unauthorized request, with the raw payload', function () {
    postTerminalEvent(terminalEvent(), 'wrong-token')->assertStatus(401);

    $failure = TerminalWebhookFailure::first();
    expect($failure)->not->toBeNull();
    expect($failure->error_code)->toBe('unauthorized');
    expect($failure->http_status)->toBe(401);
    expect($failure->payload['card_uid'])->toBe('CARD-1');
});

it('records a failure log entry for an unknown card', function () {
    postTerminalEvent(terminalEvent(['card_uid' => 'NOPE']))->assertStatus(404);

    $failure = TerminalWebhookFailure::first();
    expect($failure->error_code)->toBe('unknown_card');
    expect($failure->http_status)->toBe(404);
    expect($failure->card_uid)->toBe('NOPE');
});


it('records a failure log entry for a validation error', function () {
    postTerminalEvent(terminalEvent(['direction' => 'sideways']))->assertStatus(422);

    $failure = TerminalWebhookFailure::first();
    expect($failure->error_code)->toBe('validation');
    expect($failure->http_status)->toBe(422);
});

it('does not log anything for a successful check-in or a duplicate event', function () {
    postTerminalEvent(terminalEvent(['event_id' => 'evt-1']))->assertOk();
    postTerminalEvent(terminalEvent(['event_id' => 'evt-1', 'timestamp' => '2026-01-05 08:05:00']))->assertOk();

    expect(TerminalWebhookFailure::count())->toBe(0);
});

it('sends a database notification to admin users when a failure is recorded', function () {
    $this->admin->assignRole(\Spatie\Permission\Models\Role::findOrCreate('admin', 'web'));

    postTerminalEvent(terminalEvent(['card_uid' => 'NOPE']))->assertStatus(404);

    expect($this->admin->fresh()->unreadNotifications()->count())->toBe(1);
    $notification = $this->admin->fresh()->unreadNotifications()->first();
    expect($notification->data['title'])->toBe('Webhook hiba érkezett');
});

it('renders the admin webhook-failures list page for an admin user', function () {
    postTerminalEvent(terminalEvent(['card_uid' => 'NOPE']))->assertStatus(404);

    // Filament\Http\Middleware\Authenticate csak akkor engedi be nem-FilamentUser modellel az
    // adminon kívüli környezetet, ha app.env === 'local' — a valós admin-jogosultság-ellenőrzést
    // itt a Spatie 'admin' szerepkör (shouldRegisterNavigation/canAccessPanel) adja.
    config(['app.env' => 'local']);
    $this->admin->assignRole(\Spatie\Permission\Models\Role::findOrCreate('admin', 'web'));

    $this->actingAs($this->admin)
        ->get(route('filament.admin.resources.terminal-webhook-failures.index'))
        ->assertOk()
        ->assertSee('Ismeretlen kártya');
});
