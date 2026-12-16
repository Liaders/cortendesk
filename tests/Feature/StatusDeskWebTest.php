<?php

use App\Models\AddressBook;
use App\Models\AuditConnection;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\SessionWorkGroups;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

beforeEach(function () {
    config(['cortendesk.native_webclient' => true, 'device-passwords.key' => 'base64:'.base64_encode(random_bytes(32))]);
    URL::forceScheme('https');
    $this->role = Role::create(['name' => 'Operator', 'permissions' => ['device' => 'rw', 'device_password' => 'rw']]);
    $this->actor = User::create(['username' => 'operator', 'password' => 'local-password', 'is_active' => true, 'role_id' => $this->role->id]);
    $this->target = Device::withoutEvents(fn () => Device::create(['rustdesk_id' => '000123', 'uuid' => 'test1', 'status' => 'active', 'user_id' => $this->actor->id]));
});

it('limits the workspace and every device page to the operator', function () {
    $this->get('/web')->assertRedirect();
    $org = DeviceGroup::create(['name' => 'Client']);
    $this->target->workGroups()->attach($org);
    Device::withoutEvents(fn () => Device::create(['rustdesk_id' => '111', 'uuid' => 'test2', 'status' => 'active', 'device_group_id' => $org->id]));
    $this->actingAs($this->actor, 'web')->get('/web')->assertOk()->assertSee('StatusDesk Web');
    $this->getJson('/web/devices')->assertOk()->assertJsonCount(1, 'devices')->assertJsonPath('devices.0.id', '000123')->assertJsonPath('devices.0.groups.0.name', 'Client')->assertJsonMissingPath('devices.0.uuid');
    $this->getJson('/web/devices?after='.$this->target->id)->assertJsonCount(0, 'devices');
    config(['cortendesk.native_webclient' => false]);
    $this->get('/web')->assertNotFound();
    $this->getJson('/web/devices')->assertNotFound();
    $this->getJson('/web/choices/000123')->assertNotFound();
});

it('launches the installed StatusDesk app through the protected workspace', function () {
    $this->actingAs($this->actor, 'web')->get('/web')->assertOk()
        ->assertSee('rel="manifest" href="/statusdesk.webmanifest"', false)
        ->assertSee('assets/images/cortendesk-sm.svg', false)
        ->assertSee('/statusdesk-web.svg', false)
        ->assertSee('rel="apple-touch-icon" sizes="180x180" href="/statusdesk-icons/apple-180.png"', false);
    $manifest = json_decode(file_get_contents(public_path('statusdesk.webmanifest')), true, flags: JSON_THROW_ON_ERROR);
    expect($manifest)->toMatchArray(['name' => 'StatusDesk', 'start_url' => '/web', 'scope' => '/web', 'display' => 'standalone']);
    $icons = $manifest['icons'];
    expect(array_column($icons, 'sizes'))->toContain('192x192', '512x512');
    expect(array_column($icons, 'purpose'))->toContain('maskable');
    $icons[] = ['src' => '/statusdesk-icons/apple-180.png', 'sizes' => '180x180'];
    foreach ($icons as $icon) {
        [$width, $height, $type] = getimagesize(public_path(ltrim($icon['src'], '/')));
        expect($type)->toBe(IMAGETYPE_PNG);
        expect($width.'x'.$height)->toBe($icon['sizes']);
    }
});

function workspaceAudit($user, $session, $type = 0)
{
    $row = new AuditConnection(['action' => 'authorized', 'from_peer' => 'web-'.$user->id, 'rustdesk_id' => '000123',
        'session_id' => $session, 'conn_id' => random_int(1, 100000000), 'conn_type' => $type]);
    $row->created_at = now()->subMinutes(3);
    SessionWorkGroups::snapshot($row);
    $row->save();

    return $row;
}

it('binds browser choices and switches to the exact open control session and revision', function () {
    $a = DeviceGroup::create(['name' => 'Primary']);
    $b = DeviceGroup::create(['name' => 'Client']);
    $this->target->update(['device_group_id' => $a->id]);
    $this->target->workGroups()->attach($b);
    $params = ['peer' => '000123', 'session_id' => '8901234567890123456'];
    $this->actingAs($this->actor, 'web')->getJson('/web/choices/000123')->assertJsonCount(2, 'groups');
    $this->postJson('/web/session', $params)->assertNotFound();
    $other = workspaceAudit($this->actor, '2222');
    workspaceAudit($this->actor, $params['session_id'], 1);
    $row = workspaceAudit($this->actor, $params['session_id']);
    $url = '/web/session/'.$row->guid;
    $this->postJson('/web/session', $params)->assertJsonPath('guid', $row->guid)->assertJsonPath('status', 'required');
    $this->putJson('/web/session/'.$other->guid, $params + ['group_id' => $b->id])->assertNotFound();
    $this->putJson($url, $params + ['group_id' => $b->id])->assertOk();
    expect($other->fresh()->work_group_status)->toBe('required');
    $this->postJson($url.'/switch', $params + ['group_id' => $a->id, 'expected_revision' => 0])->assertJsonPath('work_group_revision', 1);
    $this->postJson($url.'/switch', $params + ['group_id' => $b->id, 'expected_revision' => 0])->assertStatus(409);
    $this->assertDatabaseHas('session_work_group_history', ['audit_id' => $row->id, 'group_id' => $b->id, 'next_group_id' => $a->id]);
    $row->update(['closed_at' => now()]);
    $this->postJson('/web/session', $params)->assertNotFound();
    $this->postJson($url.'/switch', $params + ['group_id' => $b->id, 'expected_revision' => 1])->assertNotFound();
});

