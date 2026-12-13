<?php

namespace App\Services;

use App\Models\ConsoleAudit;
use App\Models\Device;
use App\Models\User;
use Illuminate\Encryption\Encrypter;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

final class DevicePasswordVault
{
    private static function key(): string
    {
        $setting = (string) config('device-passwords.key');

        return str_starts_with($setting, 'base64:') ? (base64_decode(substr($setting, 7), true) ?: '') : '';
    }

    public static function enabled(): bool
    {
        $key = self::key();
        $appKey = (string) config('app.key');
        if (str_starts_with($appKey, 'base64:')) {
            $appKey = base64_decode(substr($appKey, 7), true) ?: '';
        }

        return strlen($key) === 32 && ! hash_equals($appKey, $key);
    }

    public static function capabilities(User $user): array
    {
        $visible = self::enabled() && $user->consoleAllows('device') && $user->consoleAllows('device_password');

        return ['version' => 1, 'policy_version' => 1, 'remember_until_end_of_day_supported' => true, 'can_see_presence' => $visible,
            'bulk_delete_version' => 1, 'can_delete_all' => self::canDeleteAll($user),
            'can_reveal' => $visible && $user->consoleAllows('device_password', 'rw'),
            'can_open_device_page' => $visible];
    }

    public static function check(User $user): void
    {
        if (! self::capabilities($user)['can_reveal']) {
            self::fail('forbidden', 403);
        }
    }

    public static function canDeleteAll(User $user): bool
    {
        return self::enabled() && $user->consoleAllows('device_password_delete_all', 'rw');
    }

    public static function lockWrites(): void
    {
        // A write acquires the SQLite database lock and the SQL row lock on other drivers.
        DB::table('password_vault_lock')->where('id', 1)->update(['version' => DB::raw('1 - version')]);
    }

    public static function deleteAll(): int
    {
        return DB::transaction(function () {
            self::lockWrites();
            $count = DB::table('device_passwords')->delete();
            ConsoleAudit::record('device.password.delete_all', 'All device passwords on this server; deleted: '.$count, 'server');

            return $count;
        }, 5);
    }

    public static function canSaveFromClient(User $user): bool
    {
        return self::enabled() && $user->consoleAllows('device') && $user->consoleAllows('device_password_save', 'rw');
    }

    public static function reply(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, ['Cache-Control' => 'no-store']);
    }

    public static function fail(string $code, int $status, array $extra = []): never
    {
        throw new HttpResponseException(self::reply(['error' => ['code' => $code] + $extra], $status));
    }

    public static function perform(Device $device, string $action, #[\SensitiveParameter] ?string $password): array
    {
        return DB::transaction(function () use ($device, $action, $password) {
            if (in_array($action, ['save', 'delete'], true)) {
                self::lockWrites();
            }
            $vault = DB::table('device_passwords');
            $record = (clone $vault)->where('device_id', $device->id);
            $cipher = new Encrypter(self::key(), 'aes-256-gcm');
            $result = ['ok' => true];
            if ($action === 'save') {
                if ($password === null || $password === '' || strlen($password) > 4096) {
                    self::fail('invalid_request', 422);
                }
                $plain = $device->id."\n".$password;
                $old = $record->lockForUpdate()->value('ciphertext');
                if ($old === null || ! hash_equals($cipher->decryptString($old), $plain)) {
                    $vault->upsert([['device_id' => $device->id, 'ciphertext' => $cipher->encryptString($plain)]],
                        ['device_id'], ['ciphertext']);
                }
            } elseif ($action === 'delete') {
                $record->delete();
            } else {
                $value = $record->value('ciphertext');
                if ($value === null) {
                    self::fail('password_not_found', 404);
                }
                $plain = $cipher->decryptString($value);
                $prefix = $device->id."\n";
                if (! str_starts_with($plain, $prefix)) {
                    self::fail('confirmation_unavailable', 503);
                }
                $result = ['password' => substr($plain, strlen($prefix))];
            }
            ConsoleAudit::record('device.password.'.$action, 'Device password: '.$action, 'device', (string) $device->id);

            return $result;
        }, 5);
    }
}
