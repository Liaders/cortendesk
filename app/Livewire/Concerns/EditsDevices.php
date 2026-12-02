<?php

namespace App\Livewire\Concerns;

use App\Models\ConsoleAudit;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Strategy;
use App\Models\User;
use App\Support\OrganizationSearch;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Renderless;

/**
 * The Add / Edit device modal, shared by the device list and the device
 * detail page (issue #54) so both run the same validation, scoping and audit.
 * The markup is resources/views/livewire/partials/device-edit-modal; pass it
 * editorViewData().
 */
trait EditsDevices
{
    /** Device id being edited, 0 = creating, null = modal closed. */
    public ?int $editingId = null;

    #[Locked]
    public bool $newGroupDialogOpen = false;

    #[Locked]
    public string $groupCreationToken = '';

    #[Locked]
    public string $groupCreationPurpose = 'primary';

    /** Groups created by this editor, without changing visibility grants. */
    #[Locked]
    public array $createdEditorGroupIds = [];

    #[Locked]
    public array $editorGroupLabels = [];

    public function selectEditorGroup(int $id): void
    {
        $this->authorizeConsole('device', 'rw');
        if ($id !== -1) {
            $this->formGroupId = $id;

            return;
        }
        $this->authorizeConsole('group', 'rw');
        abort_if($this->editingId === null, 403);
        $this->groupCreationPurpose = 'primary';
        $this->groupCreationToken = (string) Str::uuid();
        $this->newGroupDialogOpen = true;
    }

    public function createEditorWorkGroup(): void
    {
        $this->selectEditorGroup(-1);
        $this->groupCreationPurpose = 'work';
    }

    #[On('device-editor-group-closed')]
    public function finishEditorGroup(string $token): void
    {
        $this->authorizeConsole('device', 'rw');
        if (! $this->newGroupDialogOpen || ! hash_equals($this->groupCreationToken, $token)) {
            return;
        }
        $id = session()->pull('device-editor-groups.'.$token);
        if ($id !== null) {
            $this->authorizeConsole('group', 'rw');
            if (DeviceGroup::whereKey($id)->exists()) {
                $this->createdEditorGroupIds[] = (int) $id;
                if ($this->groupCreationPurpose === 'work') {
                    $this->formWorkGroupIds = array_values(array_unique([...$this->formWorkGroupIds, (int) $id]));
                } else {
                    $this->formGroupId = (int) $id;
                }
            }
        }
        $this->newGroupDialogOpen = false;
        $this->groupCreationToken = '';
        $this->groupCreationPurpose = 'primary';
    }

    public string $formRustdeskId = '';

    public string $formAlias = '';

    public string $formNote = '';

    public int $formGroupId = 0;

    public array $formWorkGroupIds = [];

    public int $formUserId = 0;

    /** Device-level strategy assignment (PLAN C4). 0 = none, inherit. */
    public int $formStrategyId = 0;

    /** Off = incoming only (issue #82). */
    public bool $formCanInitiate = true;

    /** Load a device the current user is allowed to see, or fail. */
    private function scopedDevice(int $id): Device
    {
        return Device::withTrashed()->visibleWithTrashed(auth()->user())->findOrFail($id);
    }

    public function edit(int $id): void
    {
        $this->authorizeConsole('device', 'rw');

        $device = $this->scopedDevice($id);
        $this->resetValidation();
        $this->editingId = $device->id;
        $this->formRustdeskId = $device->rustdesk_id;
        $this->formAlias = (string) $device->alias;
        $this->formNote = (string) $device->note;
        $this->formGroupId = (int) $device->device_group_id;
        $this->formWorkGroupIds = $device->workGroups()->pluck('device_groups.id')->all();
        $this->formUserId = (int) $device->user_id;
        $this->formCanInitiate = ! $device->isIncomingOnly();
        // Only admins may see or set strategies; for everyone else the field
        // stays 0 and save() ignores it, so it cannot be posted from a form
        // that never rendered it.
        $this->formStrategyId = auth()->user()?->is_admin
            ? (int) $device->assignedStrategyId()
            : 0;
    }

