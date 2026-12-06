<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\MachineController;
use App\Http\Controllers\JumpCodeController;
use App\Http\Controllers\Scheduler\TaskController;
use App\Http\Controllers\Scheduler\TreeController;
//use App\Http\Controllers\TimeEntryCalendarController;
use App\Http\Controllers\Scheduler\ResourceController;
use App\Http\Controllers\MyAttendanceSheetController;
use App\Http\Controllers\AttendanceSheetBatchDownloadController;
use App\Http\Controllers\PageController;
use App\Http\Controllers\SeoController;
use App\Http\Controllers\Admin\FirmwareUploadController;
use App\Http\Controllers\Admin\QueueHealthController;
use App\Http\Controllers\WebsiteInquiryController;
use App\Http\Middleware\EnsureUserIsAdmin;

Route::get('/my-attendance-sheet/{monthsAgo?}', [MyAttendanceSheetController::class, 'download'])
    ->middleware('auth')
    ->name('my-attendance-sheet');

Route::get('/my-attendance-sheet-detailed/{monthsAgo?}', [MyAttendanceSheetController::class, 'downloadDetailed'])
    ->middleware('auth')
    ->name('my-attendance-sheet-detailed');

// A tömeges (admin) jelenléti ív bulk action háttérben (GenerateAttendanceSheetBatchJob)
// generált PDF-jének letöltése — a notification action-linkje mutat ide.
Route::get('/admin/attendance-sheet-batch/{token}/{filename}', [AttendanceSheetBatchDownloadController::class, 'download'])
    ->middleware(['auth', EnsureUserIsAdmin::class])
    ->name('attendance-sheet-batch.download');

// Sima (nem Livewire) multipart form POST a firmware .bin feltöltéséhez --
// lásd App\Http\Controllers\Admin\FirmwareUploadController doc-kommentjét:
// a Filament FileUpload /livewire/upload-file végpontját élesben blokkolja
// egy WAF-szabály bináris tartalomra, ezt a sima route-ot viszont nem.
Route::post('/admin/firmware-upload', [FirmwareUploadController::class, 'store'])
    ->middleware(['auth', EnsureUserIsAdmin::class])
    ->name('admin.firmware.upload');

// A "Beragadt háttérfeladat" admin-értesítés (lásd MonitorQueueHealth) gombjainak
// célpontjai -- lásd QueueHealthController doc-kommentjét.
Route::get('/admin/queue-health/clear-cache', [QueueHealthController::class, 'clearScheduleCache'])
    ->middleware(['auth', EnsureUserIsAdmin::class])
    ->name('admin.queue-health.clear-cache');
Route::get('/admin/queue-health/delete-stuck', [QueueHealthController::class, 'deleteStuckJobs'])
    ->middleware(['auth', EnsureUserIsAdmin::class])
    ->name('admin.queue-health.delete-stuck');

// A "Felülvizsgálandó" KPI-csempe (StatsOverview) erre mutat -- a szűrőt a Time Entries
// lista saját session-kulcsába írjuk (lásd TimeEntryTable::persistFiltersInSession() és
// ListTimeEntries::$tableFilters), hogy a cél URL ne tartalmazza a belső szűrő-struktúrát.
Route::get('/admin/time-entries/needs-review', function () {
    session()->put('tables.ListTimeEntries_filters', ['only_needs_review' => ['isActive' => true]]);

    return redirect(\App\Filament\Resources\TimeEntryResource::getUrl('index'));
})->middleware('auth')->name('admin.time-entries.needs-review');

// 1) Régi /login -> Filament USER login
Route::get('/login', fn() => redirect()->route('filament.user.auth.login'))->name('login');
//Route::get('jump-codes', [JumpCodeController::class, 'index'])->name('jumpcodes.index');
Route::post('jump-codes/generate', [JumpCodeController::class, 'generate'])->name('jumpcodes.generate');
//Route::get('/jump-codes', fn () => view('jumpcodes.public'))->name('jumpcodes.public');
Route::get('/jump-codes', [JumpCodeController::class, 'index'])->name('jumpcodes.public');

