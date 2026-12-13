<?php

use App\Models\ClientToken;
use App\Models\ConsoleAudit;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Role;
use App\Models\User;
use App\Services\DevicePasswordVault;
use App\Services\OidcService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;

beforeEach(function () {
    URL::forceScheme('https');
    config(['device-passwords.key' => 'base64:'.base64_encode(random_bytes(32))]);
    $this->role = Role::create(['name' => 'Operator', 'permissions' => ['device' => 'rw', 'device_password' => 'rw']]);
    $this->actor = User::create(['username' => 'operator', 'password' => 'local-password', 'is_active' => true, 'role_id' => $this->role->id]);
    $this->target = Device::withoutEvents(fn () => Device::create(['rustdesk_id' => '000123', 'uuid' => 'vault-test', 'status' => 'active', 'user_id' => $this->actor->id]));
    $this->token = ClientToken::issue($this->actor)->token;
    $this->url = '/api/statusdesk/devices/000123/saved-password/reveal';
    $this->confirmUrl = '/api/statusdesk/password-confirmations';
});

function vaultClient(?string $token = null)
{
    Auth::forgetGuards();

    return test()->withToken($token ?? test()->token);
}

it('requires a separate bulk permission and a short session bound confirmation', function () {
    $path = '/api/statusdesk/saved-passwords/delete-all';
    DevicePasswordVault::perform($this->target, 'save', 'secret');
    vaultClient()->postJson($path, ['confirm' => true])->assertForbidden();
    $this->role->update(['permissions' => ['device_password_delete_all' => 'rw']]);
    vaultClient()->getJson('/api/peers?current=2')->assertJsonPath('device_passwords.can_delete_all', true)->assertJsonPath('device_passwords.bulk_delete_version', 1);
    vaultClient()->postJson($path, ['confirm' => 'true'])->assertStatus(422);
    vaultClient()->postJson($path, ['confirm' => true])->assertStatus(428);
    $remembered = vaultClient()->postJson($this->confirmUrl, ['method' => 'password', 'password' => 'local-password', 'remember_until_end_of_day' => true])->json('grant');
    $this->withHeader('X-StatusDesk-Password-Grant', $remembered);
    vaultClient()->postJson($path, ['confirm' => true])->assertStatus(428);
    $grant = vaultClient()->postJson($this->confirmUrl, ['method' => 'password', 'password' => 'local-password'])->json('grant');
    $this->withHeader('X-StatusDesk-Password-Grant', $grant);
    $this->travel(61)->seconds();
    vaultClient()->postJson($path, ['confirm' => true])->assertOk()->assertExactJson(['deleted_count' => 1]);
    vaultClient()->postJson($path, ['confirm' => true])->assertOk()->assertExactJson(['deleted_count' => 0]);
    $this->assertDatabaseHas('devices', ['id' => $this->target->id]);
    $this->assertDatabaseHas('console_audits', ['action' => 'device.password.delete_all', 'user_id' => $this->actor->id]);
});

it('rolls back bulk deletion if auditing fails', function () {
    $this->actingAs($this->actor);
    DevicePasswordVault::perform($this->target, 'save', 'secret');
    ConsoleAudit::creating(function ($event) {
        if ($event->action === 'device.password.delete_all') {
            throw new RuntimeException('audit unavailable');
        }
    });
    try {
        expect(fn () => DevicePasswordVault::deleteAll())->toThrow(RuntimeException::class);
        $this->assertDatabaseCount('device_passwords', 1);
    } finally {
        ConsoleAudit::flushEventListeners();
    }
});

it('expires a remembered grant at Moscow midnight for both reading and saving', function () {
    $this->travelTo(Carbon::parse('2026-12-13T20:59:50Z'));
    $this->role->update(['permissions' => ['device' => 'rw', 'device_password' => 'rw', 'device_password_save' => 'rw']]);
    $result = vaultClient()->postJson($this->confirmUrl, ['method' => 'password', 'password' => 'local-password', 'remember_until_end_of_day' => true])
        ->assertOk()->assertJsonPath('expires_in', 10)->assertJsonPath('expires_at', '2026-12-13T21:00:00Z')->json();
    $this->withHeader('X-StatusDesk-Password-Grant', $result['grant']);
    $path = '/api/statusdesk/devices/000123/saved-password';
    vaultClient()->postJson($path, ['password' => 'secret'])->assertOk();
    $this->travel(9)->seconds();
    vaultClient()->postJson($this->url)->assertOk();
    $this->travel(1)->seconds();
    vaultClient()->postJson($this->url)->assertStatus(428);
    vaultClient()->postJson($path, ['password' => 'new'])->assertStatus(428);
});

