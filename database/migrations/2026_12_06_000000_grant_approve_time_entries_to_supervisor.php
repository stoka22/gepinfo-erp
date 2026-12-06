<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * A supervisor szerepkör eddig nem tudott ténylegesen jóváhagyni egy felülvizsgálandó
 * (needs_review) szabadság/táppénz/igazolatlan távollét bejegyzést -- csak a figyelmeztető
 * jelzést tudta eltüntetni róla (TimeEntryPolicy::approve() 'approve time entries' jogot kér,
 * ami a supervisor szerepkörnek nem volt meg). A felhasználó döntése alapján ez a jog mostantól
 * jár neki is.
 */
return new class extends Migration
{
    public function up(): void
    {
        $guard = config('auth.defaults.guard', 'web');

        $permission = Permission::findOrCreate('approve time entries', $guard);
        $role = Role::where('name', 'supervisor')->where('guard_name', $guard)->first();

        if ($role && ! $role->hasPermissionTo($permission)) {
            $role->givePermissionTo($permission);
        }
    }

    public function down(): void
    {
        $guard = config('auth.defaults.guard', 'web');

        $role = Role::where('name', 'supervisor')->where('guard_name', $guard)->first();
        $permission = Permission::where('name', 'approve time entries')->where('guard_name', $guard)->first();

        if ($role && $permission && $role->hasPermissionTo($permission)) {
            $role->revokePermissionTo($permission);
        }
    }
};
