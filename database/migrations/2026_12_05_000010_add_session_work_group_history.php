<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_connections', function (Blueprint $table) {
            $table->unsignedInteger('work_group_revision')->default(0);
            $table->timestamp('work_group_since')->nullable();
        });
        Schema::create('session_work_group_history', function (Blueprint $table) {
            $table->foreignId('audit_id')->constrained('audit_connections')->cascadeOnDelete();
            $table->unsignedInteger('revision');
            $table->primary(['audit_id', 'revision']);
            $table->timestamp('started_at');
            $table->timestamp('ended_at');
            $table->unsignedBigInteger('group_id')->index();
            $table->string('group_name');
            $table->unsignedBigInteger('next_group_id');
            $table->boolean('attach_requested');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('session_work_group_history');
        Schema::table('audit_connections', function (Blueprint $table) {
            $table->dropColumn(['work_group_revision', 'work_group_since']);
        });
    }
};
