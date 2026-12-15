<?php

namespace App\Http\Controllers;

use App\Models\Device;
use App\Services\DevicePasswordVault;
use Illuminate\Http\Request;

class StatusDeskWebController
{
    public function index(Request $request)
    {
        abort_unless(config('cortendesk.native_webclient'), 404);

        return response()->view('statusdesk', ['operator' => $request->user()])
            ->header('Cache-Control', 'private, no-store')->header('X-Frame-Options', 'DENY');
    }

    public function devices(Request $request)
    {
        abort_unless(config('cortendesk.native_webclient'), 404);
        $user = $request->user();
        $rights = DevicePasswordVault::capabilities($user);
        $query = Device::visibleTo($user)->select(['devices.id', 'rustdesk_id', 'hostname', 'alias', 'os', 'created_at', 'last_online_at', 'user_id', 'device_group_id'])
            ->with(['group:id,name,inn', 'workGroups:id,name,inn', 'user' => function ($q) use ($user) {
                $q->select('id', 'name', 'username')->where('is_active', true);
                if (! $user->seesAllDevices()) {
                    $q->whereIn('id', $user->visibleUserIds());
                }
            }]);
        if ($rights['can_see_presence']) {
            $query->selectRaw('EXISTS (SELECT 1 FROM device_passwords WHERE device_passwords.device_id = devices.id) AS saved');
        }
        $rows = $query->where('devices.id', '>', max(0, $request->integer('after')))->orderBy('devices.id')->limit(151)->get();
        $more = $rows->count() > 150;
        $data = $rows->take(150)->map(fn (Device $d) => [
            'id' => (string) $d->rustdesk_id, 'row' => $d->id,
            'name' => $d->alias ?: ($d->hostname ?: (string) $d->rustdesk_id),
            'online' => $d->isOnline(), 'platform' => $d->platform(), 'created' => $d->created_at?->timestamp,
            'owner' => $d->user ? ['id' => $d->user->id, 'name' => $d->user->displayName()] : null,
            'primary' => $d->group?->name,
            'groups' => collect([$d->group])->merge($d->workGroups)->filter()->unique('id')->map->only(['id', 'name', 'inn'])->values(),
            'key' => $rights['can_see_presence'] && (bool) $d->saved,
        ]);

        return response()->json(['account' => $user->id, 'now' => now()->timestamp, 'canReveal' => $rights['can_reveal'], 'devices' => $data, 'after' => $more ? $data->last()['row'] : null])->header('Cache-Control', 'private, no-store');
    }
}
