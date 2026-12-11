<?php

use App\Models\ClientToken;
use App\Models\Device;
use App\Models\Role;
use App\Models\User;
use App\Services\DevicePasswordVault;
use App\Services\OidcService;
use Illuminate\Support\Facades\Auth;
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
    vaultClient()->postJson($this->confirmUrl, ['method' => 'password', 'password' => 'local-password'])->assertStatus(422);
    $start = vaultClient()->postJson($this->confirmUrl, ['method' => 'oidc'])->assertStatus(202)->json();
    $poll = $this->confirmUrl.'/oidc/result';
    $body = ['challenge_id' => $start['challenge_id']];
    vaultClient()->postJson($poll, $body)->assertStatus(202);
    vaultClient(ClientToken::issue($this->actor)->token)->postJson($poll, $body)->assertStatus(410);
    $this->withCredentials()->withCookie(config('session.cookie'), str_repeat('b', 40));
    $location = $this->get($start['browser_url'])->assertRedirect()->headers->get('Location');
    parse_str(parse_url($location, PHP_URL_QUERY), $params);
    expect($params['max_age'])->toBe('0');
    $this->get('/password-confirmations/oidc/callback?state='.$params['state'].'&code=test')->assertStatus($allowed ? 200 : 403);
    vaultClient()->postJson($poll, $body)->assertStatus($allowed ? 200 : 403);
    vaultClient()->postJson($poll, $body)->assertStatus(410);
})->with([[true, 'operator-sub', true], [false, 'operator-sub', false], [true, 'different-sub', false]]);

it('rejects insecure transport and renders the web controls without serializing the secret', function () {
    DevicePasswordVault::perform($this->target, 'save', 'vault-private-value');
    vaultClient()->postJson('http://localhost'.$this->url)->assertStatus(503);
    $this->actingAs($this->actor, 'web')->get('/devices/'.$this->target->id)->assertOk()
        ->assertSee('devicePasswordPanel')->assertDontSee('vault-private-value');
});
