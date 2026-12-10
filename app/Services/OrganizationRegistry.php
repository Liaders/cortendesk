<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;

final class OrganizationRegistry
{
    public const TOKEN = 'dadata_api_token';

    public static function lookup(Builder $visible, string $inn): array
    {
        $existing = $visible->where('inn', $inn)->first(['id', 'name']);
        $result = ['inn' => $inn, 'existing' => $existing?->only(['id', 'name']), 'suggestions' => []];
        if ($existing) {
            return $result;
        }
        $encrypted = Setting::get(self::TOKEN);
        abort_unless($encrypted, 503);
        try {
            $response = Http::withoutRedirecting()->timeout(7)->acceptJson()
                ->withToken(Crypt::decryptString($encrypted), 'Token')
                ->post('https://suggestions.dadata.ru/suggestions/api/4_1/rs/findById/party', ['query' => $inn]);
        } catch (ConnectionException|DecryptException) {
            abort(503);
        }
        abort_unless($response->successful() && is_array($response->json('suggestions')), 503);
        foreach ($response->json('suggestions') as $item) {
            $name = trim((string) ($item['value'] ?? ''));
            if ($name === '' && data_get($item, 'data.type') === 'INDIVIDUAL') {
                $fio = data_get($item, 'data.fio', []);
                $name = implode(' ', array_filter([$fio['surname'] ?? null, $fio['name'] ?? null, $fio['patronymic'] ?? null]));
            }
            if ($name !== '') {
                $result['suggestions'][] = ['name' => $name, 'kpp' => data_get($item, 'data.kpp'), 'address' => data_get($item, 'data.address.value')];
            }
        }

        return $result;
    }
}
