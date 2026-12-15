<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditConnection;
use App\Models\ClientToken;
use App\Models\Device;
use App\Services\ClientOrganizations;
use App\Services\SessionWorkGroups;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SessionWorkGroupController extends Controller
{
    private function webSession(Request $request)
    {
        abort_unless(config('cortendesk.native_webclient'), 404);
        $input = $request->validate([
            'peer' => 'required|string|max:100',
            'session_id' => ['required', 'string', 'regex:/^[1-9][0-9]{0,18}$/D'],
        ]);

        return AuditConnection::query()->where('from_peer', 'web-'.$request->user()->id)
            ->where('rustdesk_id', $input['peer'])->where('session_id', $input['session_id'])
            ->where('conn_type', 0)->whereNull('closed_at')->whereNotNull('guid');
    }

    public function webState(Request $request): JsonResponse
    {
        return DB::transaction(function () use ($request) {
            $rows = $this->webSession($request)->limit(2)->get();
            abort_if($rows->isEmpty(), 404);
            abort_if($rows->count() !== 1, 409);
            $row = $rows->first();
            $device = ClientOrganizations::device($request->user(), $row->rustdesk_id);

            return response()->json(['guid' => $row->guid] + $this->snapshot($request, $row, $device)->getData(true))
                ->header('Cache-Control', 'private, no-store');
        });
    }

    public function show(Request $request, string $guid): JsonResponse
    {
        return DB::transaction(function () use ($request, $guid) {
            [$row, $device] = $this->session($request, $guid);

            return $this->snapshot($request, $row, $device);
        });
    }

    private function snapshot(Request $request, AuditConnection $row, Device $device): JsonResponse
    {
        $bindings = ClientOrganizations::bindings($device);
        $permissions = ClientOrganizations::permissions($request->user());
        $unconfirmed = in_array($row->work_group_status, ['required', 'ungrouped'], true);

        return response()->json([
            'api_version' => 2,
            'supports_work_group_switch' => true,
            'work_group_revision' => (int) $row->work_group_revision,
            'device_has_organization' => $bindings !== [],
            'bindings' => $bindings,
            'permissions' => $permissions + [
                'can_switch_work_group' => $this->switchable($row),
                'can_assign' => $row->work_group_status === 'required' || ($unconfirmed && $permissions['can_attach']),
                'can_attach_and_assign' => $unconfirmed && $permissions['can_attach'],
            ],
            'status' => $row->work_group_status,
            'group' => $row->work_group_id ? ['id' => $row->work_group_id, 'name' => $row->work_group_name] : null,
            'groups' => $row->work_group_status === 'required'
                ? SessionWorkGroups::choices($device)->map(fn ($group) => ['id' => $group->id, 'name' => $group->name])
                : [],
        ]);
    }

    public function choices(Request $request, string $id): JsonResponse
    {
        $device = Device::visibleTo($request->user())->where('rustdesk_id', $id)->firstOrFail();
        $groups = SessionWorkGroups::choices($device);

        return response()->json([
            'groups' => $groups->map(fn ($group) => ['id' => $group->id, 'name' => $group->name]),
            'selection_required' => $groups->count() > 1,
        ]);
    }

    public function select(Request $request, string $guid): JsonResponse
    {
        $data = $request->validate([
            'group_id' => 'required|integer|min:1',
            'attach_device_if_needed' => 'sometimes|boolean',
        ]);

        return DB::transaction(function () use ($request, $guid, $data) {
            [$row, $device] = $this->session($request, $guid, lock: true);

            // A retry stays idempotent even after the configuration or name changes.
            if (in_array($row->work_group_status, ['selected', 'automatic'], true)) {
                abort_unless((int) $row->work_group_id === (int) $data['group_id'], 409);

                return response()->json(['saved' => true]);
            }
            $attach = (bool) ($data['attach_device_if_needed'] ?? false);
            abort_unless($row->work_group_status === 'required' || ($attach && $row->work_group_status === 'ungrouped'), 409);
            if ($attach) {
                $group = ClientOrganizations::attach($request->user(), $device, (int) $data['group_id']);
            } else {
                $group = SessionWorkGroups::choices($device)->firstWhere('id', (int) $data['group_id']);
                abort_if($group === null, 422);
            }
            $updated = AuditConnection::whereKey($row->id)->where('work_group_status', $row->work_group_status)->update([
                'work_group_id' => $group->id,
                'work_group_name' => $group->name,
                'work_group_status' => 'selected',
            ]);
            abort_unless($updated === 1, 409);

            return response()->json(['saved' => true]);
        }, 5);
    }

    private function switchable(AuditConnection $row): bool
    {
        return $row->closed_at === null && $row->created_at !== null && $row->work_group_id !== null
            && in_array($row->work_group_status, ['automatic', 'selected'], true);
    }

    public function switchGroup(Request $request, string $guid): JsonResponse
    {
        $data = $request->validate([
            'group_id' => 'required|integer|min:1',
            'expected_revision' => 'required|integer|min:0',
            'attach_device_if_needed' => 'sometimes|boolean',
        ]);
        $revision = (int) $data['expected_revision'];
        $groupId = (int) $data['group_id'];
        $attach = (bool) ($data['attach_device_if_needed'] ?? false);

        return DB::transaction(function () use ($request, $guid, $revision, $groupId, $attach) {
            [$row, $device] = $this->session($request, $guid, lock: true);

            abort_unless($this->switchable($row), 409);
            $current = (int) $row->work_group_revision;
            $history = DB::table('session_work_group_history')->where('audit_id', $row->id);
            if ($revision !== $current) {
                abort_unless($revision === $current - 1 && $history->where('revision', $revision)
                    ->where('next_group_id', $groupId)->where('attach_requested', $attach)->exists(), 409);

                return $this->snapshot($request, $row, $device);
            }
            if ($groupId === (int) $row->work_group_id) {
                return $this->snapshot($request, $row, $device);
            }
            $group = SessionWorkGroups::choices($device)->firstWhere('id', $groupId);
            if (! $group && $attach) {
                $group = ClientOrganizations::attach($request->user(), $device, $groupId);
            }
            abort_unless($group, 422);
            $start = $row->work_group_since ?? $row->created_at;
            $boundary = now()->max($start);
            DB::table('session_work_group_history')->insert([
                'audit_id' => $row->id, 'revision' => $current,
                'group_id' => $row->work_group_id, 'group_name' => $row->work_group_name,
                'started_at' => $start, 'ended_at' => $boundary,
                'next_group_id' => $groupId, 'attach_requested' => $attach,
            ]);
            $row->forceFill([
                'work_group_revision' => $current + 1, 'work_group_since' => $boundary,
                'work_group_id' => $groupId, 'work_group_name' => $group->name,
                'work_group_status' => 'selected',
            ])->save();

            return $this->snapshot($request, $row, $device);
        }, 5);
    }

    private function session(Request $request, string $guid, bool $lock = false): array
    {
        if ($request->routeIs('workspace.select', 'workspace.switch')) {
            $query = $this->webSession($request)->where('guid', $guid);
        } else {
            $token = $request->attributes->get('client_token');
            abort_unless($token instanceof ClientToken && $token->device_id, 403);
            $query = AuditConnection::where('guid', $guid)->where('from_peer', $token->device_id);
        }
        $row = $query->firstOrFail();
        $device = ClientOrganizations::device($request->user(), $row->rustdesk_id, $lock);
        if ($lock) {
            // First assignment and switching always lock the target before the session.
            $row = $query->where('rustdesk_id', $device->rustdesk_id)->lockForUpdate()->firstOrFail();
        }

        return [$row, $device];
    }
}