    public function save(): void
    {
        $this->authorizeConsole('device', 'rw');

        $currentDevice = $this->editingId ? $this->scopedDevice($this->editingId) : null;
        $existingWorkGroups = $currentDevice ? $currentDevice->workGroups()->pluck('device_groups.id')->all() : [];
        if ($currentDevice?->device_group_id) {
            $existingWorkGroups[] = $currentDevice->device_group_id;
        }
        $data = $this->validate([
            'formRustdeskId' => 'required|string|max:100',
            'formAlias' => 'nullable|string|max:255',
            'formNote' => 'nullable|string|max:500',
            'formGroupId' => 'integer',
            'formWorkGroupIds' => 'array|max:500',
            'formWorkGroupIds.*' => ['integer', 'distinct', Rule::in(array_merge($this->accessibleDeviceGroups()->pluck('id')->all(), $existingWorkGroups))],
            'formUserId' => 'integer',
            'formStrategyId' => 'integer',
            'formCanInitiate' => 'boolean',
        ]);

        // The select only lists groups this user may reach, but the value is
        // posted by the browser. Keeping the group the device is already in is
        // allowed: a device the user owns can sit in a group they cannot see.
        $groupId = (int) $data['formGroupId'];
        $currentGroupId = $this->editingId
            ? (int) $this->scopedDevice((int) $this->editingId)->device_group_id
            : 0;
        if ($groupId !== 0 && $groupId !== $currentGroupId && ! $this->accessibleDeviceGroups()->contains('id', $groupId)) {
            $this->addError('formGroupId', __('messages.pick_accessible_group'));

            return;
        }

        $attributes = [
            'alias' => $data['formAlias'] ?: null,
            'note' => $data['formNote'] ?: null,
            'device_group_id' => $data['formGroupId'] ?: null,
            'user_id' => $data['formUserId'] ?: null,
            'can_initiate' => (bool) $data['formCanInitiate'],
        ];

        if ($this->editingId === 0) {
            // withTrashed: the DB unique index also covers rejected/removed rows,
            // which the list hides. Say so instead of a bare "already taken".
            $existing = Device::withTrashed()->where('rustdesk_id', $data['formRustdeskId'])->first();
            if ($existing) {
                $this->addError('formRustdeskId', match (true) {
                    $existing->trashed() => __('devices.id_taken_in_recycle_bin'),
                    $existing->isPending() => __('devices.id_taken_pending'),
                    default => __('devices.id_taken'),
                });

                return;
            }
            $device = Device::create($attributes + [
                'rustdesk_id' => $data['formRustdeskId'],
                'uuid' => '',
            ]);
            ConsoleAudit::record('device.create', 'Created device '.$data['formRustdeskId'], 'device', $data['formRustdeskId']);
        } else {
            $device = $this->scopedDevice((int) $this->editingId);
            $device->update($attributes);
            ConsoleAudit::record('device.update', 'Updated device '.$device->rustdesk_id, 'device', $device->rustdesk_id);
            if ($device->wasChanged('can_initiate')) {
                ConsoleAudit::record(
                    'device.initiate',
                    'Device '.$device->rustdesk_id.' set '.($device->can_initiate ? 'allowed to start sessions' : 'incoming only'),
                    'device',
                    $device->rustdesk_id,
                );
            }

            $this->saveStrategyAssignment($device, (int) $data['formStrategyId']);
        }

        $device->workGroups()->sync(array_values(array_diff(array_map('intval', $data['formWorkGroupIds']), [(int) $data['formGroupId']])));
        $this->editingId = null;
        $this->reset('newGroupDialogOpen', 'groupCreationToken', 'groupCreationPurpose', 'createdEditorGroupIds', 'formWorkGroupIds');
    }

