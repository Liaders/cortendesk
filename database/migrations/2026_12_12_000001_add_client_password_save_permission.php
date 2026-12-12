<?php

use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function () {
            foreach (Role::query()->lockForUpdate()->get() as $role) {
                $permissions = $role->permissions ?? [];
                // Preserve existing web-vault writers on upgrade, including renamed roles.
                if (! array_key_exists('device_password_save', $permissions)
                    && $role->allows('device', 'rw') && $role->allows('device_password', 'rw')) {
                    $role->update(['permissions' => $permissions + ['device_password_save' => 'rw']]);
                }
            }
        });
    }

    public function down(): void
    {
        // Preserve administrator edits. Earlier versions ignore this capability.
    }
};