it('rejects another browser operator and allows authorized assignment before disconnect', function () {
    $owner = User::create(['username' => 'second', 'password' => 'test', 'is_active' => true, 'is_admin' => true]);
    $a = DeviceGroup::create(['name' => 'Client']);
    $this->actor->deviceGroups()->attach($a);
    $params = ['peer' => '000123', 'session_id' => '456'];
    $row = workspaceAudit($this->actor, '456');
    $url = '/web/session/'.$row->guid;
    $this->actingAs($owner, 'web')->postJson('/web/session', $params)->assertNotFound();
    $this->putJson($url, $params + ['group_id' => $a->id, 'attach_device_if_needed' => true])->assertNotFound();
    $this->actingAs($this->actor, 'web')->postJson('/web/session', $params)->assertJsonPath('status', 'ungrouped');
    $this->putJson($url, $params + ['group_id' => $a->id, 'attach_device_if_needed' => true])->assertOk();
    expect($this->target->fresh()->device_group_id)->toBe($a->id);
    $this->postJson('/web/session', $params)->assertJsonPath('group.id', $a->id);
});

it('requires a current web confirmation and binds the challenge to the visible device', function () {
    $this->withCredentials()->withCookie(config('session.cookie'), str_repeat('a', 40));
    $base = '/devices/'.$this->target->id.'/saved-password/';
    $this->actingAs($this->actor, 'web')->postJson($base.'connect', ['check' => true])->assertStatus(428);
    $this->postJson('/password-confirmations', ['method' => 'password', 'password' => 'local-password'])->assertOk();
    $this->postJson($base.'save', ['password' => 'test only'])->assertOk();
    $this->getJson('/web/devices')->assertJsonPath('devices.0.key', true)->assertDontSee('test only');
    $this->postJson($base.'connect', ['check' => true])->assertExactJson(['ok' => true]);
    $this->get('/webclient?id=000123&vault='.$this->target->id)->assertOk()
        ->assertViewHas('addressBook', fn ($config) => $config['vault'] === true && $config['url'] === $base.'connect')
        ->assertDontSee('test only');
    $this->postJson($base.'connect', ['id' => 'other', 'salt' => 'abc'])->assertStatus(422);
    $this->postJson($base.'connect', ['id' => '000123', 'salt' => 'abc'])->assertExactJson(['hash' => hash('sha256', 'test onlyabc')]);
    $this->target->update(['user_id' => null]);
    $this->postJson($base.'connect', ['check' => true])->assertNotFound();
});

it('pages visible devices without repeating the cursor or exposing presence to ordinary operators', function () {
    $this->role->update(['permissions' => ['device' => 'r']]);
    $this->actor->refresh();
    $rows = [];
    foreach (range(1, 150) as $n) {
        $rows[] = ['user_id' => $this->actor->id, 'status' => 'active', 'uuid' => 'sample-'.$n, 'rustdesk_id' => (string) (2000 + $n)];
    }
    Device::insert($rows);
    $first = $this->actingAs($this->actor, 'web')->getJson('/web/devices')->assertOk()
        ->assertJsonCount(150, 'devices')->assertJsonPath('canReveal', false)->assertJsonPath('devices.0.key', false);
    $this->getJson('/web/devices?after='.$first->json('after'))->assertOk()
        ->assertJsonCount(1, 'devices')->assertJsonPath('devices.0.id', '2150')->assertJsonPath('after', null);
    $this->postJson('/devices/'.$this->target->id.'/saved-password/connect', ['check' => true])->assertForbidden();
});

it('shows only permitted books and safe entry metadata', function () {
    $this->role->update(['permissions' => ['device' => 'r', 'address_book' => 'r']]);
    $this->actor->refresh();
    $other = User::create(['username' => 'other', 'password' => 'test', 'is_active' => true]);
    $personal = AddressBook::personalFor($this->actor);
    $private = AddressBook::personalFor($other);
    $shared = AddressBook::create(['name' => 'Shared', 'owner_user_id' => $other->id, 'is_personal' => false]);
    $rule = $shared->rules()->create(['subject_type' => 'user', 'subject_id' => $this->actor->id, 'permission' => 1]);
    $shared->entries()->create(['rustdesk_id' => '000321', 'password_enc' => 'private-payload', 'alias' => 'Desk']);
    $this->actingAs($this->actor, 'web')->getJson('/web/books')->assertOk()->assertJsonCount(2, 'books')->assertJsonPath('books.0.id', $personal->id)->assertJsonPath('books.0.is_personal', true)->assertJsonPath('books.1.is_personal', false);
    $this->getJson('/web/books/'.$private->id)->assertNotFound();
    $this->getJson('/web/books/'.$shared->id)->assertOk()->assertJsonPath('entries.0.id', '000321')->assertDontSee('private-payload')->assertJsonMissingPath('entries.0.hash');
    $rule->delete();
    $this->getJson('/web/books/'.$shared->id)->assertNotFound();
});

