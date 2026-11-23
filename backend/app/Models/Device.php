<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Device extends Model
{
    use HasUuids;

    protected $guarded = [];

    public $incrementing = false;
    protected $keyType = 'string';

    protected function casts(): array
    {
        return [
            'verified_until' => 'datetime',
            'last_seen_at'   => 'datetime',
            'request_count'  => 'integer',

            // نگاشت به کاربرِ پنل VPN
            'panel_user_id'     => 'integer',
            'panel_sub_version' => 'integer',
            'panel_synced_at'   => 'datetime',
            'ads_watched_today' => 'integer',
            'ads_day'           => 'date',
        ];
    }

    public function isUsable(): bool
    {
        return $this->status === 'active'
            && $this->verified_until !== null
            && $this->verified_until->isFuture();
    }
}
