<?php

namespace App\Http\Controllers;

use App\Models\Device;
use App\Models\User;
use App\Services\DevicePasswordVault as Vault;
use App\Services\OidcService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Throwable;

class DevicePasswordController extends Controller
{
    public function __construct(private OidcService $oidc) {}

    private function binding(Request $request): string
    {
        $identity = $request->routeIs('vault.web.*')
            ? 'web:'.$request->session()->getId()
            : 'client:'.$request->bearerToken();

        return hash('sha256', $request->user()->id.':'.$identity);
    }

    private function methods(User $user): array
    {
        $methods = [];
        if (! $user->isSsoProvisioned() && ! $this->oidc->localLoginDisabled()) {
            $methods[] = 'password';
        }
        if ($user->isSsoLinked() && $this->oidc->isEnabled()) {
            $methods[] = 'oidc';
        }

        return $methods;
    }

    private function checkConfirmationPermission(User $user): void
    {
        if (! Vault::canDeleteAll($user)) {
            Vault::check($user);
        }
    }

    public function deleteAll(Request $request)
    {
        if (! Vault::canDeleteAll($request->user())) {
            Vault::fail('forbidden', 403);
        }
        if (! $request->isJson() || $request->json('confirm') !== true) {
            Vault::fail('invalid_request', 422);
        }
        $this->requireGrant($request, fresh: true);

        return Vault::reply(['deleted_count' => Vault::deleteAll()]);
    }

    private function grant(Request $request, ?int $confirmedAt = null, ?int $expiresAt = null)
    {
        $grant = Str::random(64);
        $confirmedAt ??= now()->timestamp;
        $until = now()->setTimestamp($expiresAt ?? $confirmedAt + 300);
        $remaining = $until->timestamp - now()->timestamp;
        if ($remaining <= 0) {
            Vault::fail('challenge_expired', 410);
        }
        Cache::put('vault:grant:'.hash('sha256', $grant), $this->binding($request), $until);
        if ($expiresAt === null) {
            Cache::put('vault:fresh:'.hash('sha256', $grant), $this->binding($request), $until);
        }
        if ($request->routeIs('vault.web.*')) {
            $request->session()->put('vault.grant', $grant);

            return Vault::reply(['ok' => true]);
        }

        return Vault::reply(['grant' => $grant, 'expires_in' => $remaining, 'expires_at' => $until->utc()->toIso8601ZuluString()]);
    }

    private function visibleDevice(Request $request, string $id): Device
    {
        $device = Device::visibleTo($request->user())
            ->where($request->routeIs('vault.web.*') ? 'id' : 'rustdesk_id', $id)->first();
        if (! $device) {
            Vault::fail('device_not_found', 404);
        }

        return $device;
    }

    public function policy(Request $request, string $id)
    {
        $device = $this->visibleDevice($request, $id);
        $user = $request->user();

        return Vault::reply([
            'version' => 1,
            'is_owned' => (string) $device->user_id === (string) $user->getKey(),
            'can_save' => Vault::canSaveFromClient($user),
            'can_reveal' => Vault::capabilities($user)['can_reveal'],
            ...(Vault::capabilities($user)['can_see_presence']
                ? ['has_saved_password' => DB::table('device_passwords')->where('device_id', $device->id)->exists()] : []),
        ]);
    }

    private function requireGrant(Request $request, bool $fresh = false): void
    {
        $grant = $request->routeIs('vault.web.*') ? $request->session()->get('vault.grant') : $request->header('X-StatusDesk-Password-Grant');
        if (! is_string($grant) || strlen($grant) !== 64 || Cache::get('vault:'.($fresh ? 'fresh' : 'grant').':'.hash('sha256', $grant)) !== $this->binding($request)) {
            $methods = $this->methods($request->user());
            if (! $methods) {
                Vault::fail('confirmation_unavailable', 503);
            }
            Vault::fail('confirmation_required', 428, ['methods' => $methods]);
        }
    }

    public function connect(Request $request, string $id)
    {
        if (! config('cortendesk.native_webclient')) {
            Vault::fail('device_not_found', 404);
        }
        $device = $this->visibleDevice($request, $id);
        Vault::check($request->user());
        $this->requireGrant($request);
        if ($request->json('check') === true) {
            return Vault::reply(['ok' => true]);
        }
        $salt = $request->json('salt');
        if ($request->json('id') !== (string) $device->rustdesk_id || ! is_string($salt) || ! preg_match('/^[\x21-\x7E]{1,128}$/D', $salt)) {
            Vault::fail('invalid_request', 422);
        }
        $secret = Vault::perform($device, 'reveal', null);

        return Vault::reply(['hash' => hash('sha256', $secret['password'].$salt)]);
    }

    public function saveFromClient(Request $request, string $id)
    {
        $device = $this->visibleDevice($request, $id);
        Vault::check($request->user());
        if (! Vault::canSaveFromClient($request->user())) {
            Vault::fail('forbidden', 403);
        }
        $this->requireGrant($request);
        $password = $request->isJson() ? $request->json('password') : null;
        Vault::perform($device, 'save', is_string($password) ? $password : null);

        return Vault::reply(['saved' => true]);
    }

