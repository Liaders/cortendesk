<?php

use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('device_passwords', function (Blueprint $table) {
            $table->foreignId('device_id')->primary()->constrained()->cascadeOnDelete();
            $table->text('ciphertext');
        });

        DB::transaction(function () {
            $base = Role::whereIn('name', ['Модератор', 'Moderator'])->get();
            if ($base->isEmpty()) {
                // A fresh install has no built-in moderator. Start with device management only.
                Role::firstOrCreate(['name' => 'Модератор с доступом к паролям'], [
                    'permissions' => ['device' => 'rw', 'device_password' => 'rw'],
                ]);
            }
            foreach ($base as $role) {
                $permissions = $role->permissions ?? [];
                $role->update(['permissions' => array_merge($permissions, ['device_password' => 'r'])]);
                $name = $role->name === 'Moderator' ? 'Moderator with password access' : 'Модератор с доступом к паролям';
                Role::firstOrCreate(['name' => $name], [
                    'permissions' => array_merge($permissions, ['device_password' => 'rw']),
                    'require_two_factor' => $role->require_two_factor,
                ]);
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('device_passwords');
        // Keep role assignments and their matrix for re-upgrade. Older code ignores this resource.
    }
};
