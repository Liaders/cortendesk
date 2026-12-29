<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $cutoff = now();
        DB::table('client_tokens')->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $cutoff))
            ->orderBy('id')->chunkById(200, function ($rows) use ($cutoff) {
                foreach ($rows as $row) {
                    $activity = $row->last_used_at ?? $row->created_at;
                    $deadline = $activity ? Carbon::parse($activity)->min($cutoff)->addDays(30) : $cutoff->copy()->addDays(30);
                    if ($row->expires_at === null && $deadline->lessThanOrEqualTo($cutoff)) {
                        $deadline = $cutoff->copy()->addDays(30);
                    }
                    if ($row->expires_at !== null && $deadline->lessThanOrEqualTo($row->expires_at)) {
                        continue;
                    }
                    DB::table('client_tokens')->where('id', $row->id)
                        ->where('expires_at', $row->expires_at)->where('last_used_at', $row->last_used_at)
                        ->update(['expires_at' => $deadline]);
                }
            });
    }

    public function down(): void
    {
        // Activity extensions cannot be safely reversed without signing users out.
    }
};