    public function access(Request $request, string $id, string $action = 'reveal')
    {
        $device = $this->visibleDevice($request, $id);
        Vault::check($request->user());
        if (in_array($action, ['save', 'delete'], true) && ! $request->user()->consoleAllows('device', 'rw')) {
            Vault::fail('forbidden', 403);
        }
        $this->requireGrant($request);
        $password = $request->input('password');

        return Vault::reply(Vault::perform($device, $action, is_string($password) ? $password : null));
    }

    public function confirm(Request $request)
    {
        $user = $request->user();
        $this->checkConfirmationPermission($user);
        $remember = $request->input('remember_until_end_of_day', false);
        if (! is_bool($remember)) {
            Vault::fail('invalid_request', 422);
        }
        // Fix the deadline at confirmation start, including OIDC across midnight.
        $expiresAt = $remember ? now('Europe/Moscow')->addDay()->startOfDay()->timestamp : null;
        $method = $request->input('method');
        if (! in_array($method, $this->methods($user), true)) {
            Vault::fail('invalid_request', 422);
        }
        if ($method === 'password') {
            $password = $request->input('password');
            if (! is_string($password) || strlen($password) > 4096 || ! Hash::check($password, $user->password)) {
                Vault::fail('invalid_credentials', 403);
            }

            return $this->grant($request, expiresAt: $expiresAt);
        }

        $id = Str::random(48);
        Cache::put('vault:challenge:'.$id, [
            'user' => $user->id, 'binding' => $this->binding($request),
            'issued' => now()->timestamp, 'status' => 'pending',
            'expires_at' => $expiresAt,
        ], 180);

        return Vault::reply(['challenge_id' => $id, 'browser_url' => route('vault.start', $id),
            'expires_in' => 180, 'poll_after' => 2], 202);
    }

    public function start(Request $request, string $id)
    {
        $challenge = Cache::get('vault:challenge:'.$id);
        abort_unless(($challenge['status'] ?? '') === 'pending', 410);
        $state = Str::random(48);
        $nonce = Str::random(48);
        $verifier = Str::random(96);
        // Bind this callback to the browser that initiated reauthentication.
        $request->session()->put('vault.oidc.'.$state, compact('id', 'nonce', 'verifier'));
        $url = $this->oidc->buildAuthorizationUrl(route('vault.callback'), $state, $nonce, $verifier);

        return redirect()->away($url.'&prompt=login&max_age=0')->header('Referrer-Policy', 'no-referrer')->header('Cache-Control', 'no-store');
    }

    public function callback(Request $request)
    {
        $state = $request->query('state');
        abort_unless(is_string($state) && preg_match('/^[a-zA-Z0-9]{48}$/D', $state), 403);
        $flow = $request->session()->pull('vault.oidc.'.$state);
        abort_unless($flow, 403);
        $key = 'vault:challenge:'.$flow['id'];
        $challenge = Cache::get($key);
        abort_unless(($challenge['status'] ?? '') === 'pending', 410);
        $ok = false;
        $confirmedAt = null;
        try {
            $code = $request->query('code');
            if (is_string($code) && $code !== '' && ! $request->query('error') && $this->oidc->isEnabled()) {
                $tokens = $this->oidc->exchangeCode($code, route('vault.callback'), $flow['verifier'], $flow['nonce']);
                $claims = $tokens['signed_claims'];
                $confirmedAt = $claims['auth_time'] ?? null;
                $user = User::find($challenge['user']);
                $ok = $user && $user->is_active && (Vault::capabilities($user)['can_reveal'] || Vault::canDeleteAll($user))
                    && $user->oidc_iss === $claims['iss'] && $user->oidc_sub === $claims['sub']
                    && is_int($claims['auth_time'] ?? null) && $claims['auth_time'] >= $challenge['issued']
                    && $claims['auth_time'] <= now()->timestamp;
            }
        } catch (Throwable) {
            $ok = false;
        }
        Cache::lock($key.':lock', 5)->block(2, function () use ($key, $ok, $confirmedAt) {
            $current = Cache::get($key);
            abort_unless(($current['status'] ?? '') === 'pending', 410);
            $current['status'] = $ok ? 'confirmed' : 'failed';
            $current['confirmed_at'] = $confirmedAt;
            Cache::put($key, $current, now()->setTimestamp($current['issued'] + 180));
        });

        return response($ok ? __('vault.confirmed') : __('vault.failed'), $ok ? 200 : 403)->header('Cache-Control', 'no-store');
    }

    public function result(Request $request)
    {
        $this->checkConfirmationPermission($request->user());
        $id = $request->input('challenge_id');
        if (! is_string($id) || ! preg_match('/^[a-zA-Z0-9]{48}$/D', $id)) {
            Vault::fail('invalid_request', 422);
        }
        $key = 'vault:challenge:'.$id;

        return Cache::lock($key.':lock', 5)->block(2, function () use ($key, $request) {
            $challenge = Cache::get($key);
            if (! $challenge || $challenge['binding'] !== $this->binding($request)) {
                Vault::fail('challenge_expired', 410);
            }
            if ($challenge['status'] === 'pending') {
                return Vault::reply(['status' => 'pending', 'poll_after' => 2], 202);
            }
            Cache::forget($key);
            if ($challenge['status'] !== 'confirmed') {
                Vault::fail('confirmation_failed', 403);
            }

            return $this->grant($request, $challenge['confirmed_at'], $challenge['expires_at'] ?? null);
        });
    }
}
