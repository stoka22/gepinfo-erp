<?php

namespace App\Http\Controllers\Admin;

use App\Console\Commands\MonitorQueueHealth;
use App\Http\Controllers\Controller;
use Filament\Notifications\Notification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * A "Beragadt háttérfeladat" admin-értesítés (lásd MonitorQueueHealth) gombjainak
 * célpontjai -- sima (nem Livewire) GET linkek, ugyanaz a minta, mint a
 * FirmwareUploadController doc-kommentjében: a Notification::make()->send() session-
 * flash a következő Filament-oldal betöltésekor is megjelenik, Livewire action nélkül is.
 */
class QueueHealthController extends Controller
{
    public function clearScheduleCache(): RedirectResponse
    {
        Artisan::call('schedule:clear-cache');

        Notification::make()
            ->title('Ütemező-zárak feloldva')
            ->body('A következő percben a háttérfeladatok újra futhatnak.')
            ->success()
            ->send();

        return redirect()->route('filament.admin.pages.dashboard');
    }

    /**
     * Csak a jelenleg beragadt (lásd MonitorQueueHealth::STALE_MINUTES-nél régebbi)
     * sorokat törli a jobs táblából -- a többi, nem beragadt feladat érintetlen marad és
     * a következő feldolgozó-futás rendesen leveszi.
     */
    public function deleteStuckJobs(): RedirectResponse
    {
        $cutoff = app(MonitorQueueHealth::class)->staleCutoff()->timestamp;

        $stuck = DB::table('jobs')->where('created_at', '<', $cutoff)->get();

        foreach ($stuck as $job) {
            $payload = json_decode($job->payload, true);
            Log::warning('Beragadt háttérfeladat admin által törölve', [
                'job_id' => $job->id,
                'class' => $payload['displayName'] ?? 'ismeretlen',
                'created_at' => date('Y-m-d H:i:s', $job->created_at),
            ]);
        }

        DB::table('jobs')->where('created_at', '<', $cutoff)->delete();

        Notification::make()
            ->title($stuck->count().' beragadt feladat törölve')
            ->body('A többi, nem beragadt feladat változatlanul megy tovább.')
            ->success()
            ->send();

        return redirect()->route('filament.admin.pages.dashboard');
    }
}