    /**
     * Device-level strategy assignment from the editor (PLAN C4). Admin-only,
     * and a no-op unless it actually changes: assignTo() recomputes the cached
     * resolution and an unconditional call would audit "changed" for every save.
     */
    private function saveStrategyAssignment(Device $device, int $strategyId): void
    {
        if (! auth()->user()?->is_admin) {
            return;
        }

        $current = (int) $device->assignedStrategyId();
        if ($current === $strategyId) {
            return;
        }

        if ($strategyId !== 0 && ! Strategy::whereKey($strategyId)->exists()) {
            return; // stale option in a form left open while the strategy was deleted
        }

        Strategy::assignTo(Strategy::LEVEL_DEVICE, $device->id, $strategyId ?: null);

        $name = $strategyId === 0
            ? 'none (inherits)'
            : (string) Strategy::whereKey($strategyId)->value('name');

        ConsoleAudit::record(
            'strategy.assign',
            'Device '.$device->rustdesk_id.' strategy set to '.$name,
            'device',
            $device->rustdesk_id,
        );
    }

    public function closeModal(): void
    {
        $this->editingId = null;
        $this->reset('newGroupDialogOpen', 'groupCreationToken', 'groupCreationPurpose', 'createdEditorGroupIds', 'formWorkGroupIds');
    }

    /** Device groups this actor may see and therefore may choose. */
    private function accessibleDeviceGroupQuery()
    {
        $user = auth()->user();

        return DeviceGroup::orderBy('name')
            ->when(! $user->seesAllDevices(), fn ($q) => $q->whereIn('id', array_merge($user->accessibleDeviceGroupIds(), $this->createdEditorGroupIds) ?: [0]))
            ->orderBy('id');
    }

    private function accessibleDeviceGroups()
    {
        return $this->accessibleDeviceGroupQuery()->get();
    }

    #[Renderless]
    public function searchEditorGroups(string $search = '', int $page = 1): array
    {
        $this->authorizeConsole('device', 'rw');
        abort_if($this->editingId === null, 403);
        if ($this->editingId) {
            $this->scopedDevice($this->editingId);
        }
        $page = max(1, min($page, 2147483647));
        $query = OrganizationSearch::apply($this->accessibleDeviceGroupQuery(), $search);
        $rows = $query->forPage($page, 50)->limit(51)->get(['id', 'name', 'inn']);

        return ['data' => $rows->take(50)->values()->all(), 'has_more' => $rows->count() > 50];
    }

    /**
     * What the modal partial needs. Empty collections while it is closed, so
     * a page that never opens the editor pays nothing for it.
     *
     * @return array<string, mixed>
     */
    protected function editorViewData(): array
    {
        $open = $this->editingId !== null;
        $editorDevice = $open && $this->editingId ? $this->scopedDevice($this->editingId)->load(['group', 'workGroups']) : null;
        $selected = array_merge([(int) $this->formGroupId], array_map('intval', $this->formWorkGroupIds));
        $groups = $open ? $this->accessibleDeviceGroupQuery()->limit(50)->get(['id', 'name', 'inn'])
            ->concat($this->accessibleDeviceGroupQuery()->whereIn('id', $selected)->get(['id', 'name', 'inn']))
            ->concat($editorDevice?->group ? [$editorDevice->group] : [])->unique('id')->sortBy('name') : collect();
        $workGroups = $groups->concat($editorDevice?->workGroups ?? [])->unique('id')->sortBy('name');
        $this->editorGroupLabels = $workGroups->whereIn('id', $selected)->mapWithKeys(fn ($group) => [$group->id => ['id' => $group->id, 'name' => $group->name, 'inn' => $group->inn]])->all();

        return [
            'editorGroups' => $groups,
            'editorWorkGroups' => $workGroups,
            'editorUsers' => $open ? User::orderBy('username')->get(['id', 'username']) : collect(),
            'strategies' => $this->editorStrategies(),
            'strategyExplain' => $this->editorStrategyExplain(),
        ];
    }

    /** Strategies offered by the assignment select; admin editing an existing device only. */
    private function editorStrategies()
    {
        if (! auth()->user()?->is_admin || ! $this->editingId) {
            return collect();
        }

        return Strategy::orderBy('name')->get(['id', 'name', 'enabled', 'is_default']);
    }

    /** "Effective strategy" inspector data for the editor (PLAN C4). */
    private function editorStrategyExplain(): ?array
    {
        if (! auth()->user()?->is_admin || ! $this->editingId) {
            return null;
        }

        $device = Device::withTrashed()->visibleTo(auth()->user())->find($this->editingId);

        return $device === null ? null : Strategy::explainFor($device);
    }
}
