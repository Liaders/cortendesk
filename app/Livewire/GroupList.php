<?php

namespace App\Livewire;

use App\Livewire\Concerns\AuthorizesConsole;
use App\Livewire\Concerns\ImportsOrganizations;
use App\Models\ConsoleAudit;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\GroupAccess;
use App\Models\UserGroup;
use App\Rules\OrganizationInn;
use App\Support\OrganizationIdentity;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

class GroupList extends Component
{
    use AuthorizesConsole, ImportsOrganizations, WithFileUploads, WithPagination;

    protected string $paginationTheme = 'bootstrap';

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: 50)]
    public int $perPage = 50;

    public string $grantSearch = '';

    public string $inn = '';

    public function updatedSearch(): void
    {
        $this->resetPage('organizationsPage');
        $this->resetPage('usersPage');
    }

    public function updatedPerPage(): void
    {
        $this->updatedSearch();
    }

    #[Locked]
    public bool $deviceEditor = false;

    #[Locked]
    public string $editorToken = '';

    #[Locked]
    public ?int $viewingOrganizationId = null;

    public function showOrganizationDevices(int $id): void
    {
        $this->authorizeConsole('group', 'r');
        $this->authorizeConsole('device', 'r');
        DeviceGroup::findOrFail($id);
        $this->viewingOrganizationId = $this->viewingOrganizationId === $id ? null : $id;
    }

    public function closeOrganizationDevices(): void
    {
        $this->viewingOrganizationId = null;
    }

    #[Url(except: 'devices')]
    public string $tab = 'devices';

    // Modal state — $editing null means "create".
    public bool $showModal = false;

    public string $modalType = 'devices'; // devices|users

    public ?int $editing = null;

    public string $name = '';

    public string $note = '';

    /** @var array<int,int> device_group ids granted to the user group being edited */
    public array $device_group_ids = [];

    /**
     * @var array<int,int> user-group ids "accessed from" the group being edited
     *                     (whose members may see this group). PLAN B4.
     */
    public array $accessor_group_ids = [];

    /**
     * Groups needs "View" to open (PLAN D4). The `group` area covers BOTH
     * device groups and user groups, exactly as the API-token matrix does.
     */
    public function mount(bool $deviceEditor = false, string $editorToken = ''): void
    {
        $this->authorizeConsole('group', 'r');
        if ($deviceEditor) {
            $this->authorizeConsole('device', 'rw');
            $this->deviceEditor = true;
            $this->editorToken = $editorToken;
            $this->create('devices');
        }
    }

    public function setTab(string $tab): void
    {
        if (in_array($tab, ['devices', 'users'], true)) {
            $this->tab = $tab;
            $this->search = '';
            $this->updatedSearch();
        }
    }

    public function create(string $type): void
    {
        $this->authorizeConsole('group', 'rw');

        $this->resetForm();
        $this->modalType = $this->validType($type);
        $this->showModal = true;
    }

    public function edit(string $type, int $id): void
    {
        $this->authorizeConsole('group', 'rw');

        $this->resetForm();
        $this->modalType = $this->validType($type);
        $group = $this->model()::findOrFail($id);

        $this->editing = $group->id;
        $this->name = $group->name;
        $this->note = $group->note ?? '';
        $this->inn = $group instanceof DeviceGroup ? (string) $group->inn : '';
        if ($group instanceof UserGroup) {
            $this->device_group_ids = $group->deviceGroups()->pluck('device_groups.id')->all();
        }
        // "Accessed from": which user groups may see this group (B4). Applies to
        // both device groups (folder access) and user groups (group-mate access).
        $this->accessor_group_ids = $group->accessorUserGroupIds();
        $this->showModal = true;
    }

    public function save(): void
    {
        $this->authorizeConsole('group', 'rw');
        if ($this->deviceEditor) {
            $this->authorizeConsole('device', 'rw');
            $this->modalType = 'devices';
            $this->editing = null;
        }

        $this->name = trim($this->name);
        $this->inn = trim($this->inn);
        $validated = $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:500'],
            'device_group_ids' => ['array'],
            'device_group_ids.*' => [Rule::exists('device_groups', 'id')],
            'accessor_group_ids' => ['array'],
            'accessor_group_ids.*' => [Rule::exists('user_groups', 'id')],
            'inn' => $this->modalType === 'devices' ? [$this->editing ? 'nullable' : 'required', 'string', new OrganizationInn, Rule::unique('device_groups', 'inn')->ignore($this->editing)] : ['nullable'],
        ]);

        $deviceGroupIds = array_map('intval', $validated['device_group_ids'] ?? []);
        $accessorGroupIds = array_map('intval', $validated['accessor_group_ids'] ?? []);
        unset($validated['device_group_ids'], $validated['accessor_group_ids']);
        if ($this->modalType === 'users') {
            unset($validated['inn']);
        } else {
            $validated['inn'] = $validated['inn'] ?: null;
        }

        $validated['note'] = ($validated['note'] ?? '') !== '' ? $validated['note'] : null;

        if ($this->editing) {
            $group = $this->model()::findOrFail($this->editing);
            $group->update($validated);
        } else {
            $group = $this->modalType === 'devices' ? DeviceGroup::createWithUniqueInn($validated) : $this->model()::create($validated);
        }

        // ---- Escalation guards for a delegated group-manager (PLAN D4) -------
        // `group: rw` is a console verb, not row scope. Both syncs below hand
        // out DEVICE visibility (User::accessibleDeviceGroupIds unions
        // device_group_user_group and the device-group side of group_accesses),
        // so a role-holder who is a member of the group being edited could
        // otherwise grant themselves the whole fleet. They may only ever pass on
        // folders they can already see, and grants outside their reach are left
        // exactly as they were — the editor never showed them.
        $actor = auth()->user();
        $isSuperAdmin = (bool) $actor?->is_admin;

        // Folder access granted to every member of this user group.
        if ($group instanceof UserGroup) {
            if (! $isSuperAdmin) {
                $existing = $group->deviceGroups()->pluck('device_groups.id')
                    ->map(fn ($id) => (int) $id)->all();
                $deviceGroupIds = array_values(array_unique(array_merge(
                    $this->grantableDeviceGroupIds($deviceGroupIds),
                    array_diff($existing, $this->grantableDeviceGroupIds($existing)),
                )));
            }

            $group->deviceGroups()->sync($deviceGroupIds);
        }

        // "Accessed from": user groups whose members may see this group (B4).
        // A group can never be accessed from itself.
        //
        // On a DEVICE group this is the same grant from the other side, so a
        // delegate may only edit it for a folder they can see themselves.
        if ($group instanceof DeviceGroup && ! $isSuperAdmin
            && $this->grantableDeviceGroupIds([$group->id]) === []) {
            $accessorGroupIds = $group->accessorUserGroupIds();
        }

        $group->syncAccessorUserGroups(
            $group instanceof UserGroup
                ? array_values(array_diff($accessorGroupIds, [$group->id]))
                : $accessorGroupIds
        );

        $kind = $group instanceof UserGroup ? 'user group' : 'device group';
        ConsoleAudit::record(
            $this->editing ? 'group.update' : 'group.create',
            ($this->editing ? 'Updated' : 'Created').' '.$kind.' '.$group->name,
            'group',
            $group->name,
        );

        if ($this->deviceEditor) {
            session()->put('device-editor-groups.'.$this->editorToken, $group->id);
        }

        $this->closeModal();
    }

    public function chooseExistingOrganization(int $id): void
    {
        $this->authorizeConsole('group', 'rw');
        $actor = auth()->user();
        $group = DeviceGroup::query()->when(! $actor->is_admin, fn ($q) => $q->whereIn('id', $actor->accessibleDeviceGroupIds()))->findOrFail($id);
        if ($this->deviceEditor) {
            $this->authorizeConsole('device', 'rw');
            session()->put('device-editor-groups.'.$this->editorToken, $group->id);
            $this->closeModal();
        } else {
            $this->edit('devices', $group->id);
        }
    }

    public function deleteGroup(string $type, int $id): void
    {
        $this->authorizeConsole('group', 'rw');

        $type = $this->validType($type);

        if ($type === 'devices') {
            $group = DeviceGroup::findOrFail($id);
            $name = $group->name;
            Device::where('device_group_id', $id)->update(['device_group_id' => null]);
            GroupAccess::purgeFor(GroupAccess::TARGET_DEVICE_GROUP, $group->id);
            $group->delete();
        } else {
            $group = UserGroup::findOrFail($id);
            $name = $group->name;
            $group->users()->detach();
            $group->deviceGroups()->detach();
            // Drop group_accesses where this user group is accessor or target.
            GroupAccess::purgeFor(GroupAccess::ACCESSOR_USER_GROUP, $group->id);
            $group->delete();
        }

        $kind = $type === 'devices' ? 'device group' : 'user group';
        ConsoleAudit::record('group.delete', 'Deleted '.$kind.' '.$name, 'group', $name);
    }

    public function closeModal(): void
    {
        if ($this->deviceEditor) {
            $this->dispatch('device-editor-group-closed', token: $this->editorToken);
        }
        $this->showModal = false;
        $this->resetForm();
    }

    private function resetForm(): void
    {
        $this->reset('editing', 'name', 'note', 'inn', 'grantSearch', 'device_group_ids', 'accessor_group_ids');
        $this->resetValidation();
    }

    private function validType(string $type): string
    {
        return $type === 'users' ? 'users' : 'devices';
    }

    /** @return class-string<DeviceGroup|UserGroup> */
    private function model(): string
    {
        return $this->modalType === 'users' ? UserGroup::class : DeviceGroup::class;
    }

    public function render()
    {
        $this->authorizeConsole('group', 'r');
        if ($this->viewingOrganizationId !== null) {
            $this->authorizeConsole('group', 'r');
            $this->authorizeConsole('device', 'r');
        }
        $visibleIds = Device::visibleTo(auth()->user())->select('devices.id');
        $organization = $this->tab === 'devices' && $this->viewingOrganizationId ? DeviceGroup::find($this->viewingOrganizationId) : null;
        $additional = fn ($q) => $q->whereIn('devices.id', clone $visibleIds)
            ->where(fn ($q) => $q->whereNull('devices.device_group_id')->orWhereColumn('devices.device_group_id', '!=', 'device_work_groups.device_group_id'));

        $size = in_array($this->perPage, [25, 50, 100], true) ? $this->perPage : 50;
        $needle = OrganizationIdentity::nameKey(mb_substr($this->search, 0, 255));
        $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $needle).'%';
        $organizations = DeviceGroup::query()->when($needle !== '', fn ($q) => $q->where(fn ($q) => $q->whereRaw("name_key LIKE ? ESCAPE '!'", [$pattern])->orWhereRaw("inn LIKE ? ESCAPE '!'", [$pattern])));
        $grantNeedle = OrganizationIdentity::nameKey(mb_substr($this->grantSearch, 0, 255));
        $grantPattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $grantNeedle).'%';
        $grantOptions = $this->showModal && $this->modalType === 'users'
            ? DeviceGroup::query()->when(! auth()->user()->is_admin, fn ($q) => $q->whereIn('id', auth()->user()->accessibleDeviceGroupIds()))
                ->when($grantNeedle !== '', fn ($q) => $q->where(fn ($q) => $q->whereRaw("name_key LIKE ? ESCAPE '!'", [$grantPattern])->orWhereRaw("inn LIKE ? ESCAPE '!'", [$grantPattern])))
                ->orderBy('name')->orderBy('id')->limit(50)->get(['id', 'name', 'inn']) : collect();

        return view($this->deviceEditor ? 'livewire.device-editor-group' : 'livewire.group-list', [
            'deviceGroups' => ($this->tab !== 'devices' || $this->deviceEditor ? DeviceGroup::whereRaw('1=0') : $organizations)->withCount([
                'devices' => fn ($q) => $q->whereIn('devices.id', clone $visibleIds),
                'workDevices' => $additional,
            ])->orderBy('name')->orderBy('id')->paginate($size, ['*'], 'organizationsPage'),
            'organizationsTotal' => DeviceGroup::count(),
            'userGroupsTotal' => UserGroup::count(),
            'viewedOrganization' => $organization,
            'primaryDevices' => $organization ? $organization->devices()->whereIn('devices.id', clone $visibleIds)->orderBy('rustdesk_id')->get() : collect(),
            'additionalDevices' => $organization ? $additional($organization->workDevices())->orderBy('rustdesk_id')->get() : collect(),
            'userGroups' => UserGroup::withCount('users')->with('deviceGroups')
                ->when($this->tab !== 'users' || $this->deviceEditor, fn ($q) => $q->whereRaw('1=0'))
                ->when($needle !== '', fn ($q) => $q->where('name', 'like', '%'.mb_substr($this->search, 0, 255).'%'))
                ->orderBy('name')->orderBy('id')->paginate($size, ['*'], 'usersPage'),
            'accessorUserGroups' => $this->showModal ? UserGroup::orderBy('name')->get(['id', 'name']) : collect(),
            // The folder picker inside the editor offers only what save() would
            // accept from this actor; the lists above are the screen itself and
            // stay whole.
            'grantableDeviceGroups' => $grantOptions,
        ] + ($this->deviceEditor ? [] : $this->importViewData()));
    }
}
