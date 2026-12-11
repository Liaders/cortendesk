<?php

namespace App\Http\Middleware;

use App\Services\DevicePasswordVault;
use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class ProtectDevicePasswords
{
    public function handle(Request $request, Closure $next)
    {
        if (! $request->isSecure()) {
            return DevicePasswordVault::reply(['error' => ['code' => 'confirmation_unavailable']], 503);
        }
        try {
            return $next($request);
        } catch (HttpResponseException|HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            // Exception context can include a request body or a query binding.
            Log::error('Device password operation failed.', ['exception_type' => $error::class]);

            return DevicePasswordVault::reply(['error' => ['code' => 'confirmation_unavailable']], 503);
        }
    }
}
