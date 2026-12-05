<?php

use App\Livewire\ConnectionReport;
use App\Livewire\DeviceList;
use App\Models\AuditConnection;
use App\Models\ClientToken;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Role;
use App\Models\User;
use App\Services\SessionWorkGroups;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(now()->startOfSecond());
    $this->admin = User::create(['username' => 'admin', 'password' => 'test', 'is_admin' => true, 'is_active' => true]);
    $this->mainGroup = DeviceGroup::create(['name' => 'Accounting office']);
    $this->customer = DeviceGroup::create(['name' => 'Customer A']);
    $this->target = Device::withoutEvents(fn () => Device::create(['rustdesk_id' => 'target', 'uuid' => 'target', 'status' => 'active', 'device_group_id' => $this->mainGroup->id]));
    $this->token = ClientToken::issue($this->admin, ['id' => 'source']);
});

function workClient(ClientToken $token)
{
    Auth::forgetGuards();

    return test()->withToken($token->token);
}

function workSession(array $attributes = []): AuditConnection
{
    $row = new AuditConnection($attributes + [
        'action' => 'authorized', 'rustdesk_id' => 'target', 'from_peer' => 'source',
        'conn_id' => 1, 'session_id' => '123', 'created_at' => now()->subHour(), 'closed_at' => now(),
    ]);
    $row->created_at = now()->subHour();
    SessionWorkGroups::snapshot($row);
    $row->save();

    return $row;
}

it('edits additional groups while retaining the main group and device access rules', function () {
    $this->actingAs($this->admin);
    Livewire::test(DeviceList::class)->call('edit', $this->target->id)
        ->set('formWorkGroupIds', [$this->mainGroup->id, $this->customer->id])->call('save')->assertHasNoErrors();
    expect($this->target->fresh()->device_group_id)->toBe($this->mainGroup->id);
    expect($this->target->fresh()->workGroups->pluck('id')->all())->toBe([$this->customer->id]);
    $viewer = User::create(['username' => 'viewer', 'password' => 'test']);
    $viewer->deviceGroups()->attach($this->customer);
    expect(Device::visibleTo($viewer)->whereKey($this->target->id)->exists())->toBeFalse();
    $this->target->update(['user_id' => $viewer->id]);
    $role = Role::create(['name' => 'Device manager', 'permissions' => ['device' => 'rw']]);
    $viewer->update(['role_id' => $role->id]);
    $hidden = DeviceGroup::create(['name' => 'Hidden group']);
    $this->actingAs($viewer->fresh());
    Livewire::test(DeviceList::class)->call('edit', $this->target->id)
        ->set('formWorkGroupIds', [$hidden->id])->call('save')->assertHasErrors('formWorkGroupIds.0');
    expect($this->target->fresh()->workGroups->pluck('id')->all())->toBe([$this->customer->id]);
});

it('snapshots automatic attribution and keeps it after reassignment or deletion', function () {
    $row = workSession();
    expect($row->work_group_status)->toBe('automatic');
    expect($row->work_group_id)->toBe($this->mainGroup->id);
    $this->mainGroup->update(['name' => 'Renamed']);
    $this->target->update(['device_group_id' => $this->customer->id]);
    $row->update(['action' => 'close']);
    expect($row->fresh()->work_group_name)->toBe('Accounting office');
    $this->mainGroup->delete();
    expect($row->fresh()->work_group_name)->toBe('Accounting office');
});

it('resets additional work groups between editing and creating devices', function () {
    $this->target->workGroups()->attach($this->customer);
    $this->actingAs($this->admin);
    Livewire::test(DeviceList::class)->call('edit', $this->target->id)
        ->assertSet('formWorkGroupIds', [$this->customer->id])->call('closeModal')->call('create')
        ->assertSet('formWorkGroupIds', [])->set('formRustdeskId', 'new-target')
        ->set('formGroupId', $this->mainGroup->id)->set('formWorkGroupIds', [$this->customer->id])->call('save')->assertHasNoErrors();
    expect(Device::where('rustdesk_id', 'new-target')->firstOrFail()->workGroups->pluck('id')->all())->toBe([$this->customer->id]);
});

