<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('production:generate')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->appendOutputTo(storage_path('logs/production-generate.log'));

Schedule::command('vacation:rebuild')->yearlyOn(1, 1, '03:00');

// A háttérbe tett jobokat (pl. GenerateAttendanceSheetBatchJob, Filament adatbázis-
// értesítések) ez dolgozza fel — megosztott/DotRoll-os környezetben nincs tartósan futó
// 'queue:work' daemon, ezért percenként egy rövid, önmagát leállító burst-öt indítunk a
// már meglévő schedule:run cronra ráülve (ugyanaz a minta, mint a többi Schedule::command
// itt fent). A --stop-when-empty azonnal kilép, ha nincs teendő; a --max-time=50 garantálja,
// hogy a következő perces indítás előtt biztosan befejeződik.
// withoutOverlapping(5): a korábbi alapértelmezett 24 órás zár-lejárat miatt egy
// elszállt/megszakadt futás (lásd 2026-11-02: egy 06:01-es futás elakadt, a zár csak
// másnap 06:01-kor járt volna le) MINDEN következő percet blokkolt — a háttérfeldolgozás
// közel egy napra leállt, mire kézzel felfedeztük. Az 50s max-time miatt egy normál futás
// sosem tart tovább ~1 percnél, tehát 5 perc bőséges, de egy beragadás esetén percek,
// nem órák/napok alatt magától felszabadul. Lásd még: queue:monitor-health lent.
Schedule::command('queue:work --stop-when-empty --max-time=50 --tries=1')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->appendOutputTo(storage_path('logs/queue-work.log'));

Schedule::command('attendance:auto-checkout')
    ->everyFiveMinutes()
    ->withoutOverlapping(10)
    ->appendOutputTo(storage_path('logs/attendance-auto-checkout.log'));

// Teljesen üres (bejegyzés nélküli) munkanapokra "felülvizsgálandó" szabadság-jelölőt hoz
// létre, hogy a hiány a needs_review admin sorban látszódjon, ne csendben maradjon el a
// jelenléti ívről. Hajnal 1-kor fut (a felhasználó explicit döntése): ilyenkor biztosan
// nincs aktív műszak, tehát a vizsgált időszak mindig a már lezárt előző nap(ok)ra esik,
// nem kavarhat bele egy még folyamatban lévő jelenlétbe. Az alapértelmezett 30 napos
// visszatekintő ablak minden nap újra átfut a legutóbbi napokon, de a meglévő-bejegyzés-
// ellenőrzés miatt idempotens (nem duplikál).
Schedule::command('attendance:flag-missing-days')
    ->dailyAt('01:00')
    ->withoutOverlapping(30)
    ->appendOutputTo(storage_path('logs/attendance-flag-missing-days.log'));

Schedule::command('digest:daily')
    ->dailyAt('07:00')
    ->withoutOverlapping(15)
    ->appendOutputTo(storage_path('logs/daily-digest.log'));

// Adatminimalizálás: a honlap-látogatási rekordokat (page_visits) 12 hónapnál
// tovább nem tartjuk meg — lásd Süti- és adatkezelési tájékoztató.
Schedule::command('page-visits:prune')
    ->monthly()
    ->withoutOverlapping(60)
    ->appendOutputTo(storage_path('logs/page-visits-prune.log'));

// Beragadt háttérfeladatok (pl. elakadt ütemező-zár, lásd a fenti 2026-11-02-i incidenst)
// észlelése. 3 percnél régebbi, fel nem dolgozott jobra riaszt, admin-értesítésben
// zárfeloldás/törlés gombbal. notifyNow()-t használ (lásd MonitorQueueHealth), mert épp
// arra az esetre készült, amikor a sima (queue-n át menő) adatbázis-értesítés maga is
// beragadna.
Schedule::command('queue:monitor-health')
    ->everyFiveMinutes()
    ->withoutOverlapping(10)
    ->appendOutputTo(storage_path('logs/queue-monitor-health.log'));