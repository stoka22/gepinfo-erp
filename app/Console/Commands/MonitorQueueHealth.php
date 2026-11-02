<?php

namespace App\Console\Commands;

use App\Models\User;
use Carbon\Carbon;
use Filament\Notifications\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * 2026-11-02: egy elakadt ütemező-zár (queue:work withoutOverlapping mutexe) miatt a
 * jelenléti ív jobok ~1 órán át egyáltalán nem futottak le, és erről senki nem kapott
 * jelzést -- a sima adatbázis-értesítés maga is a (beragadt) queue-n ment volna. Ez a
 * parancs ezt észleli és azonnal (notifyNow(), queue-t megkerülve) riasztja az adminokat,
 * feloldási lehetőséggel.
 */
class MonitorQueueHealth extends Command
{
    protected $signature = 'queue:monitor-health';

    protected $description = 'Beragadt (sokáig fel nem dolgozott) háttérfeladatok észlelése és admin-értesítés feloldási/törlési lehetőséggel.';

    /** Ennyi percnél régebbi, még fel nem dolgozott job számít "beragadtnak". */
    public const STALE_MINUTES = 3;

    /** Ugyanarra a riasztásra ennyi percig nem küldünk újra értesítést, hogy ne spameljünk. */
    private const RENOTIFY_AFTER_MINUTES = 120;

    private const DEBOUNCE_CACHE_KEY = 'queue-health:last-alert';

    public function handle(): int
    {
        $stuckJobs = DB::table('jobs')
            ->where('created_at', '<', $this->staleCutoff()->timestamp)
            ->get();

        if ($stuckJobs->isEmpty()) {
            return self::SUCCESS;
        }

        if (Cache::has(self::DEBOUNCE_CACHE_KEY)) {
            $this->info('Beragadt feladat van, de a riasztás már kiment a legutóbbi '.self::RENOTIFY_AFTER_MINUTES.' percben -- nem küldök újra.');

            return self::SUCCESS;
        }
        Cache::put(self::DEBOUNCE_CACHE_KEY, now()->toDateTimeString(), now()->addMinutes(self::RENOTIFY_AFTER_MINUTES));

        $schedulerLocked = $this->isQueueWorkMutexLocked();
        $oldestAgeMinutes = now()->diffInMinutes(Carbon::createFromTimestamp($stuckJobs->min('created_at')));
        $classSummary = $this->summarizeJobClasses($stuckJobs);

        $bodyLines = [
            "{$stuckJobs->count()} feladat vár feldolgozásra, a legrégebbi {$oldestAgeMinutes} perce: {$classSummary}.",
        ];
        if ($schedulerLocked) {
            $bodyLines[] = 'Az ütemező-zár elakadt -- ez minden háttérfeladatot blokkol, amíg nem oldod fel.';
        }

        $actions = [];
        if ($schedulerLocked) {
            $actions[] = Action::make('clear-cache')
                ->label('Zárak feloldása')
                ->color('warning')
                ->url(route('admin.queue-health.clear-cache'));
        }
        $actions[] = Action::make('delete-stuck')
            ->label('Beragadt feladat(ok) törlése')
            ->color('danger')
            ->url(route('admin.queue-health.delete-stuck'));

        $notification = Notification::make()
            ->title('Beragadt háttérfeladat')
            ->body(implode("\n", $bodyLines))
            ->danger()
            ->actions($actions)
            ->toDatabase();

        $admins = User::query()
            ->where('role', 'admin')
            ->orWhereHas('roles', fn ($q) => $q->where('name', 'admin'))
            ->get();

        // notifyNow(): lásd a fenti doc-komment -- épp arra az esetre készült, amikor a
        // sima sendToDatabase() (ami a queue-n menne) maga is beragadna.
        foreach ($admins as $admin) {
            $admin->notifyNow($notification);
        }

        $this->warn("{$stuckJobs->count()} beragadt feladat, {$admins->count()} admin értesítve.");

        return self::SUCCESS;
    }

    public function staleCutoff(): Carbon
    {
        return now()->subMinutes(self::STALE_MINUTES);
    }

    private function summarizeJobClasses(\Illuminate\Support\Collection $jobs): string
    {
        return $jobs
            ->map(function ($job) {
                $payload = json_decode($job->payload, true);

                return class_basename($payload['displayName'] ?? 'Ismeretlen feladat');
            })
            ->countBy()
            ->map(fn ($count, $class) => $count > 1 ? "{$class} ({$count}x)" : $class)
            ->implode(', ');
    }

    private function isQueueWorkMutexLocked(): bool
    {
        $schedule = app(Schedule::class);

        foreach ($schedule->events() as $event) {
            if (str_contains($event->command ?? '', 'queue:work')) {
                return $event->mutex->exists($event);
            }
        }

        return false;
    }
}