it('waits for login and leaves sessions from old clients explicitly unassigned', function () {
    $this->target->workGroups()->attach($this->customer);
    $this->postJson('/api/audit/conn', ['action' => 'new', 'id' => 'target', 'conn_id' => 77])->assertOk();
    $row = AuditConnection::firstOrFail();
    expect($row->work_group_status)->toBeNull();
    $payload = ['id' => 'target', 'conn_id' => 77, 'peer' => ['source', 'Operator'], 'type' => 0, 'session_id' => '18446744073709551614'];
    $this->postJson('/api/audit/conn', $payload)->assertOk();
    expect($row->fresh()->work_group_status)->toBe('required');
    expect($row->fresh()->work_group_id)->toBeNull();
    expect($row->fresh()->session_id)->toBe('18446744073709551614');
    $this->postJson('/api/audit/conn', ['action' => 'close', 'id' => 'target', 'conn_id' => 77])->assertOk();
    expect($row->fresh()->work_group_status)->toBe('required');
});

it('selects only an allowed group once and accepts retries without renaming history', function () {
    $this->target->workGroups()->attach($this->customer);
    $row = workSession();
    workClient($this->token)->getJson('/api/statusdesk/devices/target/work-groups')
        ->assertOk()->assertJsonPath('selection_required', true)->assertJsonCount(2, 'groups');
    $url = '/api/statusdesk/sessions/'.$row->guid.'/work-group';
    workClient($this->token)->putJson($url, ['group_id' => 999999])->assertStatus(422);
    workClient($this->token)->putJson($url, ['group_id' => $this->customer->id])->assertOk();
    $this->customer->update(['name' => 'Renamed customer']);
    $this->target->workGroups()->detach();
    workClient($this->token)->putJson($url, ['group_id' => $this->customer->id])->assertOk();
    workClient($this->token)->putJson($url, ['group_id' => $this->mainGroup->id])->assertStatus(409);
    expect($row->fresh()->work_group_name)->toBe('Customer A');
    expect($row->fresh()->work_group_status)->toBe('selected');
    workClient($this->token)->getJson($url)->assertOk()->assertJsonPath('status', 'selected')
        ->assertJsonPath('group.name', 'Customer A')->assertJsonCount(0, 'groups');
});

it('records authorized audits without a preceding attempt and preserves attribution on retries', function () {
    $payload = ['id' => 'target', 'conn_id' => 88, 'peer' => ['source', 'Operator'], 'type' => 0, 'session_id' => '456'];
    $this->postJson('/api/audit/conn', $payload)->assertOk();
    $row = AuditConnection::firstOrFail();
    expect($row->work_group_name)->toBe('Accounting office');
    $this->mainGroup->update(['name' => 'Renamed']);
    $this->target->workGroups()->attach($this->customer);
    $this->postJson('/api/audit/conn', $payload)->assertOk();
    expect(AuditConnection::count())->toBe(1);
    expect($row->fresh()->work_group_status)->toBe('automatic');
    expect($row->fresh()->work_group_name)->toBe('Accounting office');
});

it('requires a valid token, visible target and the exact initiating device', function () {
    $this->target->workGroups()->attach($this->customer);
    $row = workSession();
    $url = '/api/statusdesk/sessions/'.$row->guid.'/work-group';
    $this->getJson('/api/statusdesk/devices/target/work-groups')->assertUnauthorized();
    $other = ClientToken::issue($this->admin, ['id' => 'other-device']);
    workClient($other)->putJson($url, ['group_id' => $this->customer->id])->assertNotFound();
    $viewer = User::create(['username' => 'viewer', 'password' => 'test', 'is_active' => true]);
    $hiddenToken = ClientToken::issue($viewer, ['id' => 'source']);
    workClient($hiddenToken)->getJson('/api/statusdesk/devices/target/work-groups')->assertNotFound();
    workClient($hiddenToken)->putJson($url, ['group_id' => $this->customer->id])->assertNotFound();
    expect($row->fresh()->work_group_id)->toBeNull();
});

