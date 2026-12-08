<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The AI agent's own permissions (settings + CRA shifts, Simulation). CRA Supervisors keep what they had (they already
     * opened both); CRA Team Leads get full SMS Reminders and AI agent access, as a Super Admin has. Super Admins have
     * every permission.
     *
     * @var array<string, list<string>>
     */
    private array $grants = [
        'cra-supervisor' => ['sms_ai.manage', 'sms_ai.simulate'],
        'cra-team-lead' => ['sms_reminders.view', 'sms_reminders.view_all', 'sms_reminders.manage', 'sms_ai.manage', 'sms_ai.simulate'],
    ];

    public function up(): void
    {
        foreach ($this->grants as $slug => $permissions) {
            $role = DB::table('roles')->where('slug', $slug)->first();

            if ($role) {
                $current = json_decode($role->permissions ?? '[]', true) ?: [];
                DB::table('roles')->where('id', $role->id)->update([
                    'permissions' => json_encode(array_values(array_unique([...$current, ...$permissions]))),
                ]);
            }
        }
    }

    /**
     * Only the AI agent's permissions are taken back: the SMS Reminders ones a role may have had before stay.
     */
    public function down(): void
    {
        foreach (array_keys($this->grants) as $slug) {
            $role = DB::table('roles')->where('slug', $slug)->first();

            if ($role) {
                $current = json_decode($role->permissions ?? '[]', true) ?: [];
                DB::table('roles')->where('id', $role->id)->update([
                    'permissions' => json_encode(array_values(array_diff($current, ['sms_ai.manage', 'sms_ai.simulate']))),
                ]);
            }
        }
    }
};
