<?php

namespace App\Services\Admin;

use App\Models\Server;
use App\Support\VpnUriParser;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ServersResource
{
    private const PROTOCOLS = [
        'vless' => 'VLESS', 'vmess' => 'VMess', 'trojan' => 'Trojan', 'shadowsocks' => 'Shadowsocks',
    ];

    public static function fields(): array
    {
        return array_map(fn (array $field) => $field + ['group' => 'مشخصات سرور'], [
            ['key' => 'config', 'label' => 'کانفیگ (URI کامل)', 'type' => 'secret', 'required' => true, 'write_only' => true],
            ['key' => 'name', 'nullable' => true, 'label' => 'نام نمایشی', 'type' => 'text'],
            ['key' => 'country_code', 'nullable' => true, 'label' => 'کد کشور', 'type' => 'text'],
            ['key' => 'country_name', 'nullable' => true, 'label' => 'نام کشور', 'type' => 'text'],
            ['key' => 'protocol', 'label' => 'پروتکل', 'type' => 'select', 'options' => self::PROTOCOLS],
            ['key' => 'host', 'label' => 'هاست', 'type' => 'readonly'],
            ['key' => 'port', 'label' => 'پورت', 'type' => 'readonly'],
            ['key' => 'is_active', 'label' => 'فعال', 'type' => 'boolean'],
            ['key' => 'is_premium', 'label' => 'پرمیوم', 'type' => 'boolean'],
            ['key' => 'sort_order', 'label' => 'ترتیب', 'type' => 'integer'],
            ['key' => 'note', 'nullable' => true, 'label' => 'یادداشت', 'type' => 'text'],
        ]);
    }

    public static function values(Server $server): array
    {
        return $server->only(['id', 'name', 'country_code', 'country_name', 'protocol', 'host', 'port',
            'is_active', 'is_premium', 'sort_order', 'note', 'created_at', 'updated_at']);
    }

    public static function attributes(Request $request, ?Server $existing): array
    {
        $rules = [
            'config' => $existing ? ['sometimes', 'required', 'string'] : ['required', 'string'],
            'name' => ['nullable', 'string', 'max:255'],
            'country_code' => ['nullable', 'string', 'max:2'],
            'country_name' => ['nullable', 'string', 'max:255'],
            'protocol' => [Rule::in(array_keys(self::PROTOCOLS))],
            'is_active' => ['boolean'],
            'is_premium' => ['boolean'],
            'sort_order' => ['integer', 'min:0', 'max:4294967295'],
            'note' => ['nullable', 'string', 'max:255'],
        ];
        if (array_diff_key($request->all(), $rules)) {
            throw ValidationException::withMessages(['fields' => 'Unknown or read-only server field.']);
        }
        $attributes = $request->validate($rules);
        // The model derives name/endpoint for recognised links; unknown links require a display name.
        $name = array_key_exists('name', $attributes) ? $attributes['name'] : $existing?->name;
        $uri = $attributes['config'] ?? $existing?->config;
        if (blank($name) && VpnUriParser::parse($uri) === null) {
            throw ValidationException::withMessages(['name' => 'A display name is required for this URI.']);
        }

        return $attributes;
    }
}
