<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SupportMessage extends Model
{
    public $timestamps = false;

    protected $fillable = ['role', 'client_id', 'text', 'created_at'];

    protected function casts(): array
    {
        return ['text' => 'encrypted', 'created_at' => 'immutable_datetime'];
    }

    public function forChat(): array
    {
        return [
            'id' => $this->id,
            'role' => $this->role,
            'text' => $this->text,
            'created_at' => $this->created_at->toISOString(),
            'client_id' => $this->role === 'user' ? $this->client_id : null,
        ];
    }
}
