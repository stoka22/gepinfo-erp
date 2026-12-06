<?php

namespace App\Models;

use App\Enums\TimeEntryStatus;
use App\Enums\TimeEntryType;
use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;

class TimeEntry extends Model
{
    use Auditable;

    protected $fillable = [
        'employee_id','company_id','type','status',
        'start_date','start_time','raw_start_time','end_date','end_time',
        'hours','worked_minutes','note','location','requested_by','approved_by',
        'entry_method','is_modified','modified_by','auto_corrected',
        'needs_review','overtime_delta_minutes','overtime_settled_at',
    ];

    protected $casts = [
        'type'       => TimeEntryType::class,
        'status'     => TimeEntryStatus::class,
        'start_date' => 'date',
        'end_date'   => 'date',
        'start_time'  => 'datetime:H:i:s',
        'raw_start_time' => 'datetime:H:i:s',
        'end_time'    => 'datetime:H:i:s',
        'hours'      => 'decimal:2',
        'is_modified' => 'bool',
        'auto_corrected' => 'bool',
        'needs_review' => 'bool',
        'overtime_settled_at' => 'datetime',
    ];

    public function employee(): BelongsTo { return $this->belongsTo(Employee::class); }
    public function requester(): BelongsTo { return $this->belongsTo(User::class, 'requested_by'); }
    public function approver(): BelongsTo { return $this->belongsTo(User::class, 'approved_by'); }
    public function company(): BelongsTo { return $this->belongsTo(Company::class); }

    public function isAbsence(): bool
    {
        return in_array($this->type, [TimeEntryType::Vacation, TimeEntryType::SickLeave], true);
    }

    protected static function booted(): void
{
    if (! app()->runningInConsole()) {
        static::addGlobalScope('company', function (Builder $q) {
            if (! Auth::check()) {
                return;
            }

            $user = Auth::user();

            // Többcéges jogosultságnál NE szűkítsük globálisan saját cégre
            if ($user?->can('manage group time entries')) {
                return;
            }

            if ($user?->company_id) {
                $q->where('company_id', $user->company_id);
            }
        });
    }

    static::creating(function (self $model) {
        if (! $model->company_id) {
            if ($model->employee_id) {
                $model->company_id = self::companyIdForEmployee((int) $model->employee_id)
                    ?? Auth::user()?->company_id;
            } else {
                $model->company_id = Auth::user()?->company_id;
            }
        }
    });

    static::saving(function (self $model) {
        if ($model->employee_id) {
            $empCid = self::companyIdForEmployee((int) $model->employee_id);

            if ($empCid && $empCid !== $model->company_id) {
                $model->company_id = $empCid;
            }
        }
    });
}

    // ---- Helper: employee -> company_id, fallback users joinra, ha nincs employees.company_id
    protected static function companyIdForEmployee(int $employeeId): ?int
    {
        if (Schema::hasColumn('employees', 'company_id')) {
            //$val = Employee::query()->whereKey($employeeId)->value('company_id');
            $val = Employee::withoutGlobalScopes()->whereKey($employeeId)->value('company_id');
            
            return $val !== null ? (int)$val : null;
        }

        if (Schema::hasColumn('employees', 'user_id') && Schema::hasColumn('users', 'company_id')) {
            $val = DB::table('employees')
                ->join('users', 'users.id', '=', 'employees.user_id')
                ->where('employees.id', $employeeId)
                ->value('users.company_id');
            return $val !== null ? (int)$val : null;
        }

        return null;
    }

    // Kényelmi scope
    public function scopeForCompany(Builder $q, int $companyId): Builder
    {
        return $q->where('company_id', $companyId);
    }

    public static function countBusinessDaysForEntry(self $entry): float
    {
        if ($entry->type !== TimeEntryType::Vacation) {
            return 0.0;
        }

        // Túlóra órában jön – nem szabadságnap
        if (!empty($entry->hours)) {
            return 0.0;
        }

        $start = Carbon::parse($entry->start_date);
        $end   = Carbon::parse($entry->end_date ?? $entry->start_date);

        if ($end->lt($start)) {
            [$start, $end] = [$end, $start];
        }

        $days = 0;
        $d = $start->copy();
        while ($d->lte($end)) {
            if (!$d->isWeekend()) {
                $days += 1;
            }
            $d->addDay();
        }

        return (float) $days;
    }
    // app/Models/TimeEntry.php
    public function getWorkedTimeAttribute(): ?string
    {
        $mins = $this->worked_minutes ?? (isset($this->hours) ? (int)round($this->hours * 60) : null);
        if ($mins === null) return null;
        $h = intdiv($mins, 60); $m = $mins % 60;
        return sprintf('%02d:%02d', $h, $m);
    }

}