it('filters and exports recorded work groups separately from physical device groups', function () {
    $automatic = workSession();
    $this->target->workGroups()->attach($this->customer);
    $selected = workSession(['session_id' => '456']);
    workClient($this->token)->putJson('/api/statusdesk/sessions/'.$selected->guid.'/work-group', ['group_id' => $this->customer->id])->assertOk();
    workSession(['session_id' => '789']);
    $this->actingAs($this->admin);
    Livewire::test(ConnectionReport::class)->assertViewHas('count', 3)
        ->set('workGroup', (string) $this->customer->id)->assertViewHas('count', 1)
        ->assertViewHas('total', 3600)
        ->assertViewHas('breakdown', fn ($rows) => array_values($rows)[0]['name'] === 'Customer A')
        ->set('workGroup', 'unassigned')->assertViewHas('count', 1);
    $report = new ConnectionReport;
    $report->mount();
    $report->workGroup = 'unassigned';
    app()->setLocale('ru');
    ob_start();
    $report->exportXlsx()->sendContent();
    $bytes = ob_get_clean();
    $path = tempnam(sys_get_temp_dir(), 'work-groups-xlsx-');
    $zip = new ZipArchive;
    try {
        file_put_contents($path, $bytes);
        expect($zip->open($path))->toBeTrue();
        expect($zip->getFromName('xl/sharedStrings.xml'))->toContain('Организация учёта времени', 'Организация не выбрана');
    } finally {
        $zip->close();
        unlink($path);
    }
});

it('keeps legacy rows on their existing report path and translates every new label', function () {
    DB::table('audit_connections')->insert(['rustdesk_id' => 'target', 'from_peer' => 'source', 'created_at' => now()->subHour(), 'closed_at' => now()]);
    $this->actingAs($this->admin);
    Livewire::test(ConnectionReport::class)->set('workGroup', (string) $this->mainGroup->id)->assertViewHas('count', 1);
    expect(AuditConnection::first()->work_group_status)->toBeNull();
    $english = require base_path('lang/en/work_groups.php');
    foreach (array_keys(User::LOCALES) as $locale) {
        $messages = require base_path('lang/'.$locale.'/work_groups.php');
        expect(array_keys($messages))->toBe(array_keys($english));
        foreach ($messages as $message) {
            expect(trim($message))->not->toBe('');
        }
    }
});