// SEO: kereső-botok idekapcsolódnak, mielőtt bármi mást behúznának.
Route::get('/robots.txt', [SeoController::class, 'robots'])->name('robots');
Route::get('/sitemap.xml', [SeoController::class, 'sitemap'])->name('sitemap');

// Főoldal és céges tartalmi oldalak (Szolgáltatások, Kapcsolat) – ide kerül a
// látogatottság-mérő middleware, hogy legyen rálátás a honlap forgalmára.
Route::middleware('track.visit')->group(function () {
    Route::get('/', [PageController::class, 'home'])->name('home');
    Route::get('/szolgaltatasok', [PageController::class, 'servicesIndex'])->name('szolgaltatasok.index');
    Route::get('/szolgaltatasok/{slug}', [PageController::class, 'servicesShow'])->name('szolgaltatasok.show');
    Route::get('/kapcsolat', [PageController::class, 'contact'])->name('kapcsolat');
    Route::get('/oktatas', [PageController::class, 'training'])->name('oktatas');
    Route::get('/oktatas/letoltes/{trainingMaterial}', [PageController::class, 'downloadMaterial'])->name('oktatas.download');
    Route::get('/weboldal-igenyfelmero', [WebsiteInquiryController::class, 'show'])->name('weboldal-igenyfelmero');
});

Route::post('/weboldal-igenyfelmero', [WebsiteInquiryController::class, 'store'])
    ->middleware('throttle:5,1')
    ->name('weboldal-igenyfelmero.store');

// Jogi/tájékoztató oldal — szándékosan a látogatás-mérésen kívül.
Route::get('/adatvedelem', [PageController::class, 'privacy'])->name('adatvedelem');

// Termelésfigyelő (korábban a "/" oldal volt, most kiosk-képernyőknek /monitor)
Route::get('/monitor', function () {
    $d   = today();
    $y22 = $d->copy()->subDay()->setTime(22, 0);
    $t06 = $d->copy()->setTime(6, 0);
    $t14 = $d->copy()->setTime(14, 0);
    $t22 = $d->copy()->setTime(22, 0);
    $t00 = $d->copy()->startOfDay();
    $t24 = $d->copy()->addDay()->startOfDay();

    $machines = Cache::remember('dash:v4:' . now()->format('YmdHi'), 50, function () use ($y22, $t06, $t14, $t22, $t00, $t24) {
        // v4: egy eszköz 4 csatornája (d1..d4) akár 4 különböző géphez is
        // tartozhat -- a machines->devices->pulses JOIN helyett a
        // device_channels táblán keresztül, csatornánként a megfelelő
        // d{n}_delta oszlopot összegezzük (nem a régi, egycsatornás
        // "count" mezőt, amit a valódi eszköz-API sosem írt).
        $channelDelta = <<<'SQL'
            CASE dc.channel
                WHEN 1 THEN COALESCE(p.d1_delta,0)
                WHEN 2 THEN COALESCE(p.d2_delta,0)
                WHEN 3 THEN COALESCE(p.d3_delta,0)
                WHEN 4 THEN COALESCE(p.d4_delta,0)
                ELSE 0
            END
        SQL;

        $rows = DB::select(<<<SQL
            SELECT
              m.id, m.name,
              SUM(CASE WHEN p.sample_time >= ? AND p.sample_time < ? THEN {$channelDelta} ELSE 0 END) AS ej,
              SUM(CASE WHEN p.sample_time >= ? AND p.sample_time < ? THEN {$channelDelta} ELSE 0 END) AS de,
              SUM(CASE WHEN p.sample_time >= ? AND p.sample_time < ? THEN {$channelDelta} ELSE 0 END) AS du,
              SUM(CASE WHEN p.sample_time >= ? AND p.sample_time < ? THEN {$channelDelta} ELSE 0 END) AS ossz,
              COALESCE(MAX(d.last_seen_at), '1970-01-01') AS last_at
            FROM machines m
            LEFT JOIN device_channels dc ON dc.machine_id = m.id AND dc.active = 1
            LEFT JOIN devices d ON d.id = dc.device_id
            LEFT JOIN pulses  p ON p.device_id = dc.device_id
            WHERE m.active = 1
            GROUP BY m.id, m.name
            ORDER BY m.name
        SQL, [$y22, $t06, $t06, $t14, $t14, $t22, $t00, $t24]);

        return collect($rows)->map(function ($r) {
            $diff   = $r->last_at ? \Illuminate\Support\Carbon::parse($r->last_at)->diffInMinutes(now()) : PHP_INT_MAX;
            $status = $diff < 5 ? 'green' : ($diff <= 15 ? 'orange' : 'black');
            return (object)[
                'id'       => $r->id,
                'name'     => $r->name,
                'shift_ej' => (int)$r->ej,
                'shift_de' => (int)$r->de,
                'shift_du' => (int)$r->du,
                'osszesen' => (int)$r->ossz,
                'status'   => $status,
            ];
        });
    });

    return response()
        ->view('monitor', ['machines' => $machines])
        ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
        ->header('Pragma', 'no-cache');
})->name('monitor');

