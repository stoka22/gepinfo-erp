<?php

use App\Enums\TimeEntryStatus;
use App\Enums\TimeEntryType;
use App\Models\Card;
use App\Models\Company;
use App\Models\Employee;
use App\Models\TerminalWebhookFailure;
use App\Models\TimeEntry;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;

function unpairedFailure(string $cardUid, array $overrides = []): TerminalWebhookFailure
{
    return TerminalWebhookFailure::create(array_merge([
        'error_code'  => 'unknown_card',
        'http_status' => 404,
        'card_uid'    => $cardUid,
        'direction'   => 'in',
        'message'     => 'A kártya nem ismert, vagy nincs dolgozóhoz rendelve.',
        'payload'     => [
            'card_uid'  => $cardUid,
            'direction' => 'in',
            'timestamp' => '2026-11-10T08:00:00+01:00',
            'event_id'  => 'evt-1-in',
        ],
        'ip_address'  => '127.0.0.1',
        'created_at'  => now(),
    ], $overrides));
}

it('replays unknown-card webhook failures once the card is assigned, creating the real presence entry', function () {
    config(['services.terminal.secret' => 'test-secret']);

    \Spatie\Permission\Models\Role::findOrCreate('admin', 'web');
    $company = Company::create(['name' => 'Reprocess Kft.']);
    $admin = User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);
    $employee = Employee::create(['name' => 'Utólag Regisztrált', 'company_id' => $company->id, 'account_user_id' => $admin->id]);

    // A kártya a két esemény idején még nem volt dolgozóhoz rendelve.
    $card = Card::create(['uid' => 'CARD-UNPAIRED', 'employee_id' => null, 'status' => 'available']);

    unpairedFailure('CARD-UNPAIRED', [
        'direction' => 'in',
        'payload'   => ['card_uid' => 'CARD-UNPAIRED', 'direction' => 'in', 'timestamp' => '2026-11-10T08:00:00+01:00', 'event_id' => 'evt-1-in'],
    ]);
    unpairedFailure('CARD-UNPAIRED', [
        'direction' => 'out',
        'payload'   => ['card_uid' => 'CARD-UNPAIRED', 'direction' => 'out', 'timestamp' => '2026-11-10T16:00:00+01:00', 'event_id' => 'evt-1-out'],
    ]);

    // A hiány miatt időközben létrejött "felülvizsgálandó szabadság" jelölő erre a napra.
    $placeholder = TimeEntry::create([
        'employee_id'   => $employee->id,
        'company_id'    => $employee->company_id,
        'type'          => TimeEntryType::Vacation->value,
        'status'        => 'pending',
        'start_date'    => '2026-11-10',
        'end_date'      => '2026-11-10',
        'needs_review'  => true,
        'entry_method'  => 'missing-day',
        'note'          => 'Automatikusan jelölve: nincs rögzített jelenlét/távollét erre a napra.',
    ]);

    // Most regisztráljuk a kártyát a dolgozóhoz.
    $card->update(['employee_id' => $employee->id]);

    Artisan::call('webhook:reprocess-unknown-cards', ['--apply' => true]);

    $entry = TimeEntry::where('employee_id', $employee->id)
        ->where('type', TimeEntryType::Presence->value)
        ->first();

    expect($entry)->not->toBeNull();
    expect($entry->status)->toBe(TimeEntryStatus::CheckedOut);
    expect($entry->start_date->toDateString())->toBe('2026-11-10');
    expect($entry->start_time->format('H:i'))->toBe('08:00');
    expect($entry->end_time->format('H:i'))->toBe('16:00');

    expect(TimeEntry::find($placeholder->id))->toBeNull();
});

it('does not persist anything without --apply (dry-run)', function () {
    config(['services.terminal.secret' => 'test-secret']);

    \Spatie\Permission\Models\Role::findOrCreate('admin', 'web');
    $company = Company::create(['name' => 'Reprocess Dry Kft.']);
    $admin = User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);
    $employee = Employee::create(['name' => 'Dry Run Teszt', 'company_id' => $company->id, 'account_user_id' => $admin->id]);
    $card = Card::create(['uid' => 'CARD-DRY', 'employee_id' => $employee->id, 'status' => 'assigned']);

    unpairedFailure('CARD-DRY', [
        'payload' => ['card_uid' => 'CARD-DRY', 'direction' => 'in', 'timestamp' => '2026-11-10T08:00:00+01:00', 'event_id' => 'evt-dry-in'],
    ]);

    Artisan::call('webhook:reprocess-unknown-cards');

    expect(TimeEntry::where('employee_id', $employee->id)->count())->toBe(0);
});