it('splits one GUID into historical intervals in the report and workbook', function () {
    $this->travelTo(Carbon::parse('2026-03-10 10:00:00', 'UTC'));
    $row = workSession(['closed_at' => null]);
    $row->created_at = now();
    $row->save();
    $url = '/api/statusdesk/sessions/'.$row->guid.'/work-group';
    $other = workSession(['closed_at' => null, 'from_peer' => 'another-source']);
    $command = ['group_id' => $this->customer->id, 'expected_revision' => 0, 'attach_device_if_needed' => true];
    workClient($this->token)->postJson('/api/statusdesk/sessions/'.$other->guid.'/work-group/switch', $command)->assertNotFound();
    workClient($this->token)->getJson($url)->assertJsonPath('work_group_revision', 0)
        ->assertJsonPath('permissions.can_switch_work_group', true);
    $this->travel(18)->minutes();
    $snapshot = workClient($this->token)->postJson($url.'/switch', $command)->assertOk()
        ->assertJsonPath('group.id', $this->customer->id)->assertJsonPath('work_group_revision', 1)
        ->assertJsonCount(2, 'bindings')->json();
    workClient($this->token)->getJson($url)->assertExactJson($snapshot);
    workClient($this->token)->postJson($url.'/switch', $command)->assertExactJson($snapshot);
    workClient($this->token)->postJson($url.'/switch', array_replace($command, ['attach_device_if_needed' => false]))->assertConflict();
    workClient($this->token)->putJson($url, ['group_id' => $this->mainGroup->id])->assertConflict();
    expect($other->fresh()->work_group_revision)->toBe(0);
    $this->actingAs($this->admin);
    Livewire::test(ConnectionReport::class)->assertViewHas('active', 2)->assertViewHas('total', 0);
    $this->travel(25)->minutes();
    // The target sends its usual close; the second connection has a different connection ID.
    $other->update(['conn_id' => 2]);
    $this->postJson('/api/audit/conn', ['id' => 'target', 'conn_id' => 1, 'action' => 'close'])->assertOk();
    $this->mainGroup->update(['name' => 'Renamed']);
    $this->customer->delete();
    workClient($this->token)->getJson($url)->assertJsonPath('group.name', 'Customer A')
        ->assertJsonPath('permissions.can_switch_work_group', false);
    workClient($this->token)->postJson($url.'/switch', $command)->assertConflict();
    $this->actingAs($this->admin);
    $report = Livewire::test(ConnectionReport::class)->assertViewHas('total', 2580)->assertViewHas('unique', 2580)
        ->assertViewHas('count', 2)->assertViewHas('active', 1)
        ->assertViewHas('breakdown', fn ($groups) => $groups[$this->mainGroup->id] === ['name' => 'Accounting office', 'count' => 1, 'seconds' => 1080]
            && $groups[$this->customer->id] === ['name' => 'Customer A', 'count' => 1, 'seconds' => 1500]);
    foreach ([$this->mainGroup->id => 1080, $this->customer->id => 1500] as $id => $seconds) {
        $report->set('workGroup', (string) $id)->assertViewHas('total', $seconds);
        ob_start();
        $report->instance()->exportXlsx()->sendContent();
        $bytes = ob_get_clean();
        $temp = tempnam(sys_get_temp_dir(), 'switch-xlsx-');
        $zip = new ZipArchive;
        try {
            file_put_contents($temp, $bytes);
            expect($zip->open($temp))->toBeTrue();
            foreach (['sheet2' => 'C2', 'sheet3' => 'C2', 'sheet4' => 'F2'] as $sheet => $cell) {
                $xml = simplexml_load_string($zip->getFromName('xl/worksheets/'.$sheet.'.xml'));
                $xml->registerXPathNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
                $value = $xml->xpath("//x:c[@r='$cell']/x:v")[0];
                expect((int) round((float) $value * 86400))->toBe($seconds);
            }
        } finally {
            $zip->close();
            unlink($temp);
        }
    }
});

it('rejects a stale A to B command after returning to A and clips repeated organizations at midnight', function () {
    $this->travelTo(Carbon::parse('2026-03-10 20:50:00', 'UTC'));
    $row = workSession(['closed_at' => null]);
    $row->created_at = now();
    $row->save();
    $this->target->workGroups()->attach($this->customer);
    $url = '/api/statusdesk/sessions/'.$row->guid.'/work-group/switch';
    $toB = ['expected_revision' => 0, 'group_id' => $this->customer->id];
    $this->travel(15)->minutes();
    workClient($this->token)->postJson($url, $toB)->assertOk();
    $this->travel(20)->minutes();
    workClient($this->token)->postJson($url, ['expected_revision' => 1, 'group_id' => $this->mainGroup->id])->assertOk();
    workClient($this->token)->postJson($url, $toB)->assertConflict();
    $this->travel(10)->minutes();
    $row->update(['closed_at' => now()]);
    $this->actingAs($this->admin);
    Livewire::test(ConnectionReport::class)->set('dateFrom', '11.3.2026')->set('dateTo', '11.3.2026')
        ->assertViewHas('count', 1)->assertViewHas('total', 2100)->assertViewHas('unique', 2100)
        ->set('workGroup', (string) $this->mainGroup->id)->assertViewHas('total', 900)
        ->assertViewHas('breakdown', fn ($groups) => $groups[$this->mainGroup->id]['count'] === 1);
});