it('edits an alias and attaches a second organization without moving the primary', function () {
    $main = DeviceGroup::create(['name' => 'Main']);
    $this->target->update(['device_group_id' => $main->id]);
    $extra = DeviceGroup::create(['name' => 'Another']);
    $this->actor->deviceGroups()->attach($extra);
    $this->actingAs($this->actor, 'web')->putJson('/web/devices/000123/alias', ['alias' => 'Alias'])->assertOk();
    $this->postJson('/web/devices/000123/organization', ['group_id' => $extra->id, 'request_id' => (string) Str::uuid()])->assertOk();
    expect($this->target->fresh()->alias)->toBe('Alias');
    expect($this->target->fresh()->device_group_id)->toBe($main->id);
    expect($this->target->fresh()->workGroups->modelKeys())->toBe([$extra->id]);
    $this->target->update(['user_id' => null]);
    $this->putJson('/web/devices/000123/alias', ['alias' => 'x'])->assertNotFound();
});

it('looks up INN via the registry for authorized web editors only', function () {
    $data = ['inn' => '7707083893', 'device_id' => '000123'];
    $this->actingAs($this->actor, 'web')->postJson('/web/inn-lookup', $data)->assertForbidden();
    $this->role->update(['permissions' => ['device' => 'rw', 'group' => 'rw']]);
    $this->actor->refresh();
    Setting::put('dadata_api_token', encrypt('test-key', false));
    Http::fake(['*' => Http::response(['suggestions' => [['value' => 'Example']]])]);
    $this->postJson('/web/inn-lookup', $data)->assertOk()->assertJsonPath('suggestions.0.name', 'Example')->assertDontSee('test-key');
});

it('adds only visible devices and removes only the selected book entry with current write access', function () {
    $this->role->update(['permissions' => ['device' => 'r', 'address_book' => 'rw']]);
    $this->actor->refresh();
    $other = User::create(['username' => 'other', 'password' => 'test', 'is_active' => true]);
    $private = AddressBook::personalFor($other);
    $shared = AddressBook::create(['name' => 'Shared', 'owner_user_id' => $other->id, 'is_personal' => false]);
    $rule = $shared->rules()->create(['subject_type' => 'user', 'subject_id' => $this->actor->id, 'permission' => 1]);
    $hidden = Device::withoutEvents(fn () => Device::create(['rustdesk_id' => '555', 'uuid' => 'hidden', 'status' => 'active', 'user_id' => $other->id]));
    $this->actingAs($this->actor, 'web')->getJson('/web/books')->assertOk()->assertJsonPath('books.0.writable', true)->assertJsonPath('books.1.writable', false);
    $personal = AddressBook::personalFor($this->actor);
    $path = '/web/books/'.$personal->id;
    $add = $path.'/devices/'.$this->target->id;
    $this->putJson('/web/books/'.$private->id.'/devices/'.$this->target->id)->assertNotFound();
    $this->putJson('/web/books/'.$shared->id.'/devices/'.$this->target->id)->assertForbidden();
    $this->putJson($path.'/devices/'.$hidden->id)->assertNotFound();
    $this->putJson($add)->assertOk()->assertExactJson(['added' => true]);
    $entry = $personal->entries()->sole();
    $entry->update(['alias' => 'Custom', 'hash' => 'preserved']);
    $this->putJson($add)->assertOk()->assertExactJson(['added' => false]);
    expect($entry->refresh()->alias)->toBe('Custom')->and($entry->hash)->toBe('preserved');
    $rule->update(['permission' => 2]);
    $this->putJson('/web/books/'.$shared->id.'/devices/'.$this->target->id)->assertOk();
    $this->deleteJson('/web/books/'.$shared->id.'/entries/'.$entry->id)->assertNotFound();
    $rule->update(['permission' => 1]);
    $this->deleteJson('/web/books/'.$shared->id.'/entries/'.$shared->entries()->sole()->id)->assertForbidden();
    $this->deleteJson($path.'/entries/'.$entry->id)->assertOk()->assertExactJson(['removed' => true]);
    expect($personal->entries()->count())->toBe(0)->and($shared->entries()->count())->toBe(1)->and($this->target->fresh())->not->toBeNull();
    $this->role->update(['permissions' => ['device' => 'rw', 'address_book' => 'r']]);
    $this->actor->refresh();
    $this->putJson($add)->assertRedirect(route('overview'));
    expect($personal->entries()->count())->toBe(0);
});
