<?php

use App\Models\Company;
use App\Models\Employee;
use App\Models\TimeEntry;

function makeBadPresenceEntry(Employee $employee, string $startDateTime, string $endDateTime): TimeEntry
{
    [$startDate, $startTime] = explode(' ', $startDateTime);
    [$endDate, $endTime] = explode(' ', $endDateTime);

    return TimeEntry::forceCreate([
        'employee_id' => $employee->id,
        'company_id'  => $employee->company_id,
        'type'        => 'presence',
        'status'      => 'checked_out',
        'start_date'  => $startDate,
        'start_time'  => $startTime,
        'end_date'    => $endDate,
        'end_time'    => $endTime,
        'hours'       => \Carbon\Carbon::parse($startDateTime)->diffInMinutes(\Carbon\Carbon::parse($endDateTime)) / 60,
    ]);
}

beforeEach(function () {
    $this->company = Company::create(['name' => 'Fix Kft.']);
    $this->employee = Employee::create(['name' => 'Teszt Elek', 'company_id' => $this->company->id]);
});

it('splits a <=48h stale-paired entry into a capped first half and an open second half, both flagged', function () {
    $bad = makeBadPresenceEntry($this->employee, '2026-11-06 14:30:00', '2026-11-08 05:00:00'); // 38.5h

    Artisan::call('attendance:fix-stale-pairing', ['--apply' => true]);

    $entries = TimeEntry::where('employee_id', $this->employee->id)->orderBy('id')->get();
    expect($entries)->toHaveCount(2);

    $first = $entries->first();
    expect($first->id)->toBe($bad->id);
    expect($first->status->value)->toBe('checked_out');
    expect($first->start_date->toDateString())->toBe('2026-11-06');
    expect($first->end_date->toDateString())->toBe('2026-11-07'); // kezdés + 14 óra
    expect((float) $first->hours)->toBe(14.0);
    expect($first->needs_review)->toBeTrue();
    expect($first->auto_corrected)->toBeTrue();
    expect($first->is_modified)->toBeFalse();

    $second = $entries->last();
    expect($second->status->value)->toBe('checked_in');
    expect($second->start_date->toDateString())->toBe('2026-11-08');
    expect($second->start_time->format('H:i'))->toBe('05:00');
    expect($second->end_date)->toBeNull();
    expect($second->needs_review)->toBeTrue();
    expect($second->auto_corrected)->toBeTrue();
});

it('only flags a >48h gap for review, without splitting or touching its start/end timestamps', function () {
    $bad = makeBadPresenceEntry($this->employee, '2026-11-06 14:30:00', '2026-11-09 14:30:00'); // 72h

    Artisan::call('attendance:fix-stale-pairing', ['--apply' => true]);

    expect(TimeEntry::where('employee_id', $this->employee->id)->count())->toBe(1);

    $entry = $bad->refresh();
    expect($entry->needs_review)->toBeTrue();
    expect($entry->auto_corrected)->toBeFalse();
    expect($entry->start_date->toDateString())->toBe('2026-11-06');
    expect($entry->end_date->toDateString())->toBe('2026-11-09');
});

it('leaves a normal-length entry untouched', function () {
    $ok = makeBadPresenceEntry($this->employee, '2026-11-06 06:00:00', '2026-11-06 14:00:00'); // 8h

    Artisan::call('attendance:fix-stale-pairing', ['--apply' => true]);

    expect(TimeEntry::where('employee_id', $this->employee->id)->count())->toBe(1);
    $entry = $ok->refresh();
    expect($entry->needs_review)->toBeFalse();
    expect($entry->auto_corrected)->toBeFalse();
});

it('does not touch an entry already manually corrected (is_modified)', function () {
    $edited = makeBadPresenceEntry($this->employee, '2026-11-06 14:30:00', '2026-11-08 05:00:00');
    $edited->update(['is_modified' => true]);

    Artisan::call('attendance:fix-stale-pairing', ['--apply' => true]);

    expect(TimeEntry::where('employee_id', $this->employee->id)->count())->toBe(1);
    expect($edited->refresh()->auto_corrected)->toBeFalse();
});

it('changes nothing without --apply (dry-run)', function () {
    $bad = makeBadPresenceEntry($this->employee, '2026-11-06 14:30:00', '2026-11-08 05:00:00');

    Artisan::call('attendance:fix-stale-pairing');

    expect(TimeEntry::where('employee_id', $this->employee->id)->count())->toBe(1);
    expect($bad->refresh()->auto_corrected)->toBeFalse();
});