// Authos nézetek
// A régi Breeze-dashboard helyett szerepkör szerint irányítunk a megfelelő Filament panelra
// (admin -> /admin, mindenki más -> /app), hogy ne legyen bizonytalan, melyik vezérlőpultot látja a felhasználó.
Route::get('dashboard', function () {
    $user = auth()->user();
    $isAdmin = method_exists($user, 'isAdmin')
        ? (bool) $user->isAdmin()
        : (($user->role ?? null) === 'admin');

    return redirect()->route($isAdmin ? 'filament.admin.pages.dashboard' : 'filament.user.pages.dashboard');
})->middleware(['auth', 'verified'])->name('dashboard');
Route::view('profile', 'profile')->middleware(['auth'])->name('profile');

// Eszközök/machines
Route::middleware(['auth'])->group(function () {
    Route::resource('machines', MachineController::class);
    //Route::get('/time-entries/calendar-feed', \App\Http\Controllers\TimeEntriesCalendarFeedController::class)->name('time-entries.calendar.events');
    Route::get('/time-entries/calendar-feed', \App\Http\Controllers\TimeEntryCalendarController::class) ->name('time-entries.calendar.events');
    //Route::get('/time-entries/calendar-markers', \App\Http\Controllers\CalendarMarkersController::class)->name('time-entries.calendar.markers');
    Route::get('/time-entries/calendar-markers', \App\Http\Controllers\TimeEntryCalendarMarkersController::class)
        ->name('time-entries.calendar.markers');
});

/* ⬇⬇⬇ SCHEDULER – EZ A LÉNYEG ⬇⬇⬇
Route::middleware(['web','auth'])->group(function () {
    // a React oldal (ha külön nézetet használsz Filamenten kívül)
    Route::view('/scheduler', 'scheduler')->name('scheduler.view');
    Route::get('/scheduler/next-slot', [TaskController::class, 'nextSlot']);
    Route::delete('/scheduler/splits/{split}', [TaskController::class, 'destroySplit']);
    

    // a frontend fetch-ek erre hívnak: /api/scheduler/...
    Route::prefix('api/scheduler')->group(function () {
        Route::get('/ping', fn () => response()->json(['ok' => true]));
        Route::get('/resources', [ResourceController::class, 'index']);
        Route::get('/tree', [TreeController::class, 'index']);
        Route::get('/tasks', [TaskController::class, 'index']);
        // (írható végpontok később)
    });

    
   
});*/
