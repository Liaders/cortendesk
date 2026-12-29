<?php

use App\Models\ClientToken;
use App\Models\User;
use Illuminate\Support\Facades\Auth;

beforeEach(function () {
    $this->travelTo(now()->startOfSecond());
    $this->user = User::create(['username' => 'idle-test', 'password' => 'test-only', 'is_active' => true]);
});

it('issues thirty days and keeps daily activity alive beyond the original deadline', function () {
    $token = ClientToken::issue($this->user);
    expect($token->expires_at->equalTo(now()->addDays(30)))->toBeTrue();
    for ($day = 0; $day < 40; $day++) {
        $this->travel(1)->days();
        expect($token->recordActivity())->toBeTrue();
    }
    expect($token->fresh()->expires_at->equalTo(now()->addDays(30)))->toBeTrue();
    $this->travel(30)->days();
    expect($token->fresh()->isValid())->toBeFalse();
    expect($token->recordActivity())->toBeFalse();
});

it('does not renew deleted or blocked tokens and preserves later concurrent timestamps', function () {
    $token = ClientToken::issue($this->user);
    $later = now()->addDays(31);
    $token->update(['expires_at' => $later, 'last_used_at' => now()->addDay()]);
    expect($token->recordActivity())->toBeTrue();
    expect($token->fresh()->expires_at->equalTo($later))->toBeTrue();
    $this->user->update(['is_active' => false]);
    expect($token->recordActivity())->toBeFalse();
    $this->user->update(['is_active' => true]);
    $token->delete();
    expect($token->recordActivity())->toBeFalse();
    expect(ClientToken::find($token->id))->toBeNull();
});

it('migrates only live legacy records and tolerates missing activity', function () {
    $live = ClientToken::issue($this->user);
    $live->update(['created_at' => now()->subDays(29), 'last_used_at' => now()->subDay(), 'expires_at' => now()->addDay()]);
    $expired = ClientToken::issue($this->user);
    $expired->update(['expires_at' => now()->subSecond(), 'last_used_at' => now()]);
    $unused = ClientToken::issue($this->user);
    $deadline = $unused->expires_at;
    (require database_path('migrations/2026_12_23_000001_extend_live_client_tokens_from_activity.php'))->up();
    expect($live->fresh()->expires_at->equalTo(now()->addDays(29)))->toBeTrue();
    expect($expired->fresh()->isValid())->toBeFalse();
    expect($unused->fresh()->expires_at->equalTo($deadline))->toBeTrue();
});

it('renews background API requests and honors logout', function () {
    $token = ClientToken::issue($this->user);
    $this->travel(20)->days();
    Auth::forgetGuards();
    $this->withToken($token->token)->getJson('/api/peers')->assertOk();
    expect($token->fresh()->expires_at->equalTo(now()->addDays(30)))->toBeTrue();
    Auth::forgetGuards();
    $this->withToken($token->token)->postJson('/api/logout')->assertSuccessful();
    expect($token->fresh())->toBeNull();
    Auth::forgetGuards();
    $this->withToken($token->token)->getJson('/api/peers')->assertUnauthorized();
});
