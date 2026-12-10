<?php

namespace App\Http\Controllers;

use App\Models\DeviceGroup;
use App\Models\Setting;
use App\Rules\OrganizationInn;
use App\Services\OrganizationRegistry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;

class OrganizationRegistryController extends Controller
{
    public function lookup(Request $request)
    {
        $data = $request->validate(['inn' => ['required', 'string', new OrganizationInn]]);
        $visible = DeviceGroup::query()->when(! $request->user()->is_admin,
            fn ($q) => $q->whereIn('id', $request->user()->accessibleDeviceGroupIds()));

        return response()->json(OrganizationRegistry::lookup($visible, $data['inn']))->header('Cache-Control', 'private, no-store');
    }

    public function settings(Request $request)
    {
        abort_unless($request->user()->is_admin, 403);
        if ($request->boolean('remove')) {
            Setting::whereKey(OrganizationRegistry::TOKEN)->delete();
        } else {
            $request->validate(['password' => 'nullable|string|max:1024']);
            if ($request->filled('password')) {
                Setting::put(OrganizationRegistry::TOKEN, Crypt::encryptString(trim($request->input('password'))));
            }
        }

        return redirect()->route('settings', ['tab' => 'dadata']);
    }
}