it('retains the default lifetime and validates the optional flag strictly', function () {
    foreach ([null, 'true', 1, []] as $value) {
        vaultClient()->postJson($this->confirmUrl, ['method' => 'password', 'password' => 'local-password', 'remember_until_end_of_day' => $value])->assertStatus(422);
    }
    vaultClient()->postJson($this->confirmUrl, ['method' => 'password', 'password' => 'local-password', 'remember_until_end_of_day' => false])->assertJsonPath('expires_in', 300);
    vaultClient()->getJson('/api/peers?current=2')->assertJsonPath('device_passwords.remember_until_end_of_day_supported', true);
});

it('advertises policy on empty pages and distinguishes ownership from organization access', function () {
    vaultClient()->getJson('/api/peers?current=2&pageSize=1')->assertOk()
        ->assertJsonPath('device_passwords.version', 1)->assertJsonPath('device_passwords.policy_version', 1)
        ->assertJsonPath('data', []);
    $path = '/api/statusdesk/devices/000123/password-policy';
    vaultClient()->getJson($path)->assertJson(['version' => 1, 'is_owned' => true, 'can_reveal' => true, 'can_save' => false]);
    $other = User::create(['username' => 'another-owner', 'password' => 'test']);
    $group = DeviceGroup::create(['name' => 'Accessible organization']);
    $this->actor->deviceGroups()->attach($group);
    $this->target->update(['device_group_id' => $group->id, 'user_id' => $other->id]);
    $this->role->update(['permissions' => ['device' => 'rw', 'device_password' => 'r']]);
    vaultClient()->getJson($path)->assertJson(['version' => 1, 'is_owned' => false, 'can_reveal' => false, 'can_save' => false]);
    $this->actor->deviceGroups()->detach($group);
    $hidden = vaultClient()->getJson($path)->assertNotFound()->json();
    vaultClient()->getJson('/api/statusdesk/devices/absent/password-policy')->assertNotFound()->assertExactJson($hidden);
    vaultClient()->postJson('/api/statusdesk/devices/000123/saved-password', ['is_owned' => true, 'can_save' => true])->assertNotFound()->assertExactJson($hidden);
});

it('stores an exact password once, requires both live permissions and binds writes to the confirmed session', function () {
    $path = '/api/statusdesk/devices/000123/saved-password';
    $payload = ['password' => "  пароль\t ", 'can_save' => true];
    vaultClient()->postJson($path, $payload)->assertForbidden();
    $permissions = ['device' => 'rw', 'device_password' => 'rw', 'device_password_save' => 'rw'];
    $this->role->update(['permissions' => $permissions]);
    $group = DeviceGroup::create(['name' => 'Assigned organization']);
    $this->actor->deviceGroups()->attach($group);
    $this->target->update(['user_id' => null, 'device_group_id' => $group->id]);
    vaultClient()->getJson('/api/statusdesk/devices/000123/password-policy')->assertJson([
        'version' => 1, 'is_owned' => false, 'can_save' => true, 'can_reveal' => true,
    ]);
    vaultClient()->postJson($path, $payload)->assertStatus(428)->assertJsonPath('error.methods', ['password']);
    $grant = vaultClient()->postJson($this->confirmUrl, ['method' => 'password', 'password' => 'local-password'])->json('grant');
    $this->withHeader('X-StatusDesk-Password-Grant', $grant);
    vaultClient()->postJson($path, [])->assertUnprocessable();
    $response = vaultClient()->postJson($path, $payload)->assertOk()->assertExactJson(['saved' => true]);
    expect($response->headers->hasCacheControlDirective('no-store'))->toBeTrue();
    $cipher = DB::table('device_passwords')->value('ciphertext');
    vaultClient()->postJson($path, $payload)->assertOk();
    expect(DB::table('device_passwords')->sole()->ciphertext)->toBe($cipher);
    vaultClient()->getJson('/api/peers')->assertJsonPath('data.0.has_saved_password', true);
    vaultClient()->postJson($this->url)->assertJsonPath('password', $payload['password']);
    $audit = DB::table('console_audits')->where('action', 'device.password.save')->get();
    expect($audit)->toHaveCount(2)->and($audit->first()->user_id)->toBe($this->actor->id)
        ->and($audit->toJson())->not->toContain($grant, 'пароль');
    vaultClient(ClientToken::issue($this->actor)->token)->postJson($path, $payload)->assertStatus(428);
    $this->role->update(['permissions' => array_merge($permissions, ['device_password_save' => 'none'])]);
    vaultClient()->postJson($path, $payload)->assertForbidden();
    $this->role->update(['permissions' => array_merge($permissions, ['device_password' => 'r'])]);
    vaultClient()->postJson($path, $payload)->assertForbidden();
    $this->role->update(['permissions' => $permissions]);
    $this->travel(301)->seconds();
    vaultClient()->postJson($path, $payload)->assertStatus(428);
    $this->actor->deviceGroups()->detach($group);
    vaultClient()->postJson($path, $payload)->assertNotFound();
});

