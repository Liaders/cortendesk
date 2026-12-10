<?php

namespace App\Models;

use App\Support\OrganizationIdentity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

class DeviceGroup extends Model
{
    protected $fillable = ['name', 'note', 'inn'];

    protected $hidden = ['name_key'];

    /**
     * Deleting a folder drops its strategy assignment (pivot cascade) and, in
     * the console, detaches its devices with a query-builder update that fires
     * no model events — so re-resolve the whole fleet rather than guess which
     * devices used to live here.
     */
    protected static function booted(): void
    {
        static::saving(function (DeviceGroup $group) {
            $group->name_key = OrganizationIdentity::nameKey($group->name);
            $group->inn = trim((string) $group->inn) ?: null;
        });
        static::deleted(fn () => Strategy::recomputeAll());
    }

    public static function createWithUniqueInn(array $attributes): self
    {
        try {
            return static::create($attributes);
        } catch (UniqueConstraintViolationException $e) {
            if (! str_contains(strtolower($e->getMessage()), 'inn')) {
                throw $e;
            }
            throw ValidationException::withMessages(['inn' => __('validation.unique', ['attribute' => __('organization_import.inn')])]);
        }
    }

    public function devices(): HasMany
    {
        return $this->hasMany(Device::class);
    }

    public function workDevices(): BelongsToMany
    {
        return $this->belongsToMany(Device::class, 'device_work_groups');
    }

    /** User groups granted access to this folder. */
    public function userGroups(): BelongsToMany
    {
        return $this->belongsToMany(UserGroup::class, 'device_group_user_group');
    }

    /**
     * User-group ids "accessed from" this folder (PLAN B4): user groups whose
     * members may see this folder's devices, stored in group_accesses. This is
     * the symmetric editor for a device group; it unions with the folder picker
     * on the user-group editor (device_group_user_group) in
     * User::accessibleDeviceGroupIds().
     *
     * @return array<int,int>
     */
    public function accessorUserGroupIds(): array
    {
        return GroupAccess::query()
            ->where('target_type', GroupAccess::TARGET_DEVICE_GROUP)
            ->where('target_id', $this->id)
            ->where('accessor_type', GroupAccess::ACCESSOR_USER_GROUP)
            ->pluck('accessor_id')->map(fn ($id) => (int) $id)->all();
    }

    /** Replace the set of user groups that may access this folder's devices. */
    public function syncAccessorUserGroups(array $userGroupIds): void
    {
        GroupAccess::syncAccessors(
            GroupAccess::TARGET_DEVICE_GROUP,
            $this->id,
            array_map('intval', $userGroupIds),
        );
    }
}
