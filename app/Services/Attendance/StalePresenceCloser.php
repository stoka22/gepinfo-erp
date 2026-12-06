<?php

namespace App\Services\Attendance;

use App\Enums\TimeEntryStatus;
use App\Models\TimeEntry;
use Carbon\Carbon;

/**
 * Egységesen zárja le (becsült kezdés+14h véggel, felülvizsgálatra jelölve) a 14 óránál
 * régebb óta nyitva álló jelenlét-bejegyzéseket -- ugyanaz a szabály fut le a napi
 * háttérfeladatból (AutoCheckoutStalePresence) ÉS élőben, egy új terminál-esemény
 * feldolgozásakor (TerminalWebhookController), hogy a két hely sose térhessen el egymástól.
 * A küszöb szándékosan 2 órás ráhagyással van a 12 órás műszak fölött (ld.
 * TerminalWebhookController::LATE_CHECKOUT_RECOVERY_HOURS), hogy egy hosszabb, de
 * legitim műszak kilépése még a küszöb előtt, normál kilépésként záruljon.
 */
class StalePresenceCloser
{
    public const MAX_OPEN_HOURS = 14;

    public function startedAt(TimeEntry $entry): Carbon
    {
        return Carbon::parse($entry->start_date->toDateString() . ' ' . $entry->start_time->format('H:i:s'));
    }

    public function isStale(TimeEntry $entry, Carbon $asOf): bool
    {
        return $this->startedAt($entry)->addHours(self::MAX_OPEN_HOURS)->lte($asOf);
    }

    /** Ha elavult, lezárja és true-t ad vissza; egyébként változatlanul hagyja és false-t ad vissza. */
    public function closeIfStale(TimeEntry $entry, Carbon $asOf): bool
    {
        if (! $this->isStale($entry, $asOf)) {
            return false;
        }

        $forcedOutAt = $this->startedAt($entry)->addHours(self::MAX_OPEN_HOURS);

        $entry->end_date = $forcedOutAt->toDateString();
        $entry->end_time = $forcedOutAt->format('H:i:s');
        $entry->status = TimeEntryStatus::CheckedOut->value;
        $entry->needs_review = true;
        $entry->auto_corrected = true;
        $entry->note = trim(($entry->note ? $entry->note . '; ' : '') . 'Automatikus kiléptetés 14 óra után – ellenőrzést igényel.');
        $entry->save();

        return true;
    }
}