it('requires a bearer over HTTPS and limits repeated client writes', function () {
    $base = '/api/statusdesk/devices/000123';
    $this->get($base.'/password-policy')->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    vaultClient()->getJson('http://localhost'.$base.'/password-policy')->assertStatus(503);
    vaultClient()->postJson('http://localhost'.$base.'/saved-password')->assertStatus(503);
    $this->travel(61)->seconds();
    for ($i = 0; $i < 30; $i++) {
        vaultClient()->postJson($base.'/saved-password')->assertForbidden();
    }
    $response = vaultClient()->postJson($base.'/saved-password')->assertStatus(429)
        ->assertJsonPath('error.code', 'rate_limited')->assertHeader('Retry-After');
    expect($response->headers->hasCacheControlDirective('no-store'))->toBeTrue();
    $this->assertDatabaseCount('device_passwords', 0);
});

it('keeps secrets out of peers and binds reveal to current access, token and time', function () {
    DevicePasswordVault::perform($this->target, 'save', ' secret ');
    expect(DB::table('device_passwords')->value('ciphertext'))->not->toContain(' secret ');
    vaultClient()->getJson('/api/peers')->assertJsonPath('data.0.has_saved_password', true)
        ->assertJsonPath('data.0.device_page_path', '/devices/'.$this->target->id)->assertDontSee(' secret ');
    vaultClient()->postJson($this->url)->assertStatus(428)->assertJsonPath('error.methods.0', 'password');
    vaultClient()->postJson($this->confirmUrl, ['method' => 'password', 'password' => 'wrong'])->assertForbidden();
    $grant = vaultClient()->postJson($this->confirmUrl, ['method' => 'password', 'password' => 'local-password'])
        ->assertOk()->assertJsonPath('expires_in', 300)->json('grant');
    $this->withHeader('X-StatusDesk-Password-Grant', $grant);
    vaultClient()->postJson($this->url)->assertOk()->assertJsonPath('password', ' secret ');
    $this->assertDatabaseHas('console_audits', ['user_id' => $this->actor->id, 'action' => 'device.password.reveal']);
    vaultClient(ClientToken::issue($this->actor)->token)->postJson($this->url)->assertStatus(428);
    $this->role->update(['permissions' => ['device' => 'rw', 'device_password' => 'r']]);
    vaultClient()->postJson($this->url)->assertForbidden();
    vaultClient()->getJson('/api/peers')->assertJsonPath('device_passwords.can_reveal', false)->assertJsonPath('data.0.has_saved_password', true);
    $this->role->update(['permissions' => ['device' => 'rw', 'device_password' => 'rw']]);
    $this->travel(301)->seconds();
    vaultClient()->postJson($this->url)->assertStatus(428);
});

it('hides foreign devices, presence from ordinary users and disabled vaults', function () {
    $this->target->update(['user_id' => null]);
    vaultClient()->postJson($this->url)->assertNotFound()->assertJsonPath('error.code', 'device_not_found');
    vaultClient()->getJson('/api/peers')->assertJsonPath('total', 0);
    $this->target->update(['user_id' => $this->actor->id]);
    $this->actor->update(['role_id' => null]);
    vaultClient()->getJson('/api/peers')->assertJsonMissingPath('data.0.has_saved_password')->assertJsonMissingPath('data.0.device_page_path');
    config(['device-passwords.key' => '']);
    expect(DevicePasswordVault::enabled())->toBeFalse();
    config(['device-passwords.key' => config('app.key')]);
    expect(DevicePasswordVault::enabled())->toBeFalse();
});

it('clones moderator privileges without elevating its members during an upgrade', function () {
    $migration = require database_path('migrations/2026_12_11_000001_create_device_passwords.php');
    $migration->down();
    Role::where('name', 'Модератор с доступом к паролям')->delete();
    $this->role->update(['name' => 'Модератор', 'permissions' => ['device' => 'rw', 'device_unassigned' => 'r'], 'require_two_factor' => true]);
    $migration->up();
    $base = $this->role->fresh();
    $privileged = Role::where('name', 'Модератор с доступом к паролям')->sole();
    $privileged->update(['name' => 'Delegated operators']);
    $policyMigration = require database_path('migrations/2026_12_12_000001_add_client_password_save_permission.php');
    $policyMigration->up();
    expect($base->fresh()->levelFor('device_password_save'))->toBe('none')
        ->and($privileged->fresh()->levelFor('device_password_save'))->toBe('rw');
    $privileged->update(['permissions' => array_merge($privileged->fresh()->permissions, ['device_password_save' => 'none'])]);
    $policyMigration->up();
    expect($privileged->fresh()->levelFor('device_password_save'))->toBe('none');
    expect($base->levelFor('device_password'))->toBe('r')
        ->and($privileged->levelFor('device_password'))->toBe('rw')
        ->and($privileged->levelFor('device_unassigned'))->toBe('r')
        ->and($privileged->require_two_factor)->toBeTrue()
        ->and($this->actor->fresh()->role_id)->toBe($base->id);
});

