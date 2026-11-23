<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ServerKey extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            // کلید خصوصی X25519 در دیتابیس رمزنگاری‌شده ذخیره می‌شود (با APP_KEY).
            'x25519_secret' => 'encrypted',
            'retire_after'  => 'datetime',
        ];
    }

    /** کلید فعال فعلی برای رمزگذاری پاسخ‌ها. */
    public static function active(): ?self
    {
        return static::where('status', 'active')->orderByDesc('key_id')->first();
    }

    /** یافتن کلید بر اساس key_id (برای رمزگشایی/چرخش). */
    public static function byKeyId(int $keyId): ?self
    {
        return static::where('key_id', $keyId)->first();
    }
}
