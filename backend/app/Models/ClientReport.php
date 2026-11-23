<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** خطای گزارش‌شده از سمت اپ؛ هر fingerprint یک ردیف و تکرارها در hits. */
class ClientReport extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['hits' => 'integer'];
    }
}