it('requires a separate web confirmation for save, copy and deletion', function () {
    $this->withCredentials()->withCookie(config('session.cookie'), str_repeat('a', 40));
    $base = '/devices/'.$this->target->id.'/saved-password/';
    $this->actingAs($this->actor, 'web')->postJson($base.'save', ['password' => ' foo '])->assertStatus(428);
    $this->postJson('/password-confirmations', ['method' => 'password', 'password' => 'local-password'])->assertOk();
    $this->postJson($base.'save', ['password' => ' foo '])->assertOk();
    $this->postJson($base.'copy')->assertOk()->assertJsonPath('password', ' foo ');
    $this->postJson($base.'delete')->assertOk();
    $this->postJson($base.'reveal')->assertNotFound()->assertJsonPath('error.code', 'password_not_found');
});

it('requires a fresh signed authentication for the same SSO account and consumes the result once', function (bool $fresh, string $subject, bool $allowed) {
    $this->freezeTime();
    $this->actor->forceFill(['auth_provider' => 'oidc', 'oidc_sub' => 'operator-sub', 'oidc_iss' => 'https://idp.example'])->save();
    $oidc = Mockery::mock(OidcService::class);
    $this->app->instance(OidcService::class, $oidc);
    $oidc->shouldReceive('isEnabled')->andReturn(true);
    $oidc->shouldReceive('buildAuthorizationUrl')->once()->andReturnUsing(
        fn ($uri, $state) => 'https://idp.example/authorize?state='.$state);
    $oidc->shouldReceive('exchangeCode')->once()->andReturn(['signed_claims' => [
        'iss' => 'https://idp.example', 'sub' => $subject, 'auth_time' => now()->timestamp - ($fresh ? 0 : 3600),
    ]]);
    vaultClient()->postJson($this->url)->assertStatus(428)->assertJsonPath('error.methods', ['oidc']);
    $this->role->update(['permissions' => ['device' => 'rw', 'device_password' => 'rw', 'device_password_save' => 'rw']]);
    vaultClient()->postJson('/api/statusdesk/devices/000123/saved-password', ['password' => 'pending'])
        ->assertStatus(428)->assertJsonPath('error.methods', ['oidc']);
    vaultClient()->postJson($this->confirmUrl, ['method' => 'password', 'password' => 'local-password'])->assertStatus(422);
    $start = vaultClient()->postJson($this->confirmUrl, ['method' => 'oidc', 'remember_until_end_of_day' => true])->assertStatus(202)->json();
    $deadline = now('Europe/Moscow')->addDay()->startOfDay()->timestamp;
    expect(Cache::get('vault:challenge:'.$start['challenge_id'])['expires_at'])->toBe($deadline);
    $poll = $this->confirmUrl.'/oidc/result';
    $body = ['challenge_id' => $start['challenge_id']];
    vaultClient()->postJson($poll, $body)->assertStatus(202);
    vaultClient(ClientToken::issue($this->actor)->token)->postJson($poll, $body)->assertStatus(410);
    $this->withCredentials()->withCookie(config('session.cookie'), str_repeat('b', 40));
    $location = $this->get($start['browser_url'])->assertRedirect()->headers->get('Location');
    parse_str(parse_url($location, PHP_URL_QUERY), $params);
    expect($params['max_age'])->toBe('0');
    $this->get('/password-confirmations/oidc/callback?state='.$params['state'].'&code=test')->assertStatus($allowed ? 200 : 403);
    $result = vaultClient()->postJson($poll, $body)->assertStatus($allowed ? 200 : 403);
    if ($allowed) {
        expect($result->json('expires_in'))->toBe($deadline - now()->timestamp);
    }
    vaultClient()->postJson($poll, $body)->assertStatus(410);
})->with([[true, 'operator-sub', true], [false, 'operator-sub', false], [true, 'different-sub', false]]);

it('rejects insecure transport and renders the web controls without serializing the secret', function () {
    DevicePasswordVault::perform($this->target, 'save', 'vault-private-value');
    vaultClient()->postJson('http://localhost'.$this->url)->assertStatus(503);
    $this->actingAs($this->actor, 'web')->get('/devices/'.$this->target->id)->assertOk()
        ->assertSee('devicePasswordPanel')->assertDontSee('vault-private-value');
});
