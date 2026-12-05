<?php

namespace App\Support;

use App\Models\AuditConnection;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class SessionReportIntervals
{
    /** The audit owns the final interval, so every existing close path ends it. */
    public static function query(?CarbonImmutable $start = null, ?CarbonImmutable $end = null): Builder
    {
        $columns = ['a.id', 'a.guid', 'a.rustdesk_id', 'a.from_peer', 'a.from_name', 'a.conn_type', 'a.note', 'a.closed_at as session_closed_at'];
        $tail = DB::table('audit_connections as a')->select($columns)->selectRaw(
            'COALESCE(a.work_group_since, a.created_at) as created_at, a.closed_at,
             a.work_group_id, a.work_group_name, a.work_group_status, a.work_group_revision as revision,
             a.work_group_revision as segment'
        );
        $history = DB::table('session_work_group_history as h')->join('audit_connections as a', 'a.id', '=', 'h.audit_id')
            ->select($columns)->selectRaw(
                "h.started_at as created_at, h.ended_at as closed_at,
                 h.group_id as work_group_id, h.group_name as work_group_name, 'selected' as work_group_status,
                 a.work_group_revision as revision, h.revision as segment"
            );

        if ($start && $end) {
            // Keep the indexed audit period available to the planner before the union.
            $tail->where('a.created_at', '<', $end)
                ->where(fn ($q) => $q->whereNull('a.closed_at')->orWhere('a.closed_at', '>', $start))
                ->where(fn ($q) => $q->whereNull('a.work_group_since')->orWhere('a.work_group_since', '<', $end));
            $history->where('h.started_at', '<', $end)->where('h.ended_at', '>', $start);
        }

        return AuditConnection::query()->fromSub($tail->unionAll($history), 'audit_connections');
    }
}
