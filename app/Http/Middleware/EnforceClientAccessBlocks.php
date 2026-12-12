<?php

namespace App\Http\Middleware;

use App\Models\AccessBlock;
use App\Services\DevicePasswordVault;
use Closure;
use Illuminate\Http\Request;

class EnforceClientAccessBlocks
{
    public function handle(Request $request, Closure $next)
    {
        // Only authenticated infrastructure exchange is exempt from IP blocking.
        if ($request->is('api/server/*')) {
            return $next($request);
        }
        $denied = AccessBlock::denies('ip', AccessBlock::normalizeIp($request->ip()));
        if ($denied) {
            if ($request->is('api/statusdesk/devices/*/password-policy', 'api/statusdesk/devices/*/saved-password')) {
                return DevicePasswordVault::reply(['error' => ['code' => 'forbidden']], 403);
            }

            return response()->json(['error' => __('access_blocks.denied'), 'code' => 'access_blocked'], 403);
        }

        return $next($request);
    }
}
