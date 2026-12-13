<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('password_vault_lock', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->unsignedInteger('version')->default(0);
        });
        DB::table('password_vault_lock')->insert(['id' => 1]);
    }

    public function down(): void
    {
        Schema::dropIfExists('password_vault_lock');
    }
};
