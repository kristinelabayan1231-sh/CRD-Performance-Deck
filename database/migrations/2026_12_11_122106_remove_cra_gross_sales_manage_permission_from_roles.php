<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * CRA Gross Sales & IBSC is read-only now (Gross and Net Income come from Actual Income): its Edit permission
     * (cra_gross_sales.manage) leaves every role.
     */
    private const PERMISSION = 'cra_gross_sales.manage';

    public function up(): void
    {
        foreach (DB::table('roles')->get(['id', 'permissions']) as $role) {
            $current = json_decode($role->permissions ?? '[]', true) ?: [];
            if (in_array(self::PERMISSION, $current, true)) {
                DB::table('roles')->where('id', $role->id)->update([
                    'permissions' => json_encode(array_values(array_diff($current, [self::PERMISSION]))),
                ]);
            }
        }
    }

    /**
     * Give it back to CRA Supervisors and CRA Team Leads.
     */
    public function down(): void
    {
        foreach (['cra-supervisor', 'cra-team-lead'] as $slug) {
            $role = DB::table('roles')->where('slug', $slug)->first();
            if ($role) {
                $current = json_decode($role->permissions ?? '[]', true) ?: [];
                DB::table('roles')->where('id', $role->id)->update([
                    'permissions' => json_encode(array_values(array_unique([...$current, self::PERMISSION]))),
                ]);
            }
        }
    }
};
