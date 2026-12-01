<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SupportMessage extends Model
{
    public $timestamps = false;

    protected $fillable = ['role', 'client_id', 'text', 'created_at', 'kind', 'request_id', 'levels', 'diagnostic_status'];

    protected function casts(): array
    {
        return ['levels' => 'array', 'text' => 'encrypted', 'created_at' => 'immutable_datetime'];
    }

    public function forChat(): array
    {
        return $this->diagnosticFields() + [
            'id' => $this->id,
            'role' => $this->role,
            'text' => $this->text,
            'created_at' => $this->created_at->toISOString(),
            'client_id' => $this->role === 'user' ? $this->client_id : null,
        ];
    }

    public function diagnosticFields(): array
    {
        if (! $this->request_id) {
            return ['kind' => 'text'];
        }

        return [
            'kind' => $this->kind,
            'request_id' => $this->request_id,
            'levels' => $this->levels,
            'status' => $this->diagnostic_status,
        ];
    }
}
