<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Pancake Chats → Trial and Settings: CRA Supervisors and CRA Team Leads start and stop trials, tick the daily
     * checks and change the AI settings. Super Admins have every permission.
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
                    'permissions' => json_encode(array_values(array_unique([...$current, 'pancake_chats.ai_manage']))),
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
                    'permissions' => json_encode(array_values(array_diff($current, ['pancake_chats.ai_manage']))),
                ]);
            }
        }
    }
};
