<?php

namespace App\Models;

use App\Support\VpnUriParser;
use Illuminate\Database\Eloquent\Model;

class Server extends Model
{
    /**
     * ادمین فقط کانفیگ را می‌چسباند؛ بقیه‌ی فیلدهای فنی از روی خودِ URI پر می‌شوند.
     * host/port/protocol داده‌ی مشتق‌شده‌اند و همیشه بازتولید می‌شوند تا با کانفیگ
     * ناهماهنگ نمانند؛ name فقط وقتی پر می‌شود که ادمین چیزی ننوشته باشد.
     */
    protected static function booted(): void
    {
        static::saving(function (self $server): void {
            $parsed = VpnUriParser::parse($server->config);
            if ($parsed === null) {
                return; // کانفیگ ناشناخته: هرچه ادمین وارد کرده دست‌نخورده بماند
            }

            $server->protocol = $parsed['protocol'];

            if ($parsed['host'] !== null) {
                $server->host = $parsed['host'];
            }
            if ($parsed['port'] !== null) {
                $server->port = $parsed['port'];
            }
            if (blank($server->name)) {
                // نام داخل خود لینک (#remark) → وگرنه هاست → در بدترین حالت یک نام عمومی
                $server->name = $parsed['remark'] ?? $parsed['host'] ?? 'Server';
            }
        });
    }

    protected $fillable = [
        'name', 'country_code', 'country_name', 'protocol',
        'config', 'host', 'port', 'is_active', 'is_premium',
        'sort_order', 'note',
    ];

    protected function casts(): array
    {
        return [
            // کانفیگ در دیتابیس رمزنگاری‌شده ذخیره می‌شود (لایه‌ی at-rest).
            'config'     => 'encrypted',
            'is_active'  => 'boolean',
            'is_premium' => 'boolean',
            'port'       => 'integer',
            'sort_order' => 'integer',
        ];
    }

    /** فقط سرورهای فعال، مرتب‌شده برای تحویل به اپ. */
    public function scopeActive($query)
    {
        return $query->where('is_active', true)->orderBy('sort_order');
    }
}
