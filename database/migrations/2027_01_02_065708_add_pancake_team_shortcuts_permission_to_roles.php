<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Pancake Chats → Shortcuts: CRA Supervisors and CRA Team Leads edit the Team shortcuts. Everyone who opens
     * Pancake Chats edits their own. Super Admins have every permission.
     *
     * @var list<string>
     */
    private array $roles = ['cra-supervisor', 'cra-team-lead'];

    public function up(): void
    {
        foreach ($this->roles as $slug) {
            $role = DB::table('roles')->where('slug', $slug)->first();

            if ($role) {
                $current = json_decode($role->permissions ?? '[]', true) ?: [];
                DB::table('roles')->where('id', $role->id)->update([
                    'permissions' => json_encode(array_values(array_unique([...$current, 'pancake_chats.team_shortcuts']))),
                ]);
            }
        }
    }

    public function down(): void
    {
        foreach ($this->roles as $slug) {
            $role = DB::table('roles')->where('slug', $slug)->first();

            if ($role) {
                $current = json_decode($role->permissions ?? '[]', true) ?: [];
                DB::table('roles')->where('id', $role->id)->update([
                    'permissions' => json_encode(array_values(array_diff($current, ['pancake_chats.team_shortcuts']))),
                ]);
            }
        }
    }
};