it('requires visibility, the exact source token and management permission for new attachments', function () {
    $row = workSession(['closed_at' => null]);
    $url = '/api/statusdesk/sessions/'.$row->guid.'/work-group/switch';
    $payload = ['group_id' => $this->customer->id, 'expected_revision' => 0, 'attach_device_if_needed' => true];
    $this->postJson($url, $payload)->assertUnauthorized();
    $reader = Role::create(['name' => 'Read devices', 'permissions' => ['device' => 'r']]);
    $viewer = User::create(['username' => 'operator', 'password' => 'test', 'is_active' => true, 'role_id' => $reader->id]);
    $token = ClientToken::issue($viewer, ['id' => 'source']);
    workClient($token)->postJson($url, $payload)->assertNotFound();
    $this->target->update(['user_id' => $viewer->id]);
    workClient($token)->postJson($url, $payload)->assertForbidden();
    $role = Role::create(['name' => 'Device management', 'permissions' => ['device' => 'rw']]);
    $viewer->update(['role_id' => $role->id]);
    workClient($token)->postJson($url, $payload)->assertUnprocessable();
    expect($row->fresh()->work_group_revision)->toBe(0);
    expect($this->target->fresh()->workGroups)->toBeEmpty();
    expect(DB::table('session_work_group_history')->count())->toBe(0);
});

it('rolls back a new binding when the transition cannot be recorded', function () {
    $row = workSession(['closed_at' => null]);
    DB::unprepared("CREATE TRIGGER reject_switch BEFORE INSERT ON session_work_group_history BEGIN SELECT RAISE(ABORT, 'rejected test transition'); END");
    workClient($this->token)->postJson('/api/statusdesk/sessions/'.$row->guid.'/work-group/switch', [
        'group_id' => $this->customer->id, 'expected_revision' => 0, 'attach_device_if_needed' => true,
    ])->assertInternalServerError();
    expect($this->target->fresh()->workGroups)->toBeEmpty();
    expect($row->fresh()->work_group_revision)->toBe(0);
    expect($row->fresh()->work_group_id)->toBe($this->mainGroup->id);
});

it('retains the first selection from login and ignores a delayed close for a different session', function () {
    $this->travelTo(Carbon::parse('2026-03-10 10:00:00', 'UTC'));
    $this->target->workGroups()->attach($this->customer);
    $row = workSession(['closed_at' => null]);
    $row->created_at = now();
    $row->save();
    $url = '/api/statusdesk/sessions/'.$row->guid.'/work-group';
    $this->travel(5)->minutes();
    workClient($this->token)->postJson($url.'/switch', ['group_id' => $this->customer->id, 'expected_revision' => 0])->assertConflict();
    workClient($this->token)->putJson($url, ['group_id' => $this->mainGroup->id])->assertOk();
    $this->postJson('/api/audit/conn', ['id' => 'target', 'conn_id' => 1, 'action' => 'close', 'session_id' => 'different'])->assertOk();
    expect($row->fresh()->closed_at)->toBeNull();
    workClient($this->token)->postJson($url.'/switch', ['group_id' => $this->customer->id, 'expected_revision' => 0])->assertOk();
    $this->travel(2)->minutes();
    AuditConnection::closeStaleSessions();
    $end = $row->fresh()->closed_at;
    expect($end)->not->toBeNull();
    $this->travel(2)->minutes();
    $this->postJson('/api/audit/conn', ['id' => 'target', 'conn_id' => 1, 'action' => 'close', 'session_id' => '123'])->assertOk();
    expect($row->fresh()->closed_at->equalTo($end))->toBeTrue();
    $this->actingAs($this->admin);
    Livewire::test(ConnectionReport::class)->assertViewHas('count', 1)->assertViewHas('total', 420)
        ->assertViewHas('breakdown', fn ($groups) => $groups[$this->mainGroup->id]['seconds'] === 300 && $groups[$this->customer->id]['seconds'] === 120);
});
